import { expect, test } from "@playwright/test";

import {
  customerPassword,
  registerCustomer,
  verifyCustomer,
} from "./helpers/auth";
import { futureDate, pickCalendarDate } from "./helpers/dates";
import { mkdir } from "node:fs/promises";
import path from "node:path";
import { resetTestingDatabase } from "./testing-environment";

test.beforeAll(resetTestingDatabase);

const contextSelector = "[data-booking-auth-context]";

async function assertNoHorizontalOverflow(page: import("@playwright/test").Page): Promise<void> {
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= window.innerWidth,
    ),
  ).toBe(true);
}

async function assertKeyboardFocusVisible(
  page: import("@playwright/test").Page,
  tabCount: number,
): Promise<void> {
  for (let index = 0; index < tabCount; index += 1) {
    await page.keyboard.press("Tab");
    const focusState = await page.evaluate(() => {
        const activeElement = document.activeElement;
        if (!(activeElement instanceof HTMLElement)) return null;

        const bounds = activeElement.getBoundingClientRect();
        const style = window.getComputedStyle(activeElement);
        const measure = (selector: string) => {
          const element = document.querySelector<HTMLElement>(selector);
          if (!element) return null;
          const rect = element.getBoundingClientRect();
          const elementStyle = window.getComputedStyle(element);
          return {
            top: rect.top,
            bottom: rect.bottom,
            height: rect.height,
            minHeight: elementStyle.minHeight,
            flexShrink: elementStyle.flexShrink,
            overflowY: elementStyle.overflowY,
          };
        };

        return {
          visible:
            bounds.width > 0 &&
            bounds.height > 0 &&
            bounds.top >= -1 &&
            bounds.bottom <= window.innerHeight + 1 &&
            bounds.left >= -1 &&
            bounds.right <= window.innerWidth + 1 &&
            style.visibility !== "hidden",
          active: { tag: activeElement.tagName, text: activeElement.textContent?.trim() },
          bounds: { top: bounds.top, bottom: bounds.bottom },
          scrollY: window.scrollY,
          documentHeight: document.documentElement.scrollHeight,
          bodyHeight: document.body.scrollHeight,
          viewport: { width: window.innerWidth, height: window.innerHeight },
          auth: measure(".auth"),
          panel: measure(".auth__panel"),
          card: measure(".auth-card"),
          form: measure(".auth-form"),
        };
      });
    expect(focusState?.visible, JSON.stringify(focusState)).toBe(true);
  }
}

async function pickScheduleAndHandoff(
  page: import("@playwright/test").Page,
  intent: "login" | "register",
  date = futureDate(20),
  time = "10:30",
): Promise<void> {
  const configurator = page.locator(".package-configurator");
  await configurator.getByRole("radio", { name: /regular|reguler/i }).click();
  await configurator.getByRole("radio", { name: /60/ }).click();
  await pickCalendarDate(page, date);
  await page
    .getByRole("radiogroup", { name: /^waktu$|^time$/i })
    .getByRole("radio", { name: time })
    .check();
  await page.locator(`[data-booking-handoff-${intent}]`).click();
}

test("booking handoff shows published treatment & schedule summary for both packages and preserves language changes", async ({
  page,
}) => {
  const targetDate = futureDate(20);
  for (const treatment of [
    { slug: "nezuko", name: "Nezuko", price: "Rp 199.000" },
    { slug: "nezuko-vip", name: "Nezuko VIP", price: "Rp 299.000" },
  ]) {
    await page.goto(
      "/booking?service=" +
        treatment.slug +
        "&name=Forged%20treatment&starting_price=1",
    );
    await expect(page).toHaveURL(
      new RegExp(`/booking\\?(?=.*service=${treatment.slug})`),
    );
    await expect(page.locator("[data-booking-guest-gate]")).toBeVisible();
    await pickScheduleAndHandoff(page, "login", targetDate, "10:30");
    await expect(page).toHaveURL(/\/login$/);

    const context = page.locator(contextSelector);
    await expect(context).toBeVisible();
    await expect(context.getByText(treatment.name, { exact: true })).toBeVisible();
    await expect(context.getByText(treatment.price, { exact: true })).toBeVisible();
    await expect(context.locator("[data-booking-auth-schedule]")).toContainText(
      "10:30 WIB",
    );
    await expect(context.locator("[data-booking-auth-change]")).toBeVisible();
    await expect(page.getByText("Forged treatment", { exact: true })).toHaveCount(0);

    await page.getByRole("button", { name: "EN", exact: true }).click();
    await expect(context.getByText(/total|price/i).first()).toBeVisible();
    await expect(context.locator("[data-booking-auth-change]")).toContainText(
      /change/i,
    );
    await page.getByRole("button", { name: "ID", exact: true }).click();
    await expect(context.locator("[data-booking-auth-change]")).toContainText(
      /ubah/i,
    );
  }
});

