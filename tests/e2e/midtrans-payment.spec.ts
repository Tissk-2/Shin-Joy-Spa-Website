import { execFile } from "node:child_process";
import { promisify } from "node:util";
import { expect, test, type Locator, type Page } from "@playwright/test";
import {
  customerPassword,
  login,
  registerCustomer,
  verifyCustomer,
} from "./helpers/auth";
import { futureDate } from "./helpers/dates";
import {
  installMidtransBrowserStub,
  runMidtransFixture,
  sendMidtransWebhook,
  type MidtransInspectResult,
} from "./helpers/midtrans";
import { MidtransMockServer } from "./helpers/midtrans-mock-server";
import { MidtransLaravelServer } from "./helpers/midtrans-server";
import { projectRoot, resetTestingDatabase } from "./testing-environment";

test.beforeAll(resetTestingDatabase);

test.use({
  baseURL: "http://127.0.0.1:8001",
  viewport: { width: 1440, height: 1000 },
});

const bookingReferencePattern = /^SJ-[0-9A-HJKMNP-TV-Z]{26}$/;
const bookingUrlPattern = /\/bookings\/SJ-[0-9A-HJKMNP-TV-Z]{26}$/;

let mockServer: MidtransMockServer;
let laravelServer: MidtransLaravelServer;

test.beforeAll(async () => {
  mockServer = new MidtransMockServer(18081);
  const mockBaseUrl = await mockServer.start();
  laravelServer = new MidtransLaravelServer(mockBaseUrl, 8001);
  await laravelServer.start();
  runMidtransFixture("seed", [], laravelServer.env);
});

test.afterAll(async () => {
  await laravelServer?.stop();
  await mockServer?.stop();
});

test.beforeEach(() => {
  mockServer.setRefundMode("success");
  mockServer.setSnapFailureCount(0);
  mockServer.clearCalls();
});

const execFileAsync = promisify(execFile);

// Must stay async: the Midtrans mock server runs in this worker's event loop,
// so a synchronous child process would block the very requests it must answer.
async function dispatchOutbox(): Promise<void> {
  await execFileAsync("php", ["artisan", "outbox:dispatch"], {
    cwd: projectRoot,
    env: { ...process.env, ...laravelServer.env },
  });
}

function inspectBooking(reference: string): MidtransInspectResult {
  return runMidtransFixture<MidtransInspectResult>(
    "inspect",
    [reference],
    laravelServer.env,
  );
}

async function switchCustomerToEnglish(page: Page): Promise<void> {
  const lang = await page.locator("html").getAttribute("lang");
  if (lang !== "en") {
    await page.getByRole("button", { name: "EN", exact: true }).click();
    await expect(page.locator("html")).toHaveAttribute("lang", "en");
  }
}

async function switchAdminToEnglish(page: Page): Promise<void> {
  const enButton = page.locator('[data-admin-locale="en"]').first();
  if ((await enButton.count()) === 0) {
    return;
  }

  await expect(enButton).toBeVisible();
  if ((await enButton.getAttribute("aria-pressed")) !== "true") {
    const localeResponse = page.waitForResponse(
      (response) =>
        response.request().method() === "POST" &&
        new URL(response.url()).pathname === "/locale",
    );
    await enButton.click();
    await localeResponse;
    await expect(enButton).toHaveAttribute("aria-pressed", "true");
  }
}

async function selectPaymentPreference(
  page: Page,
  preference: "online" | "at_spa",
): Promise<void> {
  const inputByValue = page.locator(
    `input[name="payment_preference"][value="${preference}"]`,
  );
  if ((await inputByValue.count()) > 0) {
    await inputByValue.check();
    await expect(inputByValue).toBeChecked();
    return;
  }

  const labelPattern =
    preference === "online"
      ? /pay online|qris|bayar online/i
      : /pay at the spa|bayar di spa/i;
  const radio = page.getByRole("radio", { name: labelPattern });
  await radio.check();
  await expect(radio).toBeChecked();
}

async function createVerifiedCustomerAndLogin(
  page: Page,
  email: string,
): Promise<void> {
  await registerCustomer(page, email);
  await verifyCustomer(page, email);
  await switchCustomerToEnglish(page);
}

