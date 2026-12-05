import type { BookingDetailData, Locale } from "@/types";

function escapeIcsText(value: string): string {
  return value
    .replaceAll("\\", "\\\\")
    .replaceAll("\r\n", "\\n")
    .replaceAll("\n", "\\n")
    .replaceAll(",", "\\,")
    .replaceAll(";", "\\;");
}

function formatUtcStamp(date: Date): string {
  const pad = (n: number) => String(n).padStart(2, "0");
  return (
    `${date.getUTCFullYear()}` +
    `${pad(date.getUTCMonth() + 1)}` +
    `${pad(date.getUTCDate())}T` +
    `${pad(date.getUTCHours())}` +
    `${pad(date.getUTCMinutes())}` +
    `${pad(date.getUTCSeconds())}Z`
  );
}

export function buildBookingIcs(
  booking: BookingDetailData,
  locale: Locale,
  address: string,
  now = new Date(),
): string {
  const offset =
    booking.appointment.timezone === "Asia/Jakarta" ? "+07:00" : "Z";
  const start = new Date(
    `${booking.appointment.date}T${booking.appointment.time}:00${offset}`,
  );
  const end = new Date(
    start.getTime() + Math.max(1, booking.totalDurationMinutes) * 60_000,
  );
  const packageName =
    locale === "id" ? booking.package.nameId : booking.package.nameEn;
  const summary = `Shin Joy Spa — ${packageName}`;
  const descriptionParts = [
    locale === "id"
      ? `Kode reservasi: ${booking.reference}`
      : `Booking code: ${booking.reference}`,
    locale === "id"
      ? `Durasi: ${booking.totalDurationMinutes} menit`
      : `Duration: ${booking.totalDurationMinutes} min`,
  ];
  if (booking.room) {
    descriptionParts.push(
      locale === "id" ? `Ruangan: ${booking.room}` : `Room: ${booking.room}`,
    );
  }

  const lines = [
    "BEGIN:VCALENDAR",
    "VERSION:2.0",
    "PRODID:-//Shin Joy Spa//Booking//EN",
    "CALSCALE:GREGORIAN",
    "METHOD:PUBLISH",
    "BEGIN:VEVENT",
    `UID:${escapeIcsText(booking.reference)}@shinjoyspa.web.id`,
    `DTSTAMP:${formatUtcStamp(now)}`,
    `DTSTART:${formatUtcStamp(start)}`,
    `DTEND:${formatUtcStamp(end)}`,
    `SUMMARY:${escapeIcsText(summary)}`,
    `LOCATION:${escapeIcsText(address)}`,
    `DESCRIPTION:${escapeIcsText(descriptionParts.join("\n"))}`,
    "END:VEVENT",
    "END:VCALENDAR",
  ];

  return `${lines.join("\r\n")}\r\n`;
}

export function downloadBookingIcs(
  booking: BookingDetailData,
  locale: Locale,
  address: string,
): void {
  const content = buildBookingIcs(booking, locale, address);
  const blob = new Blob([content], { type: "text/calendar;charset=utf-8" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `shin-joy-spa-${booking.reference}.ics`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}
