import { expect, test, type Page } from "@playwright/test";
import { mkdir } from "node:fs/promises";
import path from "node:path";

import { registerCustomer, verifyCustomer } from "./helpers/auth";
import { futureDate, pickCalendarDate } from "./helpers/dates";
import { projectRoot, resetTestingDatabase } from "./testing-environment";

test.beforeAll(resetTestingDatabase);

const builtInAddress = "Jalan Terusan Batubara No. 12, Lantai 2";
const builtInMapQuery = `Shin Joy Spa, ${builtInAddress}, Malang`;
const builtInPhone = "+62 877-7789-2888";
const builtInSecondaryPhone = "+62 811-3331-232";

async function expectMapQuery(page: Page, address: string): Promise<void> {
  // The map loads automatically once the location section approaches the viewport.
  await page.locator("#contact").scrollIntoViewIfNeeded();
  const iframeLocator = page.locator("#contact iframe");
  await expect(iframeLocator).toHaveAttribute("src", /google\.com\/maps/);
  const iframe = new URL((await iframeLocator.getAttribute("src")) ?? "");
  const directions = new URL(
    (await page
      .locator('#contact a[href*="google.com/maps"]')
      .getAttribute("href")) ?? "",
  );

  expect(iframe.searchParams.get("q")).toBe(address);
  expect(directions.searchParams.get("q")).toBe(address);
}

async function captureContactScreenshots(page: Page): Promise<void> {
  const outputDirectory = path.join(projectRoot, "outputs/contact-information");
  await mkdir(outputDirectory, { recursive: true });

  for (const viewport of [
    { name: "mobile", width: 390, height: 844 },
    { name: "desktop", width: 1440, height: 900 },
  ]) {
    await page.setViewportSize({
      width: viewport.width,
      height: viewport.height,
    });
    await page.goto("/");
    const contactDetails = page.locator("#contact .home-visit__body");
    await contactDetails.scrollIntoViewIfNeeded();
    await contactDetails.screenshot({
      path: path.join(outputDirectory, `home-contact-${viewport.name}.png`),
    });

    await page.goto("/booking?service=nezuko");
    const summary = page.locator(".summary-card");
    await summary.scrollIntoViewIfNeeded();
    await summary.screenshot({
      path: path.join(outputDirectory, `booking-contact-${viewport.name}.png`),
    });
  }
}

test("built-in contact details reach public links, booking action, and the downloaded booking card", async ({
  page,
}) => {
  await page.addInitScript(() => {
    Object.defineProperty(window, "__contactCardText", {
      configurable: false,
      value: [] as string[],
    });
    const nativeFillText = CanvasRenderingContext2D.prototype.fillText;
    CanvasRenderingContext2D.prototype.fillText = function (text, ...args) {
      (
        window as Window & { __contactCardText: string[] }
      ).__contactCardText.push(String(text));
      nativeFillText.call(this, text, ...args);
    };
  });

  await page.goto("/");
  await expect(page.locator("#contact")).toContainText(builtInAddress);
  await expect(page.locator("#contact")).toContainText(builtInPhone);
  await expect(page.locator("#contact")).toContainText(builtInSecondaryPhone);
  await expect(page.locator("[data-home-full-menu]")).toHaveAttribute(
    "href",
    "/services",
  );
  await expect(page.locator(".footer-contact")).toContainText(builtInAddress);
  await expect(page.locator(".footer-contact")).toContainText(
    "WhatsApp (Admin 1)",
  );
  await expect(page.locator(".footer-contact")).toContainText(
    "WhatsApp (Admin 2)",
  );
  await expect(page.locator(".footer-contact")).not.toContainText(builtInPhone);
  await expect(page.locator(".footer-contact")).not.toContainText(
    builtInSecondaryPhone,
  );
  await expectMapQuery(page, builtInMapQuery);

  await page.getByRole("button", { name: "EN", exact: true }).click();
  await expect(page.locator("#contact")).toContainText(builtInAddress);
  await expect(page.locator("#contact")).toContainText(builtInPhone);
  await expect(page.locator(".footer-contact")).toContainText(builtInAddress);
  await expect(page.locator(".footer-contact")).toContainText(
    "WhatsApp (Admin 1)",
  );
  await expect(page.locator(".footer-contact")).not.toContainText(builtInPhone);
  await expectMapQuery(page, builtInMapQuery);

  await registerCustomer(page, "contact-consistency-guest@example.com");
  await verifyCustomer(page, "contact-consistency-guest@example.com");

  await captureContactScreenshots(page);

  await page.goto("/services");
  await expect(page.locator(".catalog-menu-footer")).toContainText(
    builtInAddress,
  );
  await expect(page.locator(".footer-contact")).toContainText(
    "WhatsApp (Admin 1)",
  );

  await page.goto("/booking?service=nezuko");
  await expect(page.locator(".summary-card__help a")).toHaveAttribute(
    "href",
    "https://wa.me/6287777892888",
  );
  const configurator = page.locator(".package-configurator");
  await configurator.getByRole("radio", { name: /1 therapist|1 terapis/i }).click();
  await configurator.getByRole("radio", { name: /60/ }).click();
  await page.getByLabel(/nama lengkap|full name/i).fill("Ayu Contact Test");
  await page
    .getByLabel(/nomor whatsapp|whatsapp number/i)
    .fill("+62 821-0000-1111");
  await pickCalendarDate(page, futureDate(20));
  await page
    .getByRole("radiogroup", { name: /^waktu$|^time$/i })
    .getByRole("radio", { name: "10:30" })
    .check();
  await expect(page.locator("[data-booking-single-guest]")).toContainText(
    /1 (orang|person)/i,
  );
  await page
    .getByRole("button", { name: /tinjau reservasi|review booking/i })
    .click();
  await page
    .getByRole("button", {
      name: /kirim permintaan reservasi|send booking request/i,
    })
    .click();

  await expect(page).toHaveURL(/\/bookings\/SJ-/);
  await page
    .getByRole("button", { name: /download booking card|unduh ringkasan/i })
    .click();
  await expect
    .poll(() =>
      page.evaluate(
        () =>
          (window as Window & { __contactCardText: string[] })
            .__contactCardText,
      ),
    )
    .toContain(builtInAddress);
  expect(
    await page.evaluate(
      () =>
        (window as Window & { __contactCardText: string[] }).__contactCardText,
    ),
  ).not.toContain(`${builtInAddress}, Malang`);
});
