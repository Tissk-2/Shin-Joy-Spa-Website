import type {
  AdminBookingSummaryData,
  BookingAppointmentData,
  Locale,
} from "@/types";

/** Display helpers shared by the admin booking pages. */

const idrFormatter = new Intl.NumberFormat("id-ID");
const dayFormatters = new Map<string, Intl.DateTimeFormat>();
const relativeFormatters = new Map<Locale, Intl.RelativeTimeFormat>();

function intlLocale(language: Locale): string {
  return language === "id" ? "id-ID" : "en-GB";
}

type DayStyle = "long" | "medium" | "short" | "axis" | "weekday" | "full";

function dayFormatter(language: Locale, style: DayStyle): Intl.DateTimeFormat {
  const key = `${language}:${style}`;
  let formatter = dayFormatters.get(key);
  if (!formatter) {
    const options: Intl.DateTimeFormatOptions =
      style === "long"
        ? { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" }
        : style === "medium"
          ? { day: "numeric", month: "short", year: "numeric", timeZone: "UTC" }
          : style === "axis"
            ? { day: "numeric", month: "short", timeZone: "UTC" }
            : style === "weekday" || style === "full"
              ? {
                  weekday: "long",
                  day: "numeric",
                  month: "long",
                  ...(style === "full" ? { year: "numeric" as const } : {}),
                  timeZone: "UTC",
                }
              : {
                  weekday: "short",
                  day: "numeric",
                  month: "short",
                  timeZone: "UTC",
                };
    formatter = new Intl.DateTimeFormat(intlLocale(language), options);
    dayFormatters.set(key, formatter);
  }
  return formatter;
}

function relativeFormatter(language: Locale): Intl.RelativeTimeFormat {
  let formatter = relativeFormatters.get(language);
  if (!formatter) {
    formatter = new Intl.RelativeTimeFormat(intlLocale(language), {
      numeric: "auto",
    });
    relativeFormatters.set(language, formatter);
  }
  return formatter;
}

export function timezoneLabel(timezone: string): string {
  return timezone === "Asia/Jakarta" ? "WIB" : timezone;
}

/** A stored calendar day ("2026-11-18"), never shifted by the viewer's timezone. */
export function formatDay(
  date: string,
  language: Locale,
  style: DayStyle = "long",
): string {
  const [year, month, day] = date.split("-").map(Number);
  return dayFormatter(language, style).format(
    new Date(Date.UTC(year, month - 1, day)),
  );
}

export function formatAppointment(
  appointment: BookingAppointmentData,
  language: Locale,
): string {
  return `${formatDay(appointment.date, language)}, ${appointment.time} ${timezoneLabel(appointment.timezone)}`;
}

export function formatPrice(amount: number): string {
  return `Rp ${idrFormatter.format(amount)}`;
}

export function packageName(
  booking: Pick<AdminBookingSummaryData, "package">,
  language: Locale,
): string {
  return language === "id" ? booking.package.nameId : booking.package.nameEn;
}

/**
 * Compact 11-character references (SJ-XXXXXXXX) fit in full; longer legacy
 * ULID references collapse to their last six characters while search matches any part.
 */
export function shortReference(reference: string): string {
  return reference.length > 12 ? `…${reference.slice(-6)}` : reference;
}

/** "3 hours ago" / "3 jam yang lalu", rounded to the largest whole unit. */
export function timeAgo(
  iso: string,
  language: Locale,
  now: number = Date.now(),
): string {
  const minutes = Math.max(0, Math.round((now - Date.parse(iso)) / 60000));
  const format = relativeFormatter(language);
  if (minutes < 60) return format.format(-minutes, "minute");
  if (minutes < 60 * 24)
    return format.format(-Math.floor(minutes / 60), "hour");
  return format.format(-Math.floor(minutes / (60 * 24)), "day");
}

/** The parts of a stored day for a date tile: "Kam", "3", "Des". */
export function dayParts(
  date: string,
  language: Locale,
): { weekday: string; day: string; month: string } {
  const [year, month, day] = date.split("-").map(Number);
  const parts = new Intl.DateTimeFormat(intlLocale(language), {
    weekday: "short",
    day: "numeric",
    month: "short",
    timeZone: "UTC",
  }).formatToParts(new Date(Date.UTC(year, month - 1, day)));
  const part = (type: Intl.DateTimeFormatPartTypes): string =>
    (parts.find((item) => item.type === type)?.value ?? "").replace(".", "");
  return { weekday: part("weekday"), day: part("day"), month: part("month") };
}

/** "10:00" plus 90 minutes is "11:30"; wraps past midnight. */
export function addMinutes(time: string, minutes: number): string {
  const [hours, mins] = time.split(":").map(Number);
  const total = (((hours * 60 + mins + minutes) % 1440) + 1440) % 1440;
  return `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

/** Today's calendar day at the spa ("2026-12-02"). */
export function spaToday(now: Date = new Date()): string {
  return new Intl.DateTimeFormat("en-CA", { timeZone: "Asia/Jakarta" }).format(
    now,
  );
}

/** A stored calendar day moved by whole days: ("2026-12-31", 1) is "2027-01-01". */
export function shiftDay(date: string, days: number): string {
  const [year, month, day] = date.split("-").map(Number);
  return new Date(Date.UTC(year, month - 1, day + days))
    .toISOString()
    .slice(0, 10);
}