async function submitBooking(
  page: Page,
  options: {
    url: string;
    date: string;
    time: string;
    preference: "online" | "at_spa";
    notes?: string;
    expectSuccess?: boolean;
    assertReviewRecap?: boolean;
  },
): Promise<{ reference: string; status: number; postBody: string | null }> {
  await page.goto(options.url);
  await switchCustomerToEnglish(page);

  await page.locator("#f-date").fill(options.date);
  const timeRadio = page.locator(`#f-time input[value="${options.time}"]`);
  await expect(timeRadio).toHaveCount(1);
  await expect(timeRadio).toBeEnabled();
  await timeRadio.check();

  if (options.notes) {
    await page.locator("#f-notes").fill(options.notes);
  }

  await selectPaymentPreference(page, options.preference);

  await page
    .getByRole("button", { name: /review booking|tinjau reservasi/i })
    .click();
  await expect(page.locator("[data-booking-confirm]")).toBeEnabled();

  if (options.assertReviewRecap) {
    const recap = page.locator(".booking-recap");
    await expect(recap).toBeVisible();
    await expect(recap).toContainText(
      options.preference === "online"
        ? /pay online|qris|bayar online/i
        : /pay at the spa|bayar di spa/i,
    );
  }

  const postPromise = page.waitForResponse(
    (response) =>
      response.request().method() === "POST" &&
      new URL(response.url()).pathname === "/bookings",
  );
  await page.locator("[data-booking-confirm]").click();
  const response = await postPromise;
  const postBody = response.request().postData();

  if (options.expectSuccess !== false) {
    expect(response.status()).toBe(303);
    await expect(page).toHaveURL(bookingUrlPattern);
  }

  const reference = new URL(page.url()).pathname.split("/").at(-1) ?? "";
  return { reference, status: response.status(), postBody };
}

async function loginAsOwner(page: Page): Promise<void> {
  // The admin login entry records /admin/bookings as the intended path; the
  // generic /login lands staff on their profile page instead.
  await login(
    page,
    "midtrans-owner@example.test",
    customerPassword,
    "/admin/login",
  );
  await expect(page).toHaveURL(/\/admin/);
  await switchAdminToEnglish(page);
}

async function getXsrfToken(page: Page): Promise<string> {
  const cookie = (await page.context().cookies()).find(
    (item) => item.name === "XSRF-TOKEN",
  );
  expect(cookie).toBeDefined();
  return decodeURIComponent(cookie!.value);
}

function snapPayButton(page: Page): Locator {
  return page.getByRole("button", {
    name: /pay now|retry payment|continue payment|bayar sekarang|lanjutkan pembayaran/i,
  });
}

function selfCancelButton(page: Page): Locator {
  return page.getByRole("button", {
    name: /cancel booking|batalkan reservasi/i,
  });
}

async function confirmAlertDialog(page: Page): Promise<void> {
  const dialog = page.getByRole("alertdialog");
  await expect(dialog).toBeVisible();
  const submitButton = dialog.locator('button[type="submit"]');
  if ((await submitButton.count()) > 0) {
    await submitButton.click();
  } else {
    await dialog
      .getByRole("button", {
        name: /confirm|yes|cancel booking|mark as refunded|ya|konfirmasi|batalkan|tandai/i,
      })
      .last()
      .click();
  }
  await expect(dialog).toBeHidden();
}

test("T1.1: Pay online (QRIS) option, room hold, 15-min countdown, and stubbed Snap modal launch & reuse", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t1-1-qris@example.test");

  await page.goto(
    "/booking?service=nezuko&mode=regular&duration=90&extension=nezuko-regular-extra-60",
  );
  await switchCustomerToEnglish(page);
  await expect(
    page.getByRole("radio", { name: /pay online|qris|bayar online/i }),
  ).toBeVisible();
  await expect(
    page.getByRole("radio", { name: /pay at the spa|bayar di spa/i }),
  ).toBeVisible();

  const { reference, postBody } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90&extension=nezuko-regular-extra-60",
    date: futureDate(3),
    time: "10:30",
    preference: "online",
    notes: "T1.1 online checkout",
    assertReviewRecap: true,
  });

  expect(reference).toMatch(bookingReferencePattern);
  expect(postBody ?? "").toContain("online");

  const inspected = inspectBooking(reference);
  expect(inspected.status).toBe("awaiting_payment");
  expect(inspected.paymentPreference).toBe("online");
  expect(inspected.roomReservationReleasedAt).toBeNull();
  expect(inspected.payment?.state).toBe("awaiting_customer");
  expect(inspected.payment?.snapToken).toContain("e2e-snap-token-");

  await expect(page.locator(".booking-status")).toHaveText(
    /awaiting payment|menunggu pembayaran/i,
  );
  const paymentCountdown = page
    .locator("[data-payment-countdown]")
    .or(
      page
        .locator(".booking-detail")
        .locator("p, span, dd, strong, time")
        .filter({ hasText: /\b(?:1[0-5]|0?\d):[0-5]\d\b/ })
        .filter({ hasNotText: /\bWIB\b/i }),
    )
    .first();
  await expect(paymentCountdown).toBeVisible();
  await expect(paymentCountdown).not.toContainText("10:30 WIB");
  await expect(page.locator("[data-booking-pay-at-spa]")).toHaveCount(0);

  await expect
    .poll(async () =>
      page.evaluate(
        () =>
          (window as unknown as { __midtransSnapCalls?: unknown[] })
            .__midtransSnapCalls?.length ?? 0,
      ),
    )
    .toBeGreaterThanOrEqual(1);

  const initialCalls = await page.evaluate(
    () =>
      (window as unknown as { __midtransSnapCalls: Array<{ token: string }> })
        .__midtransSnapCalls,
  );
  expect(initialCalls[0]?.token).toBe(inspected.payment?.snapToken);

  const retryRequests: string[] = [];
  const onRequest = (request: { method(): string; url(): string }) => {
    if (
      request.method() === "POST" &&
      new URL(request.url()).pathname === `/bookings/${reference}/payment/retry`
    ) {
      retryRequests.push(request.url());
    }
  };
  page.on("request", onRequest);
  try {
    await snapPayButton(page).click();

    await expect
      .poll(async () =>
        page.evaluate(
          () =>
            (window as unknown as { __midtransSnapCalls?: unknown[] })
              .__midtransSnapCalls?.length ?? 0,
        ),
      )
      .toBeGreaterThanOrEqual(2);
  } finally {
    page.off("request", onRequest);
  }

  const reusedCalls = await page.evaluate(
    () =>
      (window as unknown as { __midtransSnapCalls: Array<{ token: string }> })
        .__midtransSnapCalls,
  );
  expect(reusedCalls[1]?.token).toBe(inspected.payment?.snapToken);
  expect(retryRequests).toHaveLength(0);
});

