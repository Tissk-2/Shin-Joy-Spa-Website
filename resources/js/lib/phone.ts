const PHONE_PATTERN = /^\+?[\d\s().-]{8,}$/;

export function isValidPhoneNumber(value: unknown): boolean {
  if (typeof value !== "string") {
    return false;
  }

  const phone = value.trim();
  if (!PHONE_PATTERN.test(phone)) {
    return false;
  }

  const digits = phone.replace(/\D/g, "");
  return digits.length >= 8 && digits.length <= 15;
}
