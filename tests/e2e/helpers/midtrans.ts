import { execFileSync } from "node:child_process";
import { createHash, randomUUID } from "node:crypto";
import type { APIRequestContext, APIResponse, Page } from "@playwright/test";
import {
  createMidtransTestingEnvironment,
  midtransTestDefaults,
  projectRoot,
} from "../testing-environment";

export interface MidtransWebhookPayload {
  order_id: string;
  status_code: string;
  gross_amount: string;
  currency?: string;
  payment_type?: string;
  transaction_status?: string;
  fraud_status?: string;
  transaction_id?: string;
  signature_key?: string;
  [key: string]: unknown;
}

export interface MidtransSnapCallRecord {
  token: string;
  hasCallbacks: boolean;
}

export interface MidtransBrowserStubOptions {
  autoAction?: "none" | "close" | "pending" | "success";
  primeSnapOnBookingShow?: boolean;
  fixtureEnv?: Record<string, string>;
}

export interface MidtransInspectResult {
  reference: string;
  status: string;
  paymentPreference: string | null;
  bookingVersion: number;
  startsAt: string | null;
  paymentDeadlineAt: string | null;
  refundReason: string | null;
  roomReservationReleasedAt: string | null;
  roomReservationReleaseReason: string | null;
  payment: {
    id: number;
    state: string;
    providerOrderId: string;
    providerTransactionId: string | null;
    paymentChannel: string | null;
    snapToken: string | null;
    checkoutUrl: string | null;
    amountIdr: number;
    paidAt: string | null;
    expiresAt: string | null;
  } | null;
  refunds: Array<{
    id: number;
    trigger: string;
    mode: string;
    state: string;
    amountIdr: number;
    providerRefundKey: string | null;
    providerStatusMessage: string | null;
    staffNote: string | null;
    refundedAt: string | null;
  }>;
  outboxEvents: Array<{
    id: number;
    type: string;
    deduplicationKey: string;
  }>;
  webhookEvents: Array<{
    id: number;
    providerOrderId: string;
    providerTransactionId: string | null;
    transactionStatus: string;
    outcome: string | null;
  }>;
}

export function signMidtransWebhook(
  payload: Pick<
    MidtransWebhookPayload,
    "order_id" | "status_code" | "gross_amount"
  >,
  serverKey: string = midtransTestDefaults.serverKey,
): string {
  const input = `${payload.order_id}${payload.status_code}${payload.gross_amount}${serverKey}`;
  return createHash("sha512").update(input).digest("hex");
}

export async function sendMidtransWebhook(
  request: APIRequestContext,
  overrides: Partial<MidtransWebhookPayload> & {
    order_id: string;
    gross_amount: string;
  },
  serverKey: string = midtransTestDefaults.serverKey,
  options: { baseUrl?: string } = {},
): Promise<APIResponse> {
  const payload: MidtransWebhookPayload = {
    status_code: "200",
    currency: "IDR",
    payment_type: "qris",
    transaction_status: "settlement",
    fraud_status: "accept",
    transaction_id: `e2e-tx-${randomUUID()}`,
    ...overrides,
  };

  if (payload.signature_key === undefined) {
    payload.signature_key = signMidtransWebhook(payload, serverKey);
  }

  const endpoint = options.baseUrl
    ? `${options.baseUrl.replace(/\/$/, "")}/webhooks/midtrans`
    : "/webhooks/midtrans";

  return request.post(endpoint, {
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    data: payload,
  });
}

export function runMidtransFixture<T = Record<string, unknown>>(
  command:
    | "seed"
    | "prime-snap"
    | "expire"
    | "set-start"
    | "mark-refund-due"
    | "inspect",
  args: string[] = [],
  env: Record<string, string> = createMidtransTestingEnvironment(
    "http://127.0.0.1:8001",
    "http://127.0.0.1:18081",
  ),
): T {
  const output = execFileSync(
    "php",
    ["tests/e2e/fixtures/midtrans-payment.php", command, ...args],
    {
      cwd: projectRoot,
      env: { ...process.env, ...env },
      encoding: "utf8",
    },
  );

  return JSON.parse(output) as T;
}

export async function installMidtransBrowserStub(
  page: Page,
  options: MidtransBrowserStubOptions = {},
): Promise<void> {
  const autoAction = options.autoAction ?? "none";
  const primedReferences = new Set<string>();

  await page.route("**/*", async (route) => {
    const request = route.request();
    const url = new URL(request.url());

    if (url.protocol === "data:" || url.protocol === "blob:") {
      await route.continue();
      return;
    }

    if (
      (url.hostname === "app.sandbox.midtrans.com" ||
        url.hostname === "app.midtrans.com") &&
      url.pathname === "/snap/snap.js"
    ) {
      const stubScript = `
        window.__midtransSnapCalls = window.__midtransSnapCalls || [];
        window.snap = {
          pay: function (token, callbacks) {
            window.__midtransSnapCalls.push({
              token: token,
              hasCallbacks: Boolean(callbacks),
            });
            window.__lastSnapCallbacks = callbacks || null;
            var action = ${JSON.stringify(autoAction)};
            if (callbacks && action === "close" && typeof callbacks.onClose === "function") {
              setTimeout(function () { callbacks.onClose(); }, 0);
            } else if (callbacks && action === "pending" && typeof callbacks.onPending === "function") {
              setTimeout(function () { callbacks.onPending({ transaction_status: "pending" }); }, 0);
            } else if (callbacks && action === "success" && typeof callbacks.onSuccess === "function") {
              setTimeout(function () { callbacks.onSuccess({ transaction_status: "settlement" }); }, 0);
            }
          },
        };
      `;

      await route.fulfill({
        status: 200,
        contentType: "application/javascript; charset=utf-8",
        body: stubScript,
      });
      return;
    }

    if (url.hostname === "127.0.0.1" || url.hostname === "localhost") {
      if (
        options.primeSnapOnBookingShow &&
        request.method() === "GET" &&
        /^\/bookings\/SJ-[0-9A-HJKMNP-TV-Z]{26}$/.test(url.pathname)
      ) {
        const reference = url.pathname.split("/").at(-1) ?? "";
        if (reference !== "" && !primedReferences.has(reference)) {
          primedReferences.add(reference);
          runMidtransFixture("prime-snap", [reference], options.fixtureEnv);
        }
      }

      await route.continue();
      return;
    }

    await route.abort();
  });
}
