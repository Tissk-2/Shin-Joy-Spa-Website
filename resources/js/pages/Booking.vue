<script setup lang="ts">
import { Head, Link, useForm, usePage } from "@inertiajs/vue3";
import {
  ArrowLeft,
  ArrowRight,
  ExternalLink,
  ShieldCheck,
} from "lucide-vue-next";
import { computed, nextTick, ref, watch } from "vue";
import PackageConfigurator from "@/components/PackageConfigurator.vue";
import RoomAvailability from "@/components/booking/RoomAvailability.vue";
import DateTimePicker from "@/components/booking/DateTimePicker.vue";
import { useContactInformation } from "@/composables/useContactInformation";
import { useLanguage } from "@/composables/useLanguage";
import { useMonthAvailability } from "@/composables/useMonthAvailability";
import { useRoomAvailability } from "@/composables/useRoomAvailability";
import {
  availabilityQueryKey,
  jakartaAppointment,
  slotTimeStates,
} from "@/lib/roomAvailability";
import {
  buildBookingSubmissionPayload,
  jakartaTimeIso,
  todayIso,
  treatmentFitsBusinessHours,
  timeSlots,
  validateBooking,
  type BookingErrors,
  type BookingSubmissionInput,
} from "@/lib/booking";
import {
  guestCoverage,
  selectionTotal,
  type ServiceSelection,
} from "@/lib/serviceSelection";
import MainLayout from "@/layouts/MainLayout.vue";
import type {
  AppPageProps,
  PackageData,
  PaymentPreference,
  TreatmentMode,
} from "@/types";

interface Details {
  name: string;
  phone: string;
  date: string;
  time: string;
  guests: number;
  notes: string;
  payment_preference: PaymentPreference;
}
type BookingForm = Details &
  ServiceSelection & {
    submission_key: string;
    expected_total_price_idr: number;
  };
type SubmittedField = keyof BookingForm;
const errorIds: Record<SubmittedField, string> = {
  name: "f-name-error",
  phone: "f-phone-error",
  date: "f-date-error",
  time: "f-time-error",
  guests: "f-guests-error",
  notes: "f-notes-error",
  payment_preference: "f-payment-error",
  service: "booking-service-error",
  mode: "booking-selection-error",
  duration: "booking-selection-error",
  extension: "booking-selection-error",
  submission_key: "booking-submit-error",
  expected_total_price_idr: "booking-submit-error",
};
const selectionErrorFields = ["mode", "duration", "extension"] as const;

const props = defineProps<{
  packages: PackageData[];
  selection: ServiceSelection;
  submissionKey: string;
  availabilityEnabled?: boolean;
  bookingHorizonDays?: number | null;
  onlinePaymentsEnabled?: boolean;
  // What was typed before the session ended, kept on the server for after sign-in.
  draft?: {
    date: string | null;
    time: string | null;
    guests: number | null;
    notes: string | null;
  } | null;
}>();
const page = usePage<AppPageProps>();
const { language, tr } = useLanguage();
const displayDateFormatter = computed(
  () =>
    new Intl.DateTimeFormat(language.value === "id" ? "id-ID" : "en-GB", {
      timeZone: "UTC",
      weekday: "long",
      day: "numeric",
      month: "long",
      year: "numeric",
    }),
);
const idrFormatter = new Intl.NumberFormat("id-ID");
// The same long date as the booking page, e.g. "Kamis, 3 Desember 2026".
const displayDate = computed(() => {
  const day = new Date(`${bookingForm.date}T00:00:00Z`);
  if (!bookingForm.date || Number.isNaN(day.getTime())) return bookingForm.date;
  return displayDateFormatter.value.format(day);
});
const contactInformation = useContactInformation();
const user = page.props.auth.user;
const initialPackage = props.packages.find(
  (item) => item.slug === props.selection.service,
);
const initialCoverage = initialPackage
  ? guestCoverage(initialPackage)
  : { min: 1, max: 4 };
// Open on the package's first treatment type (Reguler when it has one), so its
// durations show at once instead of behind an extra choice.
function firstMode(item: PackageData | undefined): TreatmentMode | "" {
  return (
    (["regular", "double_therapist"] as const).find((mode) =>
      item?.variants.some((variant) => variant.mode === mode),
    ) ?? ""
  );
}
const initialMode = props.selection.mode || firstMode(initialPackage);
const bookingForm = useForm<BookingForm>({
  name: user?.name ?? "",
  phone: user?.phone ?? "",
  service: props.selection.service,
  mode: initialMode,
  duration: props.selection.duration,
  extension: props.selection.extension,
  date: props.draft?.date ?? "",
  time: props.draft?.time ?? "",
  guests:
    props.draft?.guests &&
    props.draft.guests >= initialCoverage.min &&
    props.draft.guests <= initialCoverage.max
      ? props.draft.guests
      : initialCoverage.min,
  notes: props.draft?.notes ?? "",
  payment_preference: "at_spa",
  submission_key: props.submissionKey,
  expected_total_price_idr: 0,
});
const localErrors = ref<BookingErrors>({});
const reviewing = ref(false);
const reviewHeading = ref<HTMLHeadingElement | null>(null);
const nameInput = ref<HTMLInputElement | null>(null);
const recoveryRegion = ref<HTMLDivElement | null>(null);
const serverErrorSummary = ref<HTMLParagraphElement | null>(null);
const serverErrorTargets: Partial<Record<SubmittedField, string>> = {
  name: "#f-name",
  phone: "#f-phone",
  date: "#f-date",
  time: "#f-time",
  guests: "#f-guests",
  notes: "#f-notes",
  payment_preference: "[data-booking-payment-group]",
  service: "[data-booking-service-group]",
  mode: "[data-booking-selection-group]",
  duration: "[data-booking-selection-group]",
  extension: "[data-booking-selection-group]",
};

async function focusAfterRender(
  target: () => HTMLElement | null,
): Promise<void> {
  await nextTick();
  target()?.focus();
}