test("T1.2: Signed settlement webhook transitions awaiting_payment to confirmed without manual attestation", async ({
  page,
  browser,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t1-2-settle@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90&extension=nezuko-regular-extra-60",
    date: futureDate(4),
    time: "10:30",
    preference: "online",
  });

  const beforeSettlement = inspectBooking(reference);
  expect(beforeSettlement.payment?.providerOrderId).toBeTruthy();

  const webhookResponse = await sendMidtransWebhook(page.request, {
    order_id: beforeSettlement.payment!.providerOrderId,
    gross_amount: "365000.00",
    transaction_status: "settlement",
    payment_type: "qris",
    fraud_status: "accept",
  });
  expect(webhookResponse.status()).toBe(200);

  await dispatchOutbox();

  const afterSettlement = inspectBooking(reference);
  expect(afterSettlement.status).toBe("confirmed");
  expect(afterSettlement.payment?.state).toBe("paid");
  expect(afterSettlement.payment?.paymentChannel).toBe("qris");
  expect(afterSettlement.roomReservationReleasedAt).toBeNull();

  await page.reload();
  await expect(page.locator(".booking-status")).toHaveText(
    /confirmed|terkonfirmasi/i,
  );
  await expect(snapPayButton(page)).toHaveCount(0);
  await expect(page.locator("[data-booking-pay-at-spa]")).toHaveCount(0);

  const adminContext = await browser.newContext();
  const adminPage = await adminContext.newPage();
  await loginAsOwner(adminPage);
  await adminPage.goto(`/admin/bookings/${reference}`);
  await expect(adminPage.locator(".admin-status--confirmed")).toBeVisible();
  await expect(adminPage.getByText(/qris/i).first()).toBeVisible();
  await expect(
    adminPage.getByText(beforeSettlement.payment!.providerOrderId),
  ).toBeVisible();
  await adminContext.close();
});

test("T1.3: Customer unpaid awaiting_payment self-cancel releases held room and triggers Midtrans expire", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t1-3-unpaid-cancel@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(5),
    time: "11:30",
    preference: "online",
  });

  const beforeCancel = inspectBooking(reference);
  const orderId = beforeCancel.payment!.providerOrderId;

  const cancelResponse = page.waitForResponse(
    (response) =>
      response.request().method() === "POST" &&
      new URL(response.url()).pathname === `/bookings/${reference}/cancel`,
  );
  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  expect((await cancelResponse).status()).toBe(303);

  await dispatchOutbox();

  await expect(page.locator(".booking-status")).toHaveText(
    /cancelled|dibatalkan/i,
  );
  await expect(snapPayButton(page)).toHaveCount(0);

  const afterCancel = inspectBooking(reference);
  expect(afterCancel.status).toBe("cancelled");
  expect(afterCancel.roomReservationReleasedAt).not.toBeNull();

  const expireCalls = mockServer
    .getCalls()
    .filter(
      (call) => call.method === "POST" && call.path === `/v2/${orderId}/expire`,
    );
  expect(expireCalls).toHaveLength(1);
});

test("T1.4: Customer paid self-cancel >= 6h releases room and completes Midtrans auto-refund", async ({
  page,
  browser,
}) => {
  mockServer.setRefundMode("success");
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t1-4-paid-refund@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(6),
    time: "10:30",
    preference: "online",
  });

  const created = inspectBooking(reference);
  const orderId = created.payment!.providerOrderId;

  const webhook = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "265000.00",
  });
  expect(webhook.status()).toBe(200);
  await dispatchOutbox();

  await page.reload();
  await expect(page.locator(".booking-status")).toHaveText(
    /confirmed|terkonfirmasi/i,
  );

  const cancelResponse = page.waitForResponse(
    (response) =>
      response.request().method() === "POST" &&
      new URL(response.url()).pathname === `/bookings/${reference}/cancel`,
  );
  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  expect((await cancelResponse).status()).toBe(303);

  await dispatchOutbox();

  const afterRefund = inspectBooking(reference);
  expect(afterRefund.status).toBe("cancelled");
  expect(afterRefund.roomReservationReleasedAt).not.toBeNull();
  expect(afterRefund.refunds).toHaveLength(1);
  expect(afterRefund.refunds[0]?.state).toBe("refunded");

  const refundCalls = mockServer
    .getCalls()
    .filter(
      (call) =>
        call.method === "POST" &&
        call.path === `/v2/${orderId}/refund` &&
        call.statusCode === 200,
    );
  expect(refundCalls).toHaveLength(1);

  await page.reload();
  await expect(
    page.getByText(/refunded|dana dikembalikan/i).first(),
  ).toBeVisible();

  const adminContext = await browser.newContext();
  const adminPage = await adminContext.newPage();
  await loginAsOwner(adminPage);
  await adminPage.goto(`/admin/bookings/${reference}`);
  await expect(adminPage.locator(".admin-status--cancelled")).toBeVisible();
  await expect(
    adminPage.getByText(/refunded|dana dikembalikan/i).first(),
  ).toBeVisible();
  await adminContext.close();
});

