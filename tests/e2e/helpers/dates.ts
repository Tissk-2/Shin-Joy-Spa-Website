import { expect, type Page } from "@playwright/test";

// A Jakarta calendar date this many days from now, as YYYY-MM-DD: inside the
// 365-day booking window, and never today, so every listed time is still ahead.
export function futureDate(days: number): string {
  const jakarta = new Date(Date.now() + 7 * 60 * 60 * 1000);
  jakarta.setUTCDate(jakarta.getUTCDate() + days);

  return jakarta.toISOString().slice(0, 10);
}

// Selects YYYY-MM-DD from the always-open customer DateTimePicker calendar.
export async function pickCalendarDate(
  page: Page,
  iso: string,
  calendarSelector = "#f-date",
): Promise<void> {
  const calendar = page.locator(calendarSelector);
  const targetMonth = iso.slice(0, 7);
  const targetDay = calendar.locator(
    `button[data-date="${iso}"]:not(.dtp__day--other)`,
  );

  for (let step = 0; step < 15; step += 1) {
    if ((await targetDay.count()) > 0) {
      await targetDay.click();
      return;
    }
    const visibleDate = await calendar
      .locator("button.dtp__day:not(.dtp__day--other)")
      .first()
      .getAttribute("data-date");
    const visibleMonth = visibleDate?.slice(0, 7) ?? "";
    const navSelector =
      visibleMonth !== "" && visibleMonth > targetMonth
        ? "[data-picker-previous]"
        : "[data-picker-next]";
    await calendar.locator(navSelector).click();
  }

  await expect(targetDay).toHaveCount(1);
  await targetDay.click();
}

export async function expectCalendarDateSelected(
  page: Page,
  iso: string,
  calendarSelector = "#f-date",
): Promise<void> {
  await expect(
    page
      .locator(calendarSelector)
      .locator(`td[aria-selected="true"] button[data-date="${iso}"]`),
  ).toHaveCount(1);
}