test("existing customers sign in and return to the selected treatment and schedule", async ({
  page,
}) => {
  const email = "booking-handoff-existing@example.com";
  const targetDate = futureDate(21);

  await registerCustomer(page, email);
  await verifyCustomer(page, email);

  await page.locator('button[aria-controls="account-menu"]').click();
  await page
    .locator("#account-menu")
    .getByRole("button", { name: /keluar|log out/i })
    .click();
  await expect(page).toHaveURL("/");

  await page.goto("/booking?service=nezuko-vip");
  await expect(page.locator("[data-booking-guest-gate]")).toBeVisible();
  await pickScheduleAndHandoff(page, "login", targetDate, "14:00");
  await expect(page).toHaveURL(/\/login$/);
  const context = page.locator(contextSelector);
  await expect(context.getByText("Nezuko VIP", { exact: true })).toBeVisible();
  await expect(context.locator("[data-booking-auth-schedule]")).toContainText(
    "14:00 WIB",
  );

  await page.getByLabel(/^email$/i).fill(email);
  await page.getByLabel(/^kata sandi$|^password$/i).fill(customerPassword);
  await page.getByRole("button", { name: /^masuk$|^log in$/i }).click();

  await expect(page).toHaveURL(/\/booking\?(?=.*service=nezuko-vip)/);
  const params = new URL(page.url()).searchParams;
  expect(params.get("service")).toBe("nezuko-vip");
  expect(params.get("date")).toBe(targetDate);
  expect(params.get("time")).toBe("14:00");
  await expect(page.locator('#f-time input[value="14:00"]')).toBeChecked();
});

test("new customers keep treatment and schedule context through registration errors and verification", async ({
  page,
}) => {
  const email = "booking-handoff-new@example.com";
  const targetDate = futureDate(22);

  await page.goto("/");
  const card = page.getByRole("article", { name: "Nezuko", exact: true });
  await expect(card).toHaveAttribute("data-package-variant", "compact");
  await expect(card.locator("[data-booking-auth-note]")).toHaveCount(0);
  await card
    .getByRole("link", { name: /pilih jadwal|choose time|reservasi|book/i })
    .click();
  await expect(page).toHaveURL(/\/booking\?service=nezuko$/);

  await pickScheduleAndHandoff(page, "register", targetDate, "11:00");
  await expect(page).toHaveURL(/\/register$/);

  const registerContext = page.locator(contextSelector);
  await expect(registerContext.getByText("Nezuko", { exact: true })).toBeVisible();
  await expect(
    registerContext.locator("[data-booking-auth-schedule]"),
  ).toContainText("11:00 WIB");
  await page.getByRole("button", { name: /buat akun|create account/i }).click();
  await expect(page).toHaveURL(/\/register$/);
  await expect(page.getByText(/required|wajib/i).first()).toBeVisible();
  await expect(registerContext.getByText("Nezuko", { exact: true })).toBeVisible();

  await registerCustomer(page, email, { navigate: false });
  await expect(page).toHaveURL(/\/verify-email$/);

  const verifyContext = page.locator(contextSelector);
  await expect(verifyContext.getByText("Nezuko", { exact: true })).toBeVisible();
  await expect(verifyContext.locator("[data-booking-auth-change]")).toHaveCount(
    0,
  );
  await verifyCustomer(page, email, /\/booking\?(?=.*service=nezuko)/);
  const params = new URL(page.url()).searchParams;
  expect(params.get("service")).toBe("nezuko");
  expect(params.get("date")).toBe(targetDate);
  expect(params.get("time")).toBe("11:00");
});

test("booking-context auth layouts and keyboard focus work at 320, 390, and 1440 pixels", async ({
  page,
}, testInfo) => {
  const screenshotDirectory = testInfo.outputPath("auth-context-screenshots");
  await mkdir(screenshotDirectory, { recursive: true });

  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto("/booking?service=nezuko");
  await pickScheduleAndHandoff(page, "login", futureDate(23), "10:00");
  await expect(page).toHaveURL(/\/login$/);

  for (const viewport of [
    { width: 320, height: 640 },
    { width: 390, height: 844 },
    { width: 1440, height: 900 },
  ]) {
    await page.setViewportSize(viewport);
    await page.goto("/login");
    await expect(page.locator(contextSelector)).toBeVisible();
    await assertNoHorizontalOverflow(page);
    await assertKeyboardFocusVisible(page, 6);

    if (viewport.width === 390) {
      await page.screenshot({
        path: path.join(screenshotDirectory, "booking-context-login.png"),
        fullPage: true,
      });
    }

    await page.goto("/register");
    const registrationContext = page.locator(contextSelector);
    await expect(registrationContext).toBeVisible();
    await assertNoHorizontalOverflow(page);
    await assertKeyboardFocusVisible(page, 8);

    if (viewport.width === 390) {
      await page.screenshot({
        path: path.join(screenshotDirectory, "booking-context-register.png"),
        fullPage: true,
      });
    }
  }

  await registerCustomer(page, "booking-handoff-layout@example.com", {
    navigate: false,
  });
  await expect(page).toHaveURL(/\/verify-email$/);

  for (const viewport of [
    { width: 320, height: 640 },
    { width: 390, height: 844 },
    { width: 1440, height: 900 },
  ]) {
    await page.setViewportSize(viewport);
    const verificationContext = page.locator(contextSelector);
    await expect(verificationContext).toBeVisible();
    await assertNoHorizontalOverflow(page);
    await assertKeyboardFocusVisible(page, 6);

    if (viewport.width === 390) {
      await page.screenshot({
        path: path.join(screenshotDirectory, "booking-context-verification.png"),
        fullPage: true,
      });
    }
  }
});