test("T1.5: Acquirer refund rejection falls back to refund_due and admin marks booking as refunded", async ({
  page,
  browser,
}) => {
  mockServer.setRefundMode("acquirer_rejected");
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t1-5-manual-refund@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(7),
    time: "10:30",
    preference: "online",
  });

  const created = inspectBooking(reference);
  const orderId = created.payment!.providerOrderId;

  expect(
    (
      await sendMidtransWebhook(page.request, {
        order_id: orderId,
        gross_amount: "265000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();

  await page.reload();
  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  await dispatchOutbox();

  const refundDueState = inspectBooking(reference);
  expect(refundDueState.status).toBe("cancelled");
  expect(refundDueState.refunds).toHaveLength(1);
  expect(refundDueState.refunds[0]?.state).toBe("refund_due");
  expect(refundDueState.refunds[0]?.mode).toBe("manual_fallback");

  const adminContext = await browser.newContext();
  const adminPage = await adminContext.newPage();
  await loginAsOwner(adminPage);
  await adminPage.goto("/admin/bookings?scope=all&refund_due=1");
  await switchAdminToEnglish(adminPage);

  const table = adminPage.locator(".admin-booking-table");
  await expect(table.locator(`[data-booking-row="${reference}"]`)).toHaveCount(
    1,
  );
  await table.locator(`[data-booking-row="${reference}"] a`).click();
  await expect(adminPage).toHaveURL(`/admin/bookings/${reference}`);
  await expect(
    adminPage.getByText(/refund due|perlu refund/i).first(),
  ).toBeVisible();

  const markRefundedBtn = adminPage.getByRole("button", {
    name: /mark as refunded|tandai sudah direfund|tandai direfund/i,
  });
  await expect(markRefundedBtn).toBeVisible();
  await markRefundedBtn.click();

  const dialog = adminPage.getByRole("alertdialog");
  await expect(dialog).toBeVisible();
  const noteField = dialog.locator("textarea, input[type='text']").first();
  if ((await noteField.count()) > 0) {
    await noteField.fill("Transferred via BCA");
  }

  const patchPromise = adminPage.waitForResponse(
    (response) =>
      response.request().method() === "PATCH" &&
      new URL(response.url()).pathname ===
        `/admin/bookings/${reference}/refund`,
  );
  await dialog.locator('button[type="submit"]').click();
  expect((await patchPromise).status()).toBe(303);
  await expect(dialog).toBeHidden();

  const completedRefund = inspectBooking(reference);
  expect(completedRefund.refunds[0]?.state).toBe("refunded");
  expect(completedRefund.refunds[0]?.staffNote).toBe("Transferred via BCA");

  await page.reload();
  await expect(
    page.getByText(/refunded|dana dikembalikan/i).first(),
  ).toBeVisible();
  await adminContext.close();
});

test("T2.1: Enforces maximum 1 active awaiting_payment checkout per user", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t2-1-max-hold@example.test");

  const first = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(8),
    time: "10:30",
    preference: "online",
  });

  const second = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(9),
    time: "11:30",
    preference: "online",
    notes: "Second online checkout should fail",
    expectSuccess: false,
  });

  expect([302, 422]).toContain(second.status);
  await expect(page).toHaveURL(/\/booking/);
  await expect(
    page
      .locator('[role="alert"], #booking-submit-error, .form-error')
      .filter({
        hasText:
          /awaiting payment|unpaid|existing.*payment|pending payment|menunggu pembayaran|belum dibayar|pembayaran.*aktif|selesaikan.*pembayaran/i,
      })
      .first(),
  ).toBeVisible();
  await expect(page.locator("#f-notes")).toHaveValue(
    "Second online checkout should fail",
  );

  await page.goto(`/bookings/${first.reference}`);
  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  await dispatchOutbox();
  expect(inspectBooking(first.reference).status).toBe("cancelled");

  const retrySecond = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(9),
    time: "11:30",
    preference: "online",
  });
  expect(inspectBooking(retrySecond.reference).status).toBe("awaiting_payment");
});

