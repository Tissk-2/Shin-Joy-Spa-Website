import { translate } from "@/composables/useLanguage";
import type { Locale } from "@/types";

export interface ContactPhone {
  label: string;
  phone: string;
  phoneUrl: string;
  whatsappUrl: string | null;
}

export interface ContactInformation {
  address: string;
  hours: string;
  phone: string;
  phoneUrl: string;
  whatsappUrl: string | null;
  secondaryPhone: string;
  secondaryPhoneUrl: string;
  secondaryWhatsappUrl: string | null;
  phones: readonly ContactPhone[];
  mapEmbedUrl: string;
  directionsUrl: string;
}

export function normalizeContactPhone(value: string): string | null {
  const input = value.trim();
  const plusCount = [...input].filter((character) => character === "+").length;
  if (
    !input ||
    !/^[+\d().\s-]+$/.test(input) ||
    (plusCount > 0 && (!input.startsWith("+") || plusCount !== 1))
  ) {
    return null;
  }

  let digits = input.replace(/\D/g, "");
  const hasPlusPrefix = input.startsWith("+");
  const has00Prefix = !hasPlusPrefix && digits.startsWith("00");

  if (hasPlusPrefix) {
    if (digits.startsWith("0")) return null;
  } else if (has00Prefix) {
    digits = digits.slice(2);
    if (digits.startsWith("0")) return null;
  } else if (digits.startsWith("0")) {
    digits = `62${digits.slice(1)}`;
  } else if (!digits.startsWith("62")) {
    return null;
  }

  // The domestic trunk zero cannot follow Indonesia's country code.
  if (digits.startsWith("620")) return null;

  if (digits.length < 8 || digits.length > 15) return null;
  if (digits.startsWith("62") && digits.length < 11) return null;

  return digits;
}

const MAP_VENUE_PREFIX = "Shin Joy Spa";
const MAP_CITY_SUFFIX = "Malang";

export function formatMapQuery(address: string): string {
  const trimmed = address.trim();
  if (!trimmed) return `${MAP_VENUE_PREFIX}, ${MAP_CITY_SUFFIX}`;

  const hasVenue = /\bshin joy spa\b/i.test(trimmed);
  const hasCity = /\bmalang\b/i.test(trimmed);

  return [
    hasVenue ? null : MAP_VENUE_PREFIX,
    trimmed,
    hasCity ? null : MAP_CITY_SUFFIX,
  ]
    .filter((part): part is string => Boolean(part))
    .join(", ");
}

function mapUrl(address: string, embed: boolean): string {
  const url = new URL("https://www.google.com/maps");
  url.searchParams.set("q", formatMapQuery(address));
  if (embed) url.searchParams.set("output", "embed");
  return url.toString();
}

export function resolveContactInformation(locale: Locale): ContactInformation {
  const address = translate(locale, "loc.address");
  const phone = translate(locale, "loc.phone");
  const secondaryPhone = translate(locale, "loc.phoneSecondary");
  const normalizedPhone = normalizeContactPhone(phone);
  const normalizedSecondary = normalizeContactPhone(secondaryPhone);
  const phoneUrl = `tel:${phone.replace(/[^+\d]/g, "")}`;
  const whatsappUrl = normalizedPhone
    ? `https://wa.me/${normalizedPhone}`
    : null;
  const secondaryPhoneUrl = `tel:${secondaryPhone.replace(/[^+\d]/g, "")}`;
  const secondaryWhatsappUrl = normalizedSecondary
    ? `https://wa.me/${normalizedSecondary}`
    : null;

  const phones: ContactPhone[] = [
    {
      label: translate(locale, "loc.phoneAdmin1"),
      phone,
      phoneUrl,
      whatsappUrl,
    },
    ...(secondaryPhone
      ? [
          {
            label: translate(locale, "loc.phoneAdmin2"),
            phone: secondaryPhone,
            phoneUrl: secondaryPhoneUrl,
            whatsappUrl: secondaryWhatsappUrl,
          },
        ]
      : []),
  ];

  return {
    address,
    hours: translate(locale, "loc.hours"),
    phone,
    phoneUrl,
    whatsappUrl,
    secondaryPhone,
    secondaryPhoneUrl,
    secondaryWhatsappUrl,
    phones,
    mapEmbedUrl: mapUrl(address, true),
    directionsUrl: mapUrl(address, false),
  };
}