async function focusSubmissionError(
  errors: Record<string, string>,
): Promise<void> {
  await nextTick();
  if (errors.submission_key || errors.expected_total_price_idr) {
    recoveryRegion.value?.focus();
    return;
  }

  const invalidField = Object.keys(errors).find(
    (field): field is SubmittedField => field in serverErrorTargets,
  );
  const selector = invalidField ? serverErrorTargets[invalidField] : undefined;
  const target = selector
    ? document.querySelector<HTMLElement>(selector)
    : serverErrorSummary.value;
  (target ?? serverErrorSummary.value)?.focus();
}
const hasServerErrors = computed(
  () => Object.keys(bookingForm.errors).length > 0,
);
const recoveryRequired = computed(() =>
  Boolean(
    bookingForm.errors.submission_key ||
    bookingForm.errors.expected_total_price_idr,
  ),
);
const selected = computed<ServiceSelection>({
  get: () => ({
    service: bookingForm.service,
    mode: bookingForm.mode,
    duration: bookingForm.duration,
    extension: bookingForm.extension,
  }),
  set: (value) => {
    bookingForm.service = value.service;
    bookingForm.mode = value.mode;
    bookingForm.duration = value.duration;
    bookingForm.extension = value.extension;
    localErrors.value = {};
  },
});
const servicePackage = computed(() =>
  props.packages.find((item) => item.slug === selected.value.service),
);
// Booking buttons may open the form without a package: it is chosen here,
// so nobody is sent back to the menu first.
function choosePackage(slug: string): void {
  const item = props.packages.find((candidate) => candidate.slug === slug);
  if (!item || item.slug === selected.value.service) return;
  selected.value = {
    service: item.slug,
    mode: firstMode(item),
    duration: null,
    extension: "",
  };
}
function choiceName(item: PackageData): string {
  return language.value === "id" ? item.nameId : item.nameEn;
}
function startingPrice(item: PackageData): string {
  const prices = item.variants.map((variant) => variant.price);
  return prices.length
    ? `${tr("menu.from")} Rp ${idrFormatter.format(Math.min(...prices))}`
    : "";
}
const coverage = computed(() =>
  servicePackage.value
    ? guestCoverage(servicePackage.value)
    : { min: 1, max: 4 },
);
const guestOptions = computed(() => {
  const options: number[] = [];
  for (let guest = coverage.value.min; guest <= coverage.value.max; guest++)
    options.push(guest);
  return options;
});
watch(
  coverage,
  (range) => {
    bookingForm.guests = Math.min(
      range.max,
      Math.max(range.min, bookingForm.guests),
    );
  },
  { flush: "sync" },
);
const total = computed(() =>
  servicePackage.value
    ? selectionTotal(servicePackage.value, selected.value, bookingForm.guests)
    : { duration: 0, price: 0 },
);
const pricingVerified = computed(
  () => servicePackage.value?.pricingVerified === true,
);
const pricingBasisLabel = computed(() =>
  tr(bookingForm.guests === 1 ? "b.totalGuest" : "b.totalGuests", {
    count: bookingForm.guests,
  }),
);
const availabilityEnabled = computed(() => props.availabilityEnabled === true);
const onlinePaymentsEnabled = computed(
  () => props.onlinePaymentsEnabled === true,
);
const paymentPreferenceLabel = computed(() =>
  bookingForm.payment_preference === "online"
    ? tr("bookings.payment.onlineShort")
    : tr("bookings.payment.atSpaShort"),
);
const visibleMonth = ref((bookingForm.date || todayIso()).slice(0, 7));
const availabilityQuery = computed(() => {
  const candidate = selected.value;
  const service = servicePackage.value;
  if (
    !service?.variants.some(
      (variant) =>
        variant.mode === candidate.mode &&
        variant.duration === candidate.duration,
    ) ||
    (candidate.extension &&
      !service.extensions.some(
        (extension) =>
          extension.mode === candidate.mode &&
          extension.code === candidate.extension,
      ))
  )
    return null;
  return { ...candidate, date: bookingForm.date, guests: bookingForm.guests };
});
const monthAvailabilityQuery = computed(() => {
  const base = availabilityQuery.value;
  if (!base) return null;
  return {
    service: base.service,
    mode: base.mode,
    duration: base.duration,
    extension: base.extension,
    month: visibleMonth.value,
    guests: base.guests,
  };
});
const availability = useRoomAvailability(
  availabilityEnabled,
  availabilityQuery,
);
const monthAvailability = useMonthAvailability(
  availabilityEnabled,
  monthAvailabilityQuery,
);
const {
  slots: roomSlots,
  status: availabilityStatus,
  generatedAt: availabilityGeneratedAt,
} = availability;
const { fullDates: monthFullDates } = monthAvailability;
// Compare the query by value: re-sent props after a server error or locale switch
// rebuild the query object without changing the selection, and must not wipe the time.
watch(
  [() => availabilityQueryKey(availabilityQuery.value), availabilityEnabled],
  () => {
    if (availabilityEnabled.value) bookingForm.time = "";
  },
  { flush: "sync" },
);
function refreshAvailability(): void {
  void availability.refresh();
  void monthAvailability.refresh();
}
const availabilityAllowsTime = computed(
  () =>
    !availabilityEnabled.value ||
    (availability.status.value === "success" &&
      roomSlots.value.some(
        (slot) =>
          jakartaAppointment(slot.start_at).date === bookingForm.date &&
          jakartaAppointment(slot.start_at).time === bookingForm.time &&
          slot.rooms.some((room) => room.available),
      )),
);
// Every checked time with its room state: one room left, or none (still listed, greyed out).
const slotStates = computed(() =>
  availabilityEnabled.value && availability.status.value === "success"
    ? slotTimeStates(roomSlots.value)
    : null,
);
const availableTimeSlots = computed(() => {
  if (availabilityEnabled.value) return slotStates.value?.times ?? [];
  const isToday = bookingForm.date === todayIso();
  const nowTime = isToday ? jakartaTimeIso() : "";
  return timeSlots.filter(
    (slot) =>
      (!isToday || slot > nowTime) &&
      (total.value.duration > 0
        ? treatmentFitsBusinessHours(slot, total.value.duration)
        : (servicePackage.value?.variants.some((variant) =>
            treatmentFitsBusinessHours(slot, variant.duration),
          ) ?? false)),
  );
});
const selectableTimeSlots = computed(() =>
  availableTimeSlots.value.filter(
    (slot) => slotStates.value?.states[slot] !== "full",
  ),
);
watch(
  [selectableTimeSlots, availabilityStatus, reviewing],
  ([slots, status, isReviewing]) => {
    if (
      !isReviewing &&
      bookingForm.time &&
      (!availabilityEnabled.value || status === "success") &&
      !slots.includes(bookingForm.time)
    )
      bookingForm.time = "";
  },
  { flush: "sync" },
);
// Why the time list is empty, when the reason is not simply that nothing is free.
const timesEmptyText = computed(() =>
  !servicePackage.value
    ? tr("dtp.pickService")
    : !availabilityEnabled.value || !bookingForm.date
      ? undefined
      : availabilityStatus.value === "loading"
        ? tr("dtp.checking")
        : availabilityStatus.value !== "success"
          ? tr("dtp.seeBelow")
          : undefined,
);
const restartHref = computed(() => {
  const params = new URLSearchParams({
    service: bookingForm.service,
    mode: bookingForm.mode,
    duration: String(bookingForm.duration ?? ""),
    extension: bookingForm.extension,
  });
  return `/booking?${params.toString()}`;
});
const packageName = computed(() =>
  servicePackage.value
    ? language.value === "id"
      ? servicePackage.value.nameId
      : servicePackage.value.nameEn
    : tr("b.sumempty"),
);
const modeLabel = computed(() =>
  selected.value.mode === "regular"
    ? language.value === "id"
      ? "Reguler"
      : "Regular"
    : selected.value.mode === "double_therapist"
      ? language.value === "id"
        ? "Dua terapis"
        : "Double therapist"
      : tr("b.sumempty"),
);
const labels = computed(() =>
  language.value === "id"
    ? {
        pickPrompt: "Pilih paket terlebih dahulu dari menu perawatan.",
        pickLink: "Pilih paket",
        review: "Tinjau reservasi Anda",
        action: "Tinjau reservasi",
        noReservation: "Reservasi belum dikirim",
        edit: "Ubah detail",
        confirm: "Konfirmasi reservasi",
        pending: "Mengirim reservasi",
        retry: "Periksa kembali detail reservasi Anda.",
        restart: "Mulai reservasi baru",
        existing: "Lihat reservasi saya",
        refreshPrice: "Muat harga terbaru",
        mode: "Jenis perawatan",
        base: "Durasi dasar",
        extension: "Tambahan",
        noExtension: "Tanpa tambahan",
        notProvided: "Tidak dicantumkan",
        noNotes: "Belum ada catatan",
        approvalNote:
          "Setelah dikirim, reservasi Anda menunggu persetujuan staf. Belum ada yang dipesan sampai staf mengonfirmasinya.",
        estimateScope:
          "Total ini mencakup perawatan yang dipilih dan tambahan apa pun untuk satu tamu. Paket ini dapat dipesan online untuk satu tamu sampai spa mengonfirmasi harga rombongan; untuk rombongan, silakan hubungi kami.",
        intro:
          "Pilih perawatan dan jadwal, lalu tinjau sebelum mengirim. Staf mengonfirmasi setiap reservasi.",
        back: "Menu perawatan",
        s1: "Paket dan perawatan",
        s1sub: "Pilih paket, jenis perawatan, durasi, dan tambahan bila perlu.",
        packageChoice: "Paket",
        s2: "Jadwal kunjungan",
        s2sub: "Pilih hari, waktu mulai, dan jumlah tamu.",
        s3: "Data tamu dan catatan",
        s3sub:
          "Staf dapat menggunakan nomor ini untuk menghubungi Anda tentang reservasi.",
        help: "Perlu bantuan reservasi?",
        concierge: "Chat di WhatsApp",
        paymentMethod: "Metode pembayaran",
        payOnline: "Bayar online (QRIS via Midtrans)",
        payOnlineHint:
          "Kamar ditahan 15 menit dan reservasi langsung dikonfirmasi begitu pembayaran QRIS diterima.",
        payAtSpa: "Bayar di spa",
        payAtSpaHint:
          "Bayar saat berkunjung, setelah staf mengonfirmasi ketersediaan terapis.",
      }
    : {
        pickPrompt: "Choose a package from the treatment menu first.",
        pickLink: "Choose a package",
        review: "Review your booking",
        action: "Review booking",
        noReservation: "No reservation has been submitted yet",
        edit: "Edit details",
        confirm: "Confirm booking",
        pending: "Submitting booking",
        retry: "Please review your booking details.",
        restart: "Start a new booking",
        existing: "View my bookings",
        refreshPrice: "Load current prices",
        mode: "Treatment type",
        base: "Base duration",
        extension: "Extension",
        noExtension: "No extension",
        notProvided: "Not provided",
        noNotes: "No notes provided",
        approvalNote:
          "Once sent, your booking waits for staff approval. Nothing is reserved until staff confirm it.",
        estimateScope:
          "This total covers the selected treatment and any extension for one guest. This package can be booked online for one guest until the spa confirms its group pricing; for a group, please contact us.",
        intro:
          "Choose a treatment and a time, then review before sending. Staff confirm every booking.",
        back: "Treatment menu",
        s1: "Package and treatment",
        s1sub:
          "Choose the package, treatment type, duration and any extension.",
        packageChoice: "Package",
        s2: "Visit schedule",
        s2sub: "Choose the day, start time and number of guests.",
        s3: "Your details and notes",
        s3sub: "Staff may use this number to contact you about your booking.",
        help: "Need booking help?",
        concierge: "Chat on WhatsApp",
        paymentMethod: "Payment method",
        payOnline: "Pay online (QRIS via Midtrans)",
        payOnlineHint:
          "The room is held for 15 minutes and the booking is confirmed as soon as the QRIS payment arrives.",
        payAtSpa: "Pay at the spa",
        payAtSpaHint: "Pay when you visit, after staff confirm the therapist.",
      },
);
const scopeCopy = computed(() =>
  pricingVerified.value
    ? tr(
        servicePackage.value?.pricingBasis === "per_person"
          ? "b.scopePerPerson"
          : "b.scopePerBooking",
      )
    : labels.value.estimateScope,
);
const extensionLabel = computed(() => {
  const extension = servicePackage.value?.extensions.find(
    (item) => item.code === selected.value.extension,
  );
  if (extension)
    return `${extension.duration} ${tr("d.min")} · Rp ${idrFormatter.format(extension.price)}`;
  // Nothing to add to until a length is chosen, like the other empty rows.
  return selected.value.duration ? labels.value.noExtension : "—";
});
const reviewPhone = computed(
  () => bookingForm.phone.trim() || labels.value.notProvided,
);
const reviewNotes = computed(
  () => (bookingForm.notes.trim() && bookingForm.notes) || labels.value.noNotes,
);
function translateError(message?: string): string {
  if (!message) return "";
  if (message === "b.err.dateTooFar") {
    return tr(message, { days: props.bookingHorizonDays ?? 365 });
  }
  return message.startsWith("b.") ? tr(message) : message;
}
function fieldError(field: SubmittedField): string {
  const serverError = bookingForm.errors[field];
  if (serverError) return translateError(serverError);
  if (field === "submission_key" || field === "expected_total_price_idr")
    return "";
  return translateError(localErrors.value[field as keyof BookingErrors]);
}
const selectionErrors = computed(() => {
  const messages: string[] = [];
  for (const field of selectionErrorFields) {
    const message = fieldError(field);
    if (message && !messages.includes(message)) {
      messages.push(message);
    }
  }
  return messages;
});
function describedBy(
  field: SubmittedField,
  extraIds: string[] = [],
): string | undefined {
  const ids = [...extraIds];
  if (fieldError(field)) {
    ids.push(errorIds[field]);
  }
  return ids.length ? ids.join(" ") : undefined;
}
function submit(): void {
  if (bookingForm.processing || recoveryRequired.value) return;

  const nextErrors = validateBooking(
    {
      name: bookingForm.name,
      phone: bookingForm.phone,
      service: bookingForm.service,
      mode: bookingForm.mode,
      duration: bookingForm.duration,
      extension: bookingForm.extension,
      date: bookingForm.date,
      time: bookingForm.time,
      guests: bookingForm.guests,
      notes: bookingForm.notes,
      payment_preference: bookingForm.payment_preference,
    },
    props.packages,
    undefined,
    undefined,
    props.bookingHorizonDays ?? undefined,
  );
  if (availabilityStatus.value === "auth") {
    delete nextErrors.time;
  } else if (!availabilityAllowsTime.value && !nextErrors.time) {
    nextErrors.time = tr("b.err.time");
  }
  localErrors.value = nextErrors;
  if (!Object.keys(localErrors.value).length) {
    if (availabilityStatus.value === "auth") {
      void focusAfterRender(() =>
        document.querySelector<HTMLElement>("[data-availability-login]"),
      );
      return;
    }
    bookingForm.expected_total_price_idr = total.value.price;
    reviewing.value = true;
    void focusAfterRender(() => reviewHeading.value);
    return;
  }

  const invalidField = Object.keys(localErrors.value).find(
    (field): field is keyof BookingErrors => field in localErrors.value,
  );
  const selector = invalidField
    ? serverErrorTargets[invalidField as SubmittedField]
    : undefined;
  void focusAfterRender(() =>
    selector ? document.querySelector<HTMLElement>(selector) : null,
  );
}
function edit(): void {
  if (bookingForm.processing) return;
  const lostTime = availabilityEnabled.value && !availabilityAllowsTime.value;
  reviewing.value = false;
  void focusAfterRender(() =>
    lostTime ? document.querySelector<HTMLElement>("#f-time") : nameInput.value,
  );
}
function confirm(): void {
  if (
    bookingForm.processing ||
    recoveryRequired.value ||
    !availabilityAllowsTime.value
  )
    return;

  const submissionInput: BookingSubmissionInput = {
    name: bookingForm.name,
    phone: bookingForm.phone,
    service: bookingForm.service,
    mode: bookingForm.mode,
    duration: bookingForm.duration,
    extension: bookingForm.extension,
    date: bookingForm.date,
    time: bookingForm.time,
    guests: bookingForm.guests,
    notes: bookingForm.notes,
    payment_preference: bookingForm.payment_preference,
    submission_key: bookingForm.submission_key,
    expected_total_price_idr: bookingForm.expected_total_price_idr,
  };
  const payload = buildBookingSubmissionPayload(submissionInput);
  bookingForm
    .transform(() => payload)
    .post("/bookings", {
      preserveScroll: true,
      onError: (errors) => {
        reviewing.value = false;
        if (availabilityEnabled.value && (errors.time || errors.date)) {
          refreshAvailability();
        }
        void focusSubmissionError(errors);
      },
    });
}
</script>