test("T2.2: Rejects customer self-cancel within 6h of start and on pay-at-spa bookings", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t2-2-cutoff@example.test");

  const online = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(10),
    time: "10:30",
    preference: "online",
  });
  const orderId = inspectBooking(online.reference).payment!.providerOrderId;
  expect(
    (
      await sendMidtransWebhook(page.request, {
        order_id: orderId,
        gross_amount: "265000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();

  await page.reload();
  await expect(selfCancelButton(page)).toBeVisible();

  runMidtransFixture("set-start", [online.reference, "3"], laravelServer.env);
  await page.reload();
  await expect(selfCancelButton(page)).toHaveCount(0);
  const changesPanel = page.locator("[data-booking-changes]");
  await expect(changesPanel).toBeVisible();
  await expect(changesPanel.locator("[data-booking-contact]")).toBeVisible();
  await expect(page.locator(".booking-detail")).toContainText(
    /6\s*(?:hours?|jam)/i,
  );

  const xsrf = await getXsrfToken(page);
  const nearCancelResponse = await page.request.post(
    `/bookings/${online.reference}/cancel`,
    {
      headers: {
        "X-XSRF-TOKEN": xsrf,
        Accept: "application/json",
      },
    },
  );
  expect(nearCancelResponse.status()).toBe(422);
  expect(inspectBooking(online.reference).status).toBe("confirmed");

  const atSpa = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(10),
    time: "13:00",
    preference: "at_spa",
  });
  await expect(selfCancelButton(page)).toHaveCount(0);

  const atSpaCancelResponse = await page.request.post(
    `/bookings/${atSpa.reference}/cancel`,
    {
      headers: {
        "X-XSRF-TOKEN": await getXsrfToken(page),
        Accept: "application/json",
      },
    },
  );
  expect(atSpaCancelResponse.status()).toBe(422);
  expect(inspectBooking(atSpa.reference).status).toBe("pending");
});

test("T2.3: Webhook rejects bad signatures and tampered amounts with 403 and deduplicates replays", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t2-3-webhook-sec@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90&extension=nezuko-regular-extra-60",
    date: futureDate(11),
    time: "10:30",
    preference: "online",
  });
  const orderId = inspectBooking(reference).payment!.providerOrderId;

  const badSigResponse = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "365000.00",
    signature_key: "0".repeat(128),
  });
  expect(badSigResponse.status()).toBe(403);
  expect(inspectBooking(reference).status).toBe("awaiting_payment");

  const tamperedAmountResponse = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "1000.00",
  });
  expect(tamperedAmountResponse.status()).toBe(403);
  expect(inspectBooking(reference).status).toBe("awaiting_payment");

  const badCurrencyResponse = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "365000.00",
    currency: "USD",
  });
  expect(badCurrencyResponse.status()).toBe(403);
  expect(inspectBooking(reference).status).toBe("awaiting_payment");

  const fixedTxId = `e2e-dedupe-${reference}`;
  const validResponse = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "365000.00",
    transaction_id: fixedTxId,
  });
  expect(validResponse.status()).toBe(200);
  await dispatchOutbox();

  const afterFirst = inspectBooking(reference);
  expect(afterFirst.status).toBe("confirmed");
  expect(afterFirst.webhookEvents).toHaveLength(1);
  expect(afterFirst.outboxEvents.length).toBeGreaterThanOrEqual(1);

  const replayResponse = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "365000.00",
    transaction_id: fixedTxId,
  });
  expect(replayResponse.status()).toBe(200);
  await dispatchOutbox();

  const afterReplay = inspectBooking(reference);
  expect(afterReplay.bookingVersion).toBe(afterFirst.bookingVersion);
  expect(afterReplay.webhookEvents).toHaveLength(1);
  expect(afterReplay.outboxEvents).toHaveLength(afterFirst.outboxEvents.length);
});

test("T2.4: Late settlement after 15-minute expiry keeps booking cancelled and creates refund_due", async ({
  page,
  browser,
}) => {
  mockServer.setRefundMode("acquirer_rejected");
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t2-4-late-webhook@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: futureDate(12),
    time: "10:30",
    preference: "online",
  });

  const beforeExpire = inspectBooking(reference);
  const orderId = beforeExpire.payment!.providerOrderId;

  const expired = runMidtransFixture<MidtransInspectResult>(
    "expire",
    [reference],
    laravelServer.env,
  );
  expect(expired.status).toBe("cancelled");
  expect(expired.roomReservationReleasedAt).not.toBeNull();

  await dispatchOutbox();

  const lateWebhook = await sendMidtransWebhook(page.request, {
    order_id: orderId,
    gross_amount: "265000.00",
  });
  expect(lateWebhook.status()).toBe(200);
  await dispatchOutbox();

  const afterLate = inspectBooking(reference);
  expect(afterLate.status).toBe("cancelled");
  expect(afterLate.roomReservationReleasedAt).not.toBeNull();
  expect(afterLate.payment?.state).toBe("late_paid_refund_needed");
  expect(afterLate.refunds).toHaveLength(1);
  expect(afterLate.refunds[0]?.trigger).toBe("late_payment_after_expiry");
  expect(afterLate.refunds[0]?.state).toBe("refund_due");

  const adminContext = await browser.newContext();
  const adminPage = await adminContext.newPage();
  await loginAsOwner(adminPage);
  await adminPage.goto(`/admin/bookings/${reference}`);
  await expect(adminPage.locator(".admin-status--cancelled")).toBeVisible();
  await expect(
    adminPage.getByText(/refund due|perlu refund/i).first(),
  ).toBeVisible();
  await adminContext.close();
});

test("T2.5: Snap initialization failure recovers via POST /bookings/{ref}/payment/retry and launches Snap", async ({
  page,
}) => {
  mockServer.setSnapFailureCount(1, 500);
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t2-5-snap-retry@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(20),
    time: "10:30",
    preference: "online",
  });

  const failed = inspectBooking(reference);
  expect(failed.status).toBe("awaiting_payment");
  expect(failed.payment?.state).toBe("failed");
  expect(failed.payment?.snapToken).toBeNull();

  const callsBeforeRetry = await page.evaluate(
    () =>
      (window as unknown as { __midtransSnapCalls?: unknown[] })
        .__midtransSnapCalls?.length ?? 0,
  );
  expect(callsBeforeRetry).toBe(0);
  await expect(snapPayButton(page)).toBeVisible();

  const retryResponsePromise = page.waitForResponse(
    (response) =>
      response.request().method() === "POST" &&
      new URL(response.url()).pathname ===
        `/bookings/${reference}/payment/retry`,
  );
  await snapPayButton(page).click();
  const retryResponse = await retryResponsePromise;
  expect(retryResponse.status()).toBe(200);

  const retryPayload = (await retryResponse.json()) as {
    snapToken: string;
    checkoutUrl: string;
    expiresAt: string;
  };
  expect(retryPayload.snapToken).toContain("e2e-snap-token-");
  expect(retryPayload.checkoutUrl).toContain("http");
  expect(typeof retryPayload.expiresAt).toBe("string");

  await expect
    .poll(async () =>
      page.evaluate(
        () =>
          (window as unknown as { __midtransSnapCalls?: unknown[] })
            .__midtransSnapCalls?.length ?? 0,
      ),
    )
    .toBeGreaterThanOrEqual(1);

  const callsAfterRetry = await page.evaluate(
    () =>
      (window as unknown as { __midtransSnapCalls: Array<{ token: string }> })
        .__midtransSnapCalls,
  );
  expect(callsAfterRetry[0]?.token).toBe(retryPayload.snapToken);

  const retried = inspectBooking(reference);
  expect(retried.payment?.state).toBe("awaiting_customer");
  expect(retried.payment?.snapToken).toBe(retryPayload.snapToken);
  expect(retried.payment?.providerOrderId).toBe(`${reference}-2`);

  const settlement = await sendMidtransWebhook(page.request, {
    order_id: retried.payment!.providerOrderId,
    gross_amount: "265000.00",
  });
  expect(settlement.status()).toBe(200);
  await dispatchOutbox();

  const settled = inspectBooking(reference);
  expect(settled.status).toBe("confirmed");
  expect(settled.payment?.state).toBe("paid");
});

test("T2.6: Signed expire and cancel webhooks transition awaiting_payment to cancelled and release held room", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(
    page,
    "t2-6-webhook-expire@example.test",
  );

  const slotDate = futureDate(21);
  const first = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: slotDate,
    time: "10:30",
    preference: "online",
  });

  const beforeExpire = inspectBooking(first.reference);
  expect(beforeExpire.status).toBe("awaiting_payment");
  expect(beforeExpire.roomReservationReleasedAt).toBeNull();

  const expireWebhook = await sendMidtransWebhook(page.request, {
    order_id: beforeExpire.payment!.providerOrderId,
    status_code: "202",
    gross_amount: "265000.00",
    transaction_status: "expire",
    fraud_status: undefined,
  });
  expect(expireWebhook.status()).toBe(200);
  await dispatchOutbox();

  const afterExpire = inspectBooking(first.reference);
  expect(afterExpire.status).toBe("cancelled");
  expect(afterExpire.payment?.state).toBe("expired");
  expect(afterExpire.roomReservationReleasedAt).not.toBeNull();

  await page.reload();
  await expect(page.locator(".booking-status")).toHaveText(
    /cancelled|dibatalkan/i,
  );
  await expect(snapPayButton(page)).toHaveCount(0);

  // Rebooking the same single-room slot confirms both room release and max-1 hold clearance.
  const second = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: slotDate,
    time: "10:30",
    preference: "online",
  });
  const beforeCancelWebhook = inspectBooking(second.reference);
  expect(beforeCancelWebhook.status).toBe("awaiting_payment");

  const cancelWebhook = await sendMidtransWebhook(page.request, {
    order_id: beforeCancelWebhook.payment!.providerOrderId,
    status_code: "200",
    gross_amount: "265000.00",
    transaction_status: "cancel",
    fraud_status: undefined,
  });
  expect(cancelWebhook.status()).toBe(200);
  await dispatchOutbox();

  const afterCancelWebhook = inspectBooking(second.reference);
  expect(afterCancelWebhook.status).toBe("cancelled");
  expect(afterCancelWebhook.payment?.state).toBe("cancelled");
  expect(afterCancelWebhook.roomReservationReleasedAt).not.toBeNull();
});