<template>
  <Head :title="`${tr('b.title')} · Shin Joy Spa Malang`" />
  <MainLayout>
    <header class="bk-head">
      <div class="container">
        <Link class="bk-head__back" href="/services">
          <ArrowLeft aria-hidden="true" />{{ labels.back }}
        </Link>
        <h1>{{ tr("b.title") }}</h1>
        <p>{{ labels.intro }}</p>
      </div>
    </header>

    <section class="section bk-main">
      <div class="container">
        <section
          v-if="reviewing"
          class="form-success show"
          role="status"
          aria-live="polite"
          aria-atomic="true"
        >
          <h2 ref="reviewHeading" class="h3" tabindex="-1">
            {{ labels.review }}
          </h2>
          <p class="muted">
            {{ bookingForm.processing ? labels.pending : labels.noReservation }}
          </p>
          <p class="muted" data-booking-approval-note>
            {{ labels.approvalNote }}
          </p>
          <div class="booking-recap">
            <div class="summary-row">
              <span>{{ tr("b.sumservice") }}</span
              ><span>{{ packageName }}</span>
            </div>
            <div class="summary-row">
              <span>{{ labels.mode }}</span
              ><span>{{ modeLabel }}</span>
            </div>
            <div class="summary-row">
              <span>{{ labels.base }}</span
              ><span>{{ selected.duration }} {{ tr("d.min") }}</span>
            </div>
            <div class="summary-row">
              <span>{{ labels.extension }}</span
              ><span>{{ extensionLabel }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.sumduration") }}</span
              ><span>{{ total.duration }} {{ tr("d.min") }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.sumdate") }}</span
              ><span>{{ displayDate }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.sumtime") }}</span
              ><span>{{
                bookingForm.time ? `${bookingForm.time} WIB` : tr("b.sumempty")
              }}</span>
            </div>
            <div v-if="onlinePaymentsEnabled" class="summary-row">
              <span>{{ labels.paymentMethod }}</span
              ><span>{{ paymentPreferenceLabel }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.fguests") }}</span
              ><span>{{ tr(`b.guest${bookingForm.guests}`) }}</span>
            </div>
            <div class="summary-row summary-row--name">
              <span>{{ tr("b.fname") }}</span
              ><span>{{ bookingForm.name }}</span>
            </div>
            <div class="summary-row summary-row--phone">
              <span>{{ tr("b.fphone") }}</span
              ><span>{{ reviewPhone }}</span>
            </div>
            <div class="summary-row summary-row--notes">
              <span>{{ tr("b.fnotes") }}</span
              ><span>{{ reviewNotes }}</span>
            </div>
            <div class="summary-total">
              <span
                >{{ tr("b.total")
                }}<template v-if="pricingVerified">
                  · {{ pricingBasisLabel }}</template
                ></span
              ><span class="amt"
                >Rp {{ idrFormatter.format(total.price) }}</span
              >
            </div>
            <p class="estimate-scope">{{ scopeCopy }}</p>
          </div>
          <p
            v-if="fieldError('submission_key')"
            id="booking-submit-error"
            class="err"
            role="alert"
            aria-live="assertive"
          >
            {{ fieldError("submission_key") }}
          </p>
          <div class="bk-review__actions">
            <button
              type="button"
              class="btn btn--ghost"
              data-booking-edit
              :disabled="bookingForm.processing"
              @click="edit"
            >
              {{ labels.edit }}
            </button>
            <button
              type="button"
              class="btn btn--primary"
              data-booking-confirm
              :disabled="bookingForm.processing || !availabilityAllowsTime"
              @click="confirm"
            >
              {{ bookingForm.processing ? labels.pending : labels.confirm }}
              <ArrowRight
                v-if="!bookingForm.processing"
                class="bk-submit__icon"
                aria-hidden="true"
              />
            </button>
          </div>
          <RoomAvailability
            v-if="availabilityEnabled"
            :language="language"
            :status="availabilityStatus"
            :slots="roomSlots"
            :selected-time="bookingForm.time"
            :generated-at="availabilityGeneratedAt"
            reviewing
            @refresh="refreshAvailability"
          />
        </section>
        <div v-else class="booking-layout">
          <form novalidate class="bk-form" @submit.prevent="submit">
            <div
              v-if="recoveryRequired"
              ref="recoveryRegion"
              class="bk-recovery"
              data-booking-recovery
              role="group"
              aria-labelledby="booking-submit-error"
              tabindex="-1"
            >
              <p
                id="booking-submit-error"
                class="err"
                role="alert"
                aria-live="assertive"
              >
                {{ labels.retry }} {{ fieldError("submission_key") }}
                {{ fieldError("expected_total_price_idr") }}
              </p>
              <div class="bk-review__actions">
                <Link
                  v-if="bookingForm.errors.submission_key"
                  data-booking-existing
                  class="btn btn--primary"
                  href="/bookings"
                  >{{ labels.existing }}</Link
                >
                <Link
                  data-booking-restart
                  class="btn btn--primary"
                  :href="restartHref"
                >
                  {{
                    bookingForm.errors.submission_key
                      ? labels.restart
                      : labels.refreshPrice
                  }}
                </Link>
              </div>
            </div>
            <p
              v-else-if="hasServerErrors"
              ref="serverErrorSummary"
              id="booking-submit-error"
              class="err"
              role="alert"
              aria-live="assertive"
              tabindex="-1"
            >
              {{ labels.retry }}
              <template v-if="fieldError('payment_preference')">
                {{ fieldError("payment_preference") }}
              </template>
            </p>

            <section class="bk-step">
              <header class="bk-step__head">
                <h2>1. {{ labels.s1 }}</h2>
                <p>{{ labels.s1sub }}</p>
              </header>
              <div
                class="field bk-step__block"
                data-booking-service-group
                tabindex="-1"
                :aria-invalid="fieldError('service') ? 'true' : undefined"
                :aria-describedby="describedBy('service')"
              >
                <span id="booking-service-error" class="err">{{
                  fieldError("service")
                }}</span>
                <fieldset
                  v-if="props.packages.length"
                  class="bk-packages"
                  data-booking-package-choice
                >
                  <legend>{{ labels.packageChoice }}</legend>
                  <label
                    v-for="item in props.packages"
                    :key="item.slug"
                    class="bk-package"
                    :class="{
                      'bk-package--chosen': item.slug === selected.service,
                    }"
                  >
                    <input
                      type="radio"
                      name="booking-package"
                      :value="item.slug"
                      :checked="item.slug === selected.service"
                      @change="choosePackage(item.slug)"
                    />
                    <span class="bk-package__name">{{ choiceName(item) }}</span>
                    <span class="bk-package__price">{{
                      startingPrice(item)
                    }}</span>
                  </label>
                </fieldset>
                <div
                  v-if="servicePackage"
                  role="group"
                  data-booking-selection-group
                  tabindex="-1"
                  :aria-invalid="selectionErrors.length ? 'true' : undefined"
                  :aria-describedby="
                    selectionErrors.length
                      ? 'booking-selection-error'
                      : undefined
                  "
                >
                  <PackageConfigurator
                    v-model="selected"
                    :service-package="servicePackage"
                    :guests="bookingForm.guests"
                    :show-booking-link="false"
                  />
                  <ul
                    v-if="selectionErrors.length"
                    id="booking-selection-error"
                    class="err"
                    role="list"
                  >
                    <li v-for="message in selectionErrors" :key="message">
                      {{ message }}
                    </li>
                  </ul>
                </div>
                <p v-else-if="!props.packages.length" class="bk-step__empty">
                  {{ labels.pickPrompt }}
                  <Link class="ulink" href="/services">{{
                    labels.pickLink
                  }}</Link>
                </p>
              </div>
            </section>

            <section class="bk-step">
              <header class="bk-step__head">
                <h2>2. {{ labels.s2 }}</h2>
                <p>{{ labels.s2sub }}</p>
              </header>
              <div class="bk-fields">
                <div class="bk-fields__wide">
                  <DateTimePicker
                    v-model:date="bookingForm.date"
                    v-model:time="bookingForm.time"
                    :times="availableTimeSlots"
                    :time-states="slotStates?.states ?? {}"
                    :full-dates="monthFullDates"
                    date-id="f-date"
                    time-id="f-time"
                    :date-label="tr('b.fdate')"
                    :time-label="tr('b.ftime')"
                    :date-invalid="Boolean(fieldError('date'))"
                    :time-invalid="Boolean(fieldError('time'))"
                    :date-described-by="describedBy('date')"
                    :time-described-by="
                      describedBy(
                        'time',
                        availabilityEnabled
                          ? [
                              'room-availability-status',
                              'room-availability-caveat',
                            ]
                          : [],
                      )
                    "
                    :empty-text="timesEmptyText"
                    :max-advance-days="props.bookingHorizonDays ?? undefined"
                    @update:month="visibleMonth = $event"
                  />
                  <div class="field">
                    <span id="f-date-error" class="err">{{
                      fieldError("date")
                    }}</span>
                    <span id="f-time-error" class="err">{{
                      fieldError("time")
                    }}</span>
                  </div>
                </div>
                <div class="field bk-fields__wide">
                  <label for="f-guests">{{ tr("b.fguests") }}</label
                  ><select
                    id="f-guests"
                    v-model.number="bookingForm.guests"
                    :aria-invalid="fieldError('guests') ? 'true' : undefined"
                    :aria-describedby="describedBy('guests')"
                  >
                    <option
                      v-for="guest in guestOptions"
                      :key="guest"
                      :value="guest"
                    >
                      {{ tr(`b.guest${guest}`) }}
                    </option>
                  </select>
                  <span id="f-guests-error" class="err">{{
                    fieldError("guests")
                  }}</span>
                </div>
                <fieldset
                  v-if="onlinePaymentsEnabled"
                  class="bk-payment bk-fields__wide"
                  data-booking-payment-group
                  tabindex="-1"
                  :aria-invalid="
                    fieldError('payment_preference') ? 'true' : undefined
                  "
                  :aria-describedby="describedBy('payment_preference')"
                >
                  <legend>{{ labels.paymentMethod }}</legend>
                  <div class="bk-payment__options">
                    <label
                      class="bk-payment__option"
                      :class="{
                        'bk-payment__option--chosen':
                          bookingForm.payment_preference === 'online',
                      }"
                    >
                      <input
                        v-model="bookingForm.payment_preference"
                        type="radio"
                        name="payment_preference"
                        value="online"
                      />
                      <span class="bk-payment__name">{{
                        labels.payOnline
                      }}</span>
                      <span class="bk-payment__hint">{{
                        labels.payOnlineHint
                      }}</span>
                    </label>
                    <label
                      class="bk-payment__option"
                      :class="{
                        'bk-payment__option--chosen':
                          bookingForm.payment_preference === 'at_spa',
                      }"
                    >
                      <input
                        v-model="bookingForm.payment_preference"
                        type="radio"
                        name="payment_preference"
                        value="at_spa"
                      />
                      <span class="bk-payment__name">{{
                        labels.payAtSpa
                      }}</span>
                      <span class="bk-payment__hint">{{
                        labels.payAtSpaHint
                      }}</span>
                    </label>
                  </div>
                  <span id="f-payment-error" class="err">{{
                    fieldError("payment_preference")
                  }}</span>
                </fieldset>
              </div>
              <RoomAvailability
                v-if="availabilityEnabled"
                :language="language"
                :status="availabilityStatus"
                :slots="roomSlots"
                :selected-time="bookingForm.time"
                :generated-at="availabilityGeneratedAt"
                :needs="availabilityQuery ? 'date' : 'treatment'"
                @refresh="refreshAvailability"
              />
            </section>

            <section class="bk-step">
              <header class="bk-step__head">
                <h2>3. {{ labels.s3 }}</h2>
                <p data-booking-contact-note>{{ labels.s3sub }}</p>
              </header>
              <div class="bk-fields">
                <div class="field">
                  <label for="f-name">{{ tr("b.fname") }}</label
                  ><input
                    id="f-name"
                    ref="nameInput"
                    v-model="bookingForm.name"
                    type="text"
                    maxlength="120"
                    autocomplete="name"
                    :aria-invalid="fieldError('name') ? 'true' : undefined"
                    :aria-describedby="describedBy('name')"
                  /><span id="f-name-error" class="err">{{
                    fieldError("name")
                  }}</span>
                </div>
                <div class="field">
                  <label for="f-phone">{{ tr("b.fphone") }}</label
                  ><input
                    id="f-phone"
                    v-model="bookingForm.phone"
                    type="tel"
                    maxlength="32"
                    autocomplete="tel"
                    :aria-invalid="fieldError('phone') ? 'true' : undefined"
                    :aria-describedby="describedBy('phone')"
                  /><span id="f-phone-error" class="err">{{
                    fieldError("phone")
                  }}</span>
                </div>
                <div class="field bk-fields__wide">
                  <label for="f-notes">{{ tr("b.fnotes") }}</label
                  ><textarea
                    id="f-notes"
                    v-model="bookingForm.notes"
                    maxlength="1000"
                    :placeholder="tr('b.fnotesph')"
                    :aria-invalid="fieldError('notes') ? 'true' : undefined"
                    :aria-describedby="describedBy('notes')"
                  ></textarea>
                  <span id="f-notes-error" class="err">{{
                    fieldError("notes")
                  }}</span>
                </div>
              </div>
              <p class="bk-guarantee">
                <ShieldCheck class="bk-guarantee__icon" aria-hidden="true" />
                <span>{{ tr("menu.hotWaterPolicy") }}</span>
              </p>
            </section>

            <p
              v-if="total.duration"
              class="bk-phone-total"
              data-booking-phone-total
            >
              <span
                >{{ packageName }} · {{ total.duration }}
                {{ tr("d.min") }}</span
              >
              <strong
                >{{ tr("b.total") }}: Rp
                {{ idrFormatter.format(total.price) }}</strong
              >
            </p>

            <button
              type="submit"
              class="btn btn--primary btn--lg btn--block bk-submit"
              :disabled="bookingForm.processing || recoveryRequired"
            >
              {{ bookingForm.processing ? labels.pending : labels.action }}
              <ArrowRight class="bk-submit__icon" aria-hidden="true" />
            </button>
          </form>
          <aside class="summary-card" :aria-label="tr('b.summary')">
            <div class="summary-card__head">
              <span class="summary-card__eyebrow">{{ tr("b.summary") }}</span>
              <h3>{{ packageName }}</h3>
              <p v-if="servicePackage">{{ modeLabel }}</p>
            </div>
            <div class="summary-row">
              <span>{{ labels.base }}</span
              ><span>{{
                selected.duration ? `${selected.duration} ${tr("d.min")}` : "—"
              }}</span>
            </div>
            <div class="summary-row">
              <span>{{ labels.extension }}</span
              ><span>{{ extensionLabel }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.sumduration") }}</span
              ><span>{{
                total.duration ? `${total.duration} ${tr("d.min")}` : "—"
              }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.sumdate") }}</span
              ><span>{{ displayDate || tr("b.sumempty") }}</span>
            </div>
            <div class="summary-row">
              <span>{{ tr("b.sumtime") }}</span
              ><span>{{ bookingForm.time || tr("b.sumempty") }}</span>
            </div>
            <div v-if="onlinePaymentsEnabled" class="summary-row">
              <span>{{ labels.paymentMethod }}</span
              ><span>{{ paymentPreferenceLabel }}</span>
            </div>
            <div class="summary-total">
              <span
                >{{ tr("b.total")
                }}<template v-if="pricingVerified">
                  · {{ pricingBasisLabel }}</template
                ></span
              ><span class="amt">{{
                total.duration ? `Rp ${idrFormatter.format(total.price)}` : "—"
              }}</span>
            </div>
            <p v-if="total.duration" class="estimate-scope">
              {{ scopeCopy }}
            </p>
            <div
              v-if="contactInformation.whatsappUrl"
              class="summary-card__help"
            >
              <span>{{ labels.help }}</span>
              <a
                :href="contactInformation.whatsappUrl"
                target="_blank"
                rel="noopener noreferrer"
              >
                {{ labels.concierge }}
                <ExternalLink aria-hidden="true" />
              </a>
            </div>
          </aside>
        </div>
      </div>
    </section>
  </MainLayout>
</template>

<style scoped>
.bk-head {
  padding-top: calc(78px + clamp(1.5rem, 4vw, 2.5rem));
}
.bk-head__back {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  min-height: 44px;
  color: var(--text-muted);
  font-size: 0.9rem;
  font-weight: 600;
}
.bk-head__back:hover {
  color: var(--rose-strong);
}
.bk-head__back svg {
  width: 1rem;
  height: 1rem;
}
.bk-head h1 {
  margin: 0.25rem 0 0;
  font-family: var(--font-display);
  font-weight: 400;
  font-size: clamp(1.9rem, 4vw, 2.6rem);
  line-height: 1.15;
  color: var(--ink);
}
.bk-head p {
  margin: 0.6rem 0 0;
  max-width: 60ch;
  color: var(--text-muted);
}
.bk-main {
  padding-top: clamp(1.75rem, 4vw, 2.75rem);
}
.bk-form {
  display: grid;
  gap: clamp(1.75rem, 4vw, 2.75rem);
  min-width: 0;
}
.bk-step {
  display: grid;
  gap: 1.1rem;
  min-width: 0;
}
.bk-step + .bk-step {
  padding-top: clamp(1.5rem, 3vw, 2rem);
  border-top: 1px solid rgba(140, 59, 67, 0.1);
}
.bk-step__head h2 {
  margin: 0;
  font-family: var(--font-display);
  font-weight: 400;
  font-size: clamp(1.25rem, 2.4vw, 1.5rem);
  letter-spacing: -0.01em;
  color: var(--ink);
}
.bk-step__head p {
  margin: 0.35rem 0 0;
  font-size: 0.8rem;
  color: var(--text-muted);
}
.bk-step__block {
  margin: 0;
  padding: 0;
  border: 0;
  min-width: 0;
}
.bk-step__empty {
  margin: 0;
  padding: 0.9rem 1rem;
  border: 1px dashed var(--line);
  border-radius: 0.75rem;
  background: var(--surface);
  color: var(--text-muted);
  font-size: 0.85rem;
  line-height: 1.7;
}
.bk-step__empty a {
  color: var(--rose-strong);
  font-weight: 600;
}
.bk-packages {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr));
  gap: 0.75rem;
  margin: 0 0 1rem;
  padding: 0;
  border: 0;
  min-width: 0;
}
.bk-packages legend {
  margin-bottom: 0.5rem;
  padding: 0;
  color: var(--ink);
  font-size: 0.9rem;
  font-weight: 600;
}
.bk-form .field .bk-package {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: 0.15rem 0.65rem;
  margin: 0;
  padding: 0.85rem 1rem;
  border: 1px solid var(--line);
  border-radius: 0.75rem;
  background: #fdfbf7;
  color: var(--ink);
  font-size: 1rem;
  font-weight: 600;
  cursor: pointer;
}
.bk-form .field .bk-package--chosen {
  border-color: var(--rose);
  background: var(--rose-soft);
}
.bk-form .field .bk-package input {
  grid-row: span 2;
  width: 1.1rem;
  height: 1.1rem;
  min-height: 0;
  margin: 0;
  padding: 0;
  accent-color: var(--rose);
}
.bk-form .field .bk-package:focus-within {
  outline: 2px solid var(--rose);
  outline-offset: 2px;
}
.bk-package__price {
  color: var(--text-muted);
  font-size: 0.85rem;
  font-weight: 500;
}
.bk-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 1.1rem;
}
.bk-fields__wide {
  grid-column: 1 / -1;
}
.bk-payment {
  margin: 0;
  padding: 0;
  border: 0;
  min-width: 0;
}
.bk-payment legend {
  margin-bottom: 0.5rem;
  padding: 0;
  color: var(--ink);
  font-size: 0.9rem;
  font-weight: 600;
}
.bk-payment__options {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr));
  gap: 0.75rem;
}
.bk-payment__option {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 0.1rem 0.65rem;
  margin: 0;
  padding: 0.85rem 1rem;
  border: 1px solid var(--line);
  border-radius: 0.75rem;
  background: #fdfbf7;
  cursor: pointer;
}
.bk-payment__option--chosen {
  border-color: var(--rose);
  background: var(--rose-soft);
}
.bk-payment__option input {
  grid-row: span 2;
  width: 1.1rem;
  height: 1.1rem;
  min-height: 0;
  margin: 0;
  padding: 0;
  accent-color: var(--rose);
}
.bk-payment__option:focus-within {
  outline: 2px solid var(--rose);
  outline-offset: 2px;
}
.bk-payment__name {
  color: var(--ink);
  font-size: 0.95rem;
  font-weight: 600;
}
.bk-payment__hint {
  color: var(--text-muted);
  font-size: 0.78rem;
  line-height: 1.5;
}
.bk-form .field label {
  display: block;
  margin-bottom: 0.4rem;
  font-size: 0.9rem;
  font-weight: 600;
  color: var(--ink);
}
.bk-form .field input,
.bk-form .field select,
.bk-form .field textarea {
  width: 100%;
  min-height: 44px;
  padding: 0.7rem 0.9rem;
  border: 1px solid #e4dcd3;
  border-radius: 0.75rem;
  background: #fdfbf7;
  color: var(--ink);
  /* 16px: iOS Safari zooms into a smaller field on focus. */
  font-size: 1rem;
}
.bk-form .field textarea {
  min-height: 7rem;
  resize: vertical;
}
.bk-form .field input:focus,
.bk-form .field select:focus,
.bk-form .field textarea:focus {
  outline: none;
  border-color: rgba(140, 59, 67, 0.45);
  box-shadow: 0 0 0 3px rgba(140, 59, 67, 0.12);
}
.bk-form .field input[aria-invalid="true"],
.bk-form .field select[aria-invalid="true"],
.bk-form .field textarea[aria-invalid="true"] {
  border-color: var(--rose-strong);
}
.bk-guarantee {
  display: flex;
  align-items: flex-start;
  gap: 0.6rem;
  margin: 0;
  padding: 0.85rem 0.95rem;
  border: 1px solid var(--line);
  border-radius: 0.75rem;
  background: var(--surface);
  color: var(--text-muted);
  font-size: 0.78rem;
  line-height: 1.6;
}
.bk-guarantee__icon {
  flex: none;
  width: 1rem;
  height: 1rem;
  margin-top: 0.15rem;
  color: var(--rose);
}
.bk-submit {
  gap: 0.55em;
}
.bk-submit__icon {
  width: 1rem;
  height: 1rem;
}
.bk-phone-total {
  display: none;
}
/* The summary drops below the form here, so the total stays in view instead. */
@media (max-width: 900px) {
  /* A sticky grid item could not leave its own row. */
  .bk-form {
    display: flex;
    flex-direction: column;
  }
  .bk-phone-total {
    position: sticky;
    bottom: 0;
    z-index: 10;
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.1rem 1rem;
    margin: 0 calc(var(--gutter) * -1);
    padding: 0.7rem var(--gutter) calc(0.7rem + env(safe-area-inset-bottom));
    border-top: 1px solid var(--line);
    background: var(--bg);
    color: var(--text-muted);
    font-size: 0.85rem;
    /* Back a moment after focus leaves a field, so the press that moved focus
       still lands on the control under the bar instead of on the bar. */
    transition: visibility 0s linear 0.4s;
  }
  .bk-phone-total strong {
    color: var(--ink);
    font-size: 1rem;
    font-variant-numeric: tabular-nums;
  }
  /* Keyboard focus must not land behind the bar, and typing needs the room. */
  .bk-form:has(:focus-visible, select:focus) .bk-phone-total {
    visibility: hidden;
    transition: none;
  }
}
.bk-review__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 0.8rem;
  margin-top: 1.5rem;
}
.bk-recovery {
  scroll-margin-top: 96px;
}
.bk-form [tabindex="-1"] {
  scroll-margin-top: 96px;
}
.bk-recovery > .err {
  margin: 0;
}
.bk-recovery .bk-review__actions {
  margin-top: 1rem;
}
.form-success {
  text-align: left;
  padding: clamp(1.5rem, 4vw, 2.25rem);
  border-radius: 1.25rem;
}
.form-success .h3,
.form-success h2 {
  margin-top: 0;
}
.form-success h2 {
  scroll-margin-top: 96px;
}
.booking-recap .summary-row {
  display: grid;
  grid-template-columns: minmax(0, 0.8fr) minmax(0, 1.2fr);
  align-items: start;
}
.booking-recap .summary-row span {
  min-width: 0;
}
.booking-recap .summary-row span:last-child {
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}
.booking-recap .summary-row--notes {
  grid-template-columns: minmax(0, 1fr);
  gap: 0.35rem;
}
.booking-recap .summary-row--notes span:last-child {
  text-align: left;
}
.booking-recap .summary-total {
  gap: 0.75rem;
}
.booking-recap .summary-total .amt {
  flex: 0 0 auto;
  white-space: nowrap;
  text-align: right;
}
.estimate-scope {
  margin: 0.65rem 0 0;
  color: var(--text-muted);
  font-size: 0.78rem;
  line-height: 1.5;
}
#f-name {
  scroll-margin-top: 96px;
}
.summary-card {
  padding: 1.5rem;
  border-radius: 1.25rem;
  top: 96px;
}
.summary-card__head {
  display: grid;
  gap: 0.15rem;
  padding-bottom: 1rem;
  margin-bottom: 0.35rem;
  border-bottom: 1px solid var(--line);
}
.summary-card__eyebrow {
  font-size: 0.8rem;
  font-weight: 600;
  color: var(--text-muted);
}
.summary-card__head h3 {
  margin: 0;
  font-family: var(--font-display);
  font-weight: 400;
  font-size: 1.25rem;
  color: var(--ink);
}
.summary-card__head p {
  margin: 0.1rem 0 0;
  font-size: 0.8rem;
  color: var(--text-muted);
}
.summary-card .summary-row {
  font-size: 0.82rem;
  padding: 0.6rem 0;
  border-bottom: none;
}
.summary-card .summary-row + .summary-row {
  border-top: 1px dashed var(--line);
}
.summary-card .summary-row span:last-child {
  font-weight: 600;
}
.summary-card .summary-total {
  margin-top: 0.9rem;
  padding-top: 0.9rem;
  border-top: 1px solid var(--line);
}
.summary-card .summary-total span:first-child {
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--text-muted);
}
.summary-card .summary-total .amt {
  font-size: 1.7rem;
}
.summary-card__help {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem 0.75rem;
  margin-top: 1rem;
  padding-top: 1rem;
  border-top: 1px solid var(--line);
  font-size: 0.78rem;
  color: var(--text-muted);
}
.summary-card__help a {
  display: inline-flex;
  align-items: center;
  gap: 0.3rem;
  color: var(--ink);
  font-weight: 600;
}
.summary-card__help a:hover {
  color: var(--rose-strong);
}
.summary-card__help svg {
  width: 0.85rem;
  height: 0.85rem;
}
@media (max-width: 620px) {
  .bk-fields {
    grid-template-columns: 1fr;
  }
  .bk-fields__wide {
    grid-column: auto;
  }
  .bk-review__actions {
    flex-direction: column;
  }
  .bk-review__actions .btn {
    width: 100%;
  }
}
@media (max-width: 360px) {
  .booking-recap .summary-total {
    flex-direction: column;
    align-items: flex-start;
  }
  .booking-recap .summary-total .amt {
    align-self: flex-end;
  }
}
@media (max-width: 390px) {
  .booking-recap .summary-row--name,
  .booking-recap .summary-row--phone {
    grid-template-columns: minmax(0, 1fr);
    gap: 0.15rem;
  }
  .booking-recap .summary-row--name span:last-child,
  .booking-recap .summary-row--phone span:last-child {
    text-align: left;
  }
}
</style>