test("T3.1: Room hold blocks competing slot until unpaid cancel and only declines pending at_spa upon settlement", async ({
  page,
  browser,
}) => {
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t3-1-cust-a@example.test");

  const slotDate = futureDate(13);
  const holdBooking = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: slotDate,
    time: "10:30",
    preference: "online",
  });

  const contextB = await browser.newContext();
  const pageB = await contextB.newPage();
  await installMidtransBrowserStub(pageB, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(pageB, "t3-1-cust-b@example.test");

  await pageB.goto(
    "/booking?service=midtrans-single-room&mode=regular&duration=90",
  );
  await switchCustomerToEnglish(pageB);
  await pageB.locator("#f-date").fill(slotDate);
  await expect(pageB.locator('#f-time input[value="10:30"]')).toBeDisabled();

  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  await dispatchOutbox();
  expect(
    inspectBooking(holdBooking.reference).roomReservationReleasedAt,
  ).not.toBeNull();

  await pageB.locator("[data-availability-refresh]").click();
  await expect(pageB.locator('#f-time input[value="10:30"]')).toBeEnabled();

  // Part B: Pending at_spa is NOT auto-declined while Customer A is awaiting_payment,
  // and IS auto-declined once Customer A settles on the sole compatible room.
  const secondSlotDate = futureDate(14);
  const pendingAtSpa = await submitBooking(pageB, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: secondSlotDate,
    time: "13:00",
    preference: "at_spa",
  });
  expect(inspectBooking(pendingAtSpa.reference).status).toBe("pending");

  const secondOnline = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: secondSlotDate,
    time: "13:00",
    preference: "online",
  });
  expect(inspectBooking(secondOnline.reference).status).toBe(
    "awaiting_payment",
  );
  expect(inspectBooking(pendingAtSpa.reference).status).toBe("pending");

  const orderId = inspectBooking(secondOnline.reference).payment!
    .providerOrderId;
  expect(
    (
      await sendMidtransWebhook(page.request, {
        order_id: orderId,
        gross_amount: "265000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();

  expect(inspectBooking(secondOnline.reference).status).toBe("confirmed");
  expect(inspectBooking(pendingAtSpa.reference).status).toBe("cancelled");

  await contextB.close();
});

test("T3.2: Admin index excludes awaiting_payment holds from active queues and filters refund_due", async ({
  browser,
}) => {
  mockServer.setRefundMode("acquirer_rejected");

  const custA = await browser.newContext();
  const pageA = await custA.newPage();
  await installMidtransBrowserStub(pageA, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(pageA, "t3-2-a@example.test");
  const unpaidHold = await submitBooking(pageA, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(15),
    time: "10:30",
    preference: "online",
  });

  const custB = await browser.newContext();
  const pageB = await custB.newPage();
  await installMidtransBrowserStub(pageB, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(pageB, "t3-2-b@example.test");
  const paidConfirmed = await submitBooking(pageB, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(15),
    time: "13:00",
    preference: "online",
  });
  expect(
    (
      await sendMidtransWebhook(pageB.request, {
        order_id: inspectBooking(paidConfirmed.reference).payment!
          .providerOrderId,
        gross_amount: "265000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();

  const custC = await browser.newContext();
  const pageC = await custC.newPage();
  await installMidtransBrowserStub(pageC, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(pageC, "t3-2-c@example.test");
  const refundDueBooking = await submitBooking(pageC, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(16),
    time: "10:30",
    preference: "online",
  });
  expect(
    (
      await sendMidtransWebhook(pageC.request, {
        order_id: inspectBooking(refundDueBooking.reference).payment!
          .providerOrderId,
        gross_amount: "265000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();
  await pageC.reload();
  await selfCancelButton(pageC).click();
  await confirmAlertDialog(pageC);
  await dispatchOutbox();

  const adminContext = await browser.newContext();
  const adminPage = await adminContext.newPage();
  await loginAsOwner(adminPage);

  const table = adminPage.locator(".admin-booking-table");

  await adminPage.goto("/admin/bookings?scope=upcoming");
  await switchAdminToEnglish(adminPage);
  await expect(
    table.locator(`[data-booking-row="${unpaidHold.reference}"]`),
  ).toHaveCount(0);
  await expect(
    table.locator(`[data-booking-row="${paidConfirmed.reference}"]`),
  ).toHaveCount(1);

  await adminPage.goto("/admin/bookings?scope=all&status=awaiting_payment");
  await expect(
    table.locator(`[data-booking-row="${unpaidHold.reference}"]`),
  ).toHaveCount(1);

  await adminPage.goto("/admin/bookings?scope=all");
  await switchAdminToEnglish(adminPage);
  const refundDueFilter = adminPage
    .locator(
      '[data-refund-due-filter], input[name="refund_due"], [data-scope="refund_due"]',
    )
    .or(adminPage.getByRole("checkbox", { name: /refund due|perlu refund/i }))
    .or(adminPage.getByRole("button", { name: /refund due|perlu refund/i }))
    .first();
  if ((await refundDueFilter.count()) > 0) {
    const tag = await refundDueFilter.evaluate((el) =>
      el.tagName.toLowerCase(),
    );
    const type = await refundDueFilter.getAttribute("type");
    if (tag === "input" && type === "checkbox") {
      await refundDueFilter.check();
    } else {
      await refundDueFilter.click();
    }
  } else {
    await adminPage.goto("/admin/bookings?scope=all&refund_due=1");
  }

  const refundDueRow = table.locator(
    `[data-booking-row="${refundDueBooking.reference}"]`,
  );
  await expect(refundDueRow).toHaveCount(1);
  await expect(refundDueRow).toContainText(/refund due|perlu refund/i);
  await expect(
    table.locator(`[data-booking-row="${paidConfirmed.reference}"]`),
  ).toHaveCount(0);

  await custA.close();
  await custB.close();
  await custC.close();
  await adminContext.close();
});

test("T4.1: Full end-to-end online checkout -> webhook confirmation -> >=6h cancel -> admin manual refund lifecycle", async ({
  page,
  browser,
}) => {
  mockServer.setRefundMode("acquirer_rejected");
  await installMidtransBrowserStub(page, { fixtureEnv: laravelServer.env });
  await createVerifiedCustomerAndLogin(page, "t4-1-e2e@example.test");

  const { reference } = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90&extension=nezuko-regular-extra-60",
    date: futureDate(17),
    time: "10:30",
    preference: "online",
    notes: "Full lifecycle E2E",
  });

  const orderId = inspectBooking(reference).payment!.providerOrderId;
  expect(
    (
      await sendMidtransWebhook(page.request, {
        order_id: orderId,
        gross_amount: "365000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();

  await page.reload();
  await expect(page.locator(".booking-status")).toHaveText(
    /confirmed|terkonfirmasi/i,
  );

  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  await dispatchOutbox();

  const adminContext = await browser.newContext();
  const adminPage = await adminContext.newPage();
  await loginAsOwner(adminPage);
  await adminPage.goto("/admin/bookings?scope=all&refund_due=1");
  await switchAdminToEnglish(adminPage);
  await adminPage
    .locator(`.admin-booking-table [data-booking-row="${reference}"] a`)
    .click();

  await adminPage
    .getByRole("button", {
      name: /mark as refunded|tandai sudah direfund|tandai direfund/i,
    })
    .click();
  const dialog = adminPage.getByRole("alertdialog");
  await dialog.locator('button[type="submit"]').click();
  await expect(dialog).toBeHidden();

  await page.reload();
  await expect(page.locator(".booking-status")).toHaveText(
    /cancelled|dibatalkan/i,
  );
  await expect(
    page.getByText(/refunded|dana dikembalikan/i).first(),
  ).toBeVisible();
  await adminContext.close();
});

test("T4.2: Abandoned Snap checkout recovery via /bookings history cancel and rebook", async ({
  page,
}) => {
  await installMidtransBrowserStub(page, {
    autoAction: "close",
    fixtureEnv: laravelServer.env,
  });
  await createVerifiedCustomerAndLogin(page, "t4-2-recovery@example.test");

  const slotDate = futureDate(18);
  const first = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: slotDate,
    time: "10:30",
    preference: "online",
  });

  await expect(page.locator(".booking-status")).toHaveText(
    /awaiting payment|menunggu pembayaran/i,
  );

  // Attempting a 2nd online checkout is blocked while the first remains unpaid.
  const blocked = await submitBooking(page, {
    url: "/booking?service=nezuko&mode=regular&duration=90",
    date: futureDate(19),
    time: "11:30",
    preference: "online",
    expectSuccess: false,
  });
  expect([302, 422]).toContain(blocked.status);

  // Recover via /bookings list -> open existing unpaid booking -> cancel -> rebook same slot.
  await page.goto("/bookings");
  const unpaidRow = page.locator(`a[href="/bookings/${first.reference}"]`);
  await expect(unpaidRow).toBeVisible();
  await expect(unpaidRow).toContainText(
    /awaiting payment|menunggu pembayaran/i,
  );
  await unpaidRow.click();
  await expect(page).toHaveURL(`/bookings/${first.reference}`);

  await selfCancelButton(page).click();
  await confirmAlertDialog(page);
  await dispatchOutbox();
  expect(inspectBooking(first.reference).status).toBe("cancelled");

  const rebooked = await submitBooking(page, {
    url: "/booking?service=midtrans-single-room&mode=regular&duration=90",
    date: slotDate,
    time: "10:30",
    preference: "online",
  });

  const orderId = inspectBooking(rebooked.reference).payment!.providerOrderId;
  expect(
    (
      await sendMidtransWebhook(page.request, {
        order_id: orderId,
        gross_amount: "265000.00",
      })
    ).status(),
  ).toBe(200);
  await dispatchOutbox();

  await page.reload();
  await expect(page.locator(".booking-status")).toHaveText(
    /confirmed|terkonfirmasi/i,
  );
});
