<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import {
  ArrowDown,
  ArrowLeft,
  ArrowRight,
  ExternalLink,
} from "lucide-vue-next";
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from "vue";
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
  slotFreeRooms,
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
  onUnexpectedVisitFailure,
  type MutationFailureKind,
} from "@/lib/inertiaMutationError";
import { registerPopstateInterceptor } from "@/lib/popstateGuard";
import {
  guestCoverage,
  selectionTotal,
  type ServiceSelection,
} from "@/lib/serviceSelection";
import MainLayout from "@/layouts/MainLayout.vue";
import type {
  AppPageProps,
  BookingAccountState,
  BookingServiceStatusData,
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
  customerEmailsEnabled?: boolean;
  accountState?: BookingAccountState;
  bookingService?: BookingServiceStatusData;
  // Saved from an expired session or restored after sign-in/email verification.
  draft?: {
    date: string | null;
    time: string | null;
    guests: number | null;
    notes: string | null;
    payment_preference?: PaymentPreference | null;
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
const user = computed(() => page.props.auth?.user ?? null);
const resolvedAccountState = computed<BookingAccountState>(() => {
  if (props.accountState) return props.accountState;
  if (!user.value) return "guest";
  return user.value.email_verified_at === null ? "unverified" : "verified";
});
const isGuest = computed(() => resolvedAccountState.value === "guest");
const isUnverified = computed(
  () => resolvedAccountState.value === "unverified",
);
const isVerified = computed(() => resolvedAccountState.value === "verified");
const customerEmailsEnabled = computed(
  () => props.customerEmailsEnabled === true,
);
type HandoffIntent = "register" | "login" | "change-email";
const handoffIntent = ref<HandoffIntent | null>(null);
const handoffBusy = computed(() => handoffIntent.value !== null);
const initialDraftTime = props.draft?.time ?? "";
const restoredTimeLost = ref("");
let checkedRestoredTime = initialDraftTime === "";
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
  name: user.value?.name ?? "",
  phone: user.value?.phone ?? "",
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
  payment_preference:
    props.onlinePaymentsEnabled && props.draft?.payment_preference === "online"
      ? "online"
      : "at_spa",
  submission_key: props.submissionKey,
  expected_total_price_idr: 0,
});
// Keep non-PII selections in the URL query so reloads or mobile tab refreshes
// restore treatment and schedule through BookingController without browser storage.
function syncSelectionToUrl(): void {
  if (
    typeof window === "undefined" ||
    window.location.pathname !== "/booking" ||
    reviewing.value ||
    typeof window.history?.replaceState !== "function"
  ) {
    return;
  }
  const params = new URLSearchParams();
  if (bookingForm.service) params.set("service", bookingForm.service);
  if (bookingForm.mode) params.set("mode", bookingForm.mode);
  if (bookingForm.duration !== null) {
    params.set("duration", String(bookingForm.duration));
  }
  if (bookingForm.extension) params.set("extension", bookingForm.extension);
  if (bookingForm.date) params.set("date", bookingForm.date);
  if (bookingForm.time) params.set("time", bookingForm.time);
  if (bookingForm.guests > 1) params.set("guests", String(bookingForm.guests));
  if (
    props.onlinePaymentsEnabled &&
    bookingForm.payment_preference === "online"
  ) {
    params.set("payment_preference", "online");
  }
  const query = params.toString();
  const nextUrl = query ? `/booking?${query}` : "/booking";
  if (`${window.location.pathname}${window.location.search}` !== nextUrl) {
    window.history.replaceState(window.history.state, "", nextUrl);
  }
}
watch(
  () => [
    bookingForm.service,
    bookingForm.mode,
    bookingForm.duration,
    bookingForm.extension,
    bookingForm.date,
    bookingForm.time,
    bookingForm.guests,
    bookingForm.payment_preference,
  ],
  () => {
    syncSelectionToUrl();
  },
);
const localErrors = ref<BookingErrors>({});
const reviewing = ref(false);
const reviewHeading = ref<HTMLHeadingElement | null>(null);
const scheduleSection = ref<HTMLElement | null>(null);
const detailsSection = ref<HTMLElement | null>(null);
const gateSection = ref<HTMLElement | null>(null);
const submitButton = ref<HTMLButtonElement | null>(null);
const gateVisible = ref(false);
const submitVisible = ref(false);
const typingInForm = ref(false);
const step3Focused = ref(false);
let gateObserver: IntersectionObserver | null = null;
function isTextEntryTarget(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) return false;
  if (
    target instanceof HTMLTextAreaElement ||
    target instanceof HTMLSelectElement
  ) {
    return true;
  }
  return (
    target instanceof HTMLInputElement &&
    target.type !== "radio" &&
    target.type !== "checkbox"
  );
}
function isInStep3(target: EventTarget | null): boolean {
  if (!(target instanceof Node)) return false;
  return Boolean(
    detailsSection.value?.contains(target) ||
    submitButton.value?.contains(target) ||
    gateSection.value?.contains(target),
  );
}
function onFormFocusIn(event: FocusEvent): void {
  if (isTextEntryTarget(event.target)) {
    typingInForm.value = true;
  }
  if (isInStep3(event.target)) {
    step3Focused.value = true;
  }
}
function onFormFocusOut(event: FocusEvent): void {
  if (!isTextEntryTarget(event.relatedTarget)) {
    typingInForm.value = false;
  }
  if (!isInStep3(event.relatedTarget)) {
    step3Focused.value = false;
  }
}
const dockAvailabilityInline = ref(false);
let compactStackMedia: MediaQueryList | null = null;
function syncCompactStack(event?: MediaQueryListEvent): void {
  dockAvailabilityInline.value = event
    ? event.matches
    : Boolean(compactStackMedia?.matches);
}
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

function scrollAndFocus(
  el: HTMLElement | null,
  block: ScrollLogicalPosition = "center",
): void {
  if (!el) return;
  const reduced =
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  el.scrollIntoView?.({
    behavior: reduced ? "auto" : "smooth",
    block,
  });
  el.focus();
}

async function focusAfterRender(
  target: () => HTMLElement | null,
  block: ScrollLogicalPosition = "center",
): Promise<void> {
  await nextTick();
  scrollAndFocus(target(), block);
}

async function focusSubmissionError(
  errors: Record<string, string>,
): Promise<void> {
  await nextTick();
  if (errors.submission_key || errors.expected_total_price_idr) {
    scrollAndFocus(recoveryRegion.value, "center");
    return;
  }

  const invalidField = Object.keys(errors).find(
    (field): field is SubmittedField => field in serverErrorTargets,
  );
  const selector = invalidField ? serverErrorTargets[invalidField] : undefined;
  const target = selector
    ? document.querySelector<HTMLElement>(selector)
    : serverErrorSummary.value;
  scrollAndFocus(target ?? serverErrorSummary.value, "center");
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
    const pkg = props.packages.find((item) => item.slug === value.service);
    let nextDuration = value.duration;
    let nextExtension = value.extension;

    if (pkg && value.service === bookingForm.service) {
      const modeSwitched =
        Boolean(value.mode) &&
        value.mode !== bookingForm.mode &&
        value.duration === null;
      if (modeSwitched) {
        const modeVariants = pkg.variants.filter(
          (variant) => variant.mode === value.mode,
        );
        nextDuration =
          bookingForm.duration !== null &&
          modeVariants.some(
            (variant) => variant.duration === bookingForm.duration,
          )
            ? bookingForm.duration
            : (modeVariants[0]?.duration ?? null);
      }
      const durationSwitched =
        value.mode === bookingForm.mode &&
        value.duration !== null &&
        value.duration !== bookingForm.duration &&
        value.extension === "" &&
        Boolean(bookingForm.extension);
      if (
        durationSwitched &&
        pkg.extensions.some(
          (ext) =>
            ext.mode === value.mode && ext.code === bookingForm.extension,
        )
      ) {
        nextExtension = bookingForm.extension;
      }
    }

    bookingForm.service = value.service;
    bookingForm.mode = value.mode;
    bookingForm.duration = nextDuration;
    bookingForm.extension = nextExtension;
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
  const keepMode =
    selected.value.mode &&
    item.variants.some((variant) => variant.mode === selected.value.mode)
      ? selected.value.mode
      : firstMode(item);
  const modeVariants = item.variants.filter(
    (variant) => variant.mode === keepMode,
  );
  const keepDuration =
    selected.value.duration !== null &&
    modeVariants.some((variant) => variant.duration === selected.value.duration)
      ? selected.value.duration
      : (modeVariants[0]?.duration ?? null);
  selected.value = {
    service: item.slug,
    mode: keepMode,
    duration: keepDuration,
    extension: "",
  };
}
function choiceName(item: PackageData): string {
  return language.value === "id" ? item.nameId : item.nameEn;
}
function packageDescription(item: PackageData): string {
  return `${choiceName(item)} ${tr(
    item.isVip ? "menu.comparison.vip" : "menu.comparison.standard",
  )}`;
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
const bookingPaused = computed(() => props.bookingService?.isPaused === true);
const bookingPausedReason = computed(
  () => props.bookingService?.reason?.trim() || null,
);
const availabilityEnabled = computed(
  () => !bookingPaused.value && props.availabilityEnabled === true,
);
const onlinePaymentsEnabled = computed(
  () => props.onlinePaymentsEnabled === true,
);
const paymentPreferenceLabel = computed(() =>
  bookingForm.payment_preference === "online"
    ? tr("bookings.payment.onlineShort")
    : tr("bookings.payment.atSpaShort"),
);
const reviewPaymentLabel = computed(() =>
  onlinePaymentsEnabled.value
    ? paymentPreferenceLabel.value
    : labels.value.payAtSpaReview,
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
const selectionTimeCleared = ref("");
const lastQueryDate = ref(bookingForm.date);
// Compare the query by value: re-sent props after a server error or locale switch
// rebuild the query object without changing the selection, and must not wipe the time.
watch(
  [() => availabilityQueryKey(availabilityQuery.value), availabilityEnabled],
  () => {
    restoredTimeLost.value = "";
    selectionTimeCleared.value = "";
    checkedRestoredTime = true;
    const dateChanged = bookingForm.date !== lastQueryDate.value;
    lastQueryDate.value = bookingForm.date;
    if (availabilityEnabled.value && dateChanged) {
      bookingForm.time = "";
    }
  },
  { flush: "sync" },
);
watch(
  () => bookingForm.time,
  (time) => {
    if (time) {
      restoredTimeLost.value = "";
      selectionTimeCleared.value = "";
    }
  },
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
          slotFreeRooms(slot) > 0,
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
    ) {
      if (!checkedRestoredTime && bookingForm.time === initialDraftTime) {
        restoredTimeLost.value = initialDraftTime;
      } else {
        selectionTimeCleared.value = bookingForm.time;
      }
      bookingForm.time = "";
    }
    if (!availabilityEnabled.value || status === "success") {
      checkedRestoredTime = true;
    }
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
    ? tr("bookings.treatmentMode.regular")
    : selected.value.mode === "double_therapist"
      ? tr("bookings.treatmentMode.double_therapist")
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
        backToForm: "Kembali ke formulir",
        confirm: "Kirim permintaan reservasi",
        pending: "Mengirim permintaan",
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
        reviewIntro:
          "Periksa kembali detail di bawah sebelum mengirim permintaan ke staf.",
        back: "Menu perawatan",
        s1: "Paket dan perawatan",
        s1sub: "Pilih paket, jenis perawatan, durasi, dan tambahan bila perlu.",
        packageChoice: "Paket",
        s2: "Jadwal kunjungan",
        s2sub:
          guestOptions.value.length === 1
            ? "Pilih hari dan waktu mulai kunjungan."
            : "Pilih hari, waktu mulai, dan jumlah tamu.",
        s3: "Data tamu dan catatan",
        s3sub:
          "Staf dapat menggunakan nomor ini untuk menghubungi Anda tentang reservasi.",
        help: "Perlu bantuan reservasi?",
        concierge: "Chat di WhatsApp",
        paymentMethod: "Pembayaran",
        payOnline: "Bayar online (QRIS via Midtrans)",
        payOnlineHint:
          "Kamar ditahan 15 menit dan reservasi langsung dikonfirmasi begitu pembayaran QRIS diterima.",
        payAtSpa: "Bayar di spa",
        payAtSpaReview: "Bayar di spa · tanpa biaya sekarang",
        payAtSpaHint:
          "Bayar saat berkunjung, setelah staf mengonfirmasi ketersediaan terapis.",
        singleGuestPrefix: "Untuk rombongan lebih dari 1 tamu, ",
        singleGuestLink: "hubungi kami",
        chooseSchedule: "Pilih jadwal",
        schedulePending: "Jadwal belum dipilih",
        guestStepTitle: "Masuk atau buat akun untuk mengirim reservasi",
        guestStepSub:
          "Pilihan perawatan dan jadwal Anda di atas akan tetap tersimpan. Email terverifikasi diperlukan agar reservasi dapat dikirim.",
        guestRegister: "Buat akun & lanjutkan",
        guestLogin: "Sudah punya akun? Masuk",
        guestStickyAction: "Lanjutkan",
        unverifiedStepTitle: "Verifikasi email untuk mengirim reservasi",
        unverifiedStepSub:
          "Buka tautan verifikasi yang kami kirim ke email akun Anda. Jadwal pilihan Anda tetap tersimpan.",
        unverifiedStickyAction: "Verifikasi email",
        redirecting: "Melanjutkan...",
      }
    : {
        pickPrompt: "Choose a package from the treatment menu first.",
        pickLink: "Choose a package",
        review: "Review your booking",
        action: "Review booking",
        noReservation: "No reservation has been submitted yet",
        edit: "Edit details",
        backToForm: "Back to form",
        confirm: "Send booking request",
        pending: "Sending booking request",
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
        reviewIntro:
          "Check your details below before sending your request to staff.",
        back: "Treatment menu",
        s1: "Package and treatment",
        s1sub:
          "Choose the package, treatment type, duration and any extension.",
        packageChoice: "Package",
        s2: "Visit schedule",
        s2sub:
          guestOptions.value.length === 1
            ? "Choose the day and start time."
            : "Choose the day, start time and number of guests.",
        s3: "Your details and notes",
        s3sub: "Staff may use this number to contact you about your booking.",
        help: "Need booking help?",
        concierge: "Chat on WhatsApp",
        paymentMethod: "Payment",
        payOnline: "Pay online (QRIS via Midtrans)",
        payOnlineHint:
          "The room is held for 15 minutes and the booking is confirmed as soon as the QRIS payment arrives.",
        payAtSpa: "Pay at the spa",
        payAtSpaReview: "Pay at the spa · no charge now",
        payAtSpaHint: "Pay when you visit, after staff confirm the therapist.",
        singleGuestPrefix: "For groups of more than 1 guest, please ",
        singleGuestLink: "contact us",
        chooseSchedule: "Choose time",
        schedulePending: "No time selected yet",
        guestStepTitle: "Sign in or create an account to send your request",
        guestStepSub:
          "Your chosen treatment and time stay saved. A verified email address is required before sending a request.",
        guestRegister: "Create account & continue",
        guestLogin: "Already have an account? Log in",
        guestStickyAction: "Continue",
        unverifiedStepTitle: "Verify your email to send your booking",
        unverifiedStepSub:
          "Open the verification link sent to your account email. Your chosen time stays saved.",
        unverifiedStickyAction: "Verify email",
        redirecting: "Continuing...",
      },
);
const scopeCopy = computed(() => {
  if (!pricingVerified.value) return labels.value.estimateScope;
  if (
    servicePackage.value?.pricingBasis === "per_person" &&
    guestOptions.value.length === 1
  ) {
    return tr("b.scopeSingleGuest");
  }
  return tr(
    servicePackage.value?.pricingBasis === "per_person"
      ? "b.scopePerPerson"
      : "b.scopePerBooking",
  );
});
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
const showPhoneEmptyWarning = computed(
  () => !customerEmailsEnabled.value && bookingForm.phone.trim() === "",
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
const hasExtension = computed(() => Boolean(selected.value.extension));
const needsSchedule = computed(() => !bookingForm.date || !bookingForm.time);
const stickyScrolls = computed(
  () => needsSchedule.value || isGuest.value || isUnverified.value,
);
const hideStickyBar = computed(() =>
  isVerified.value
    ? submitVisible.value || typingInForm.value || step3Focused.value
    : gateVisible.value || typingInForm.value || step3Focused.value,
);
const availabilityPlacement = computed<
  "none" | "in-group" | "before-times" | "below"
>(() => {
  if (!availabilityEnabled.value) return "none";
  if (
    dockAvailabilityInline.value &&
    Boolean(bookingForm.time) &&
    availableTimeSlots.value.includes(bookingForm.time)
  ) {
    return "in-group";
  }
  if (dockAvailabilityInline.value && Boolean(restoredTimeLost.value)) {
    return "before-times";
  }
  return "below";
});
const selectedHasSlotNotice = computed(() => {
  if (
    !availabilityEnabled.value ||
    availabilityStatus.value !== "success" ||
    !bookingForm.time
  ) {
    return false;
  }
  const match = roomSlots.value.find(
    (slot) => jakartaAppointment(slot.start_at).time === bookingForm.time,
  );
  if (!match) return false;
  const free = slotFreeRooms(match);
  return free > 0 && (free === 1 || match.has_waiting_requests === true);
});
const stickyActionLabel = computed(() => {
  if (bookingForm.processing) return labels.value.pending;
  if (handoffBusy.value) return labels.value.redirecting;
  if (needsSchedule.value) return labels.value.chooseSchedule;
  if (isGuest.value) return labels.value.guestStickyAction;
  if (isUnverified.value) return labels.value.unverifiedStickyAction;
  return labels.value.action;
});
function setupGateObserver(): void {
  gateObserver?.disconnect();
  gateObserver = null;
  if (reviewing.value) {
    gateVisible.value = false;
    submitVisible.value = false;
    typingInForm.value = false;
    step3Focused.value = false;
    return;
  }
  const targets = isVerified.value
    ? [detailsSection.value, submitButton.value].filter(
        (el): el is HTMLElement => Boolean(el),
      )
    : gateSection.value
      ? [gateSection.value]
      : [];
  if (!targets.length || typeof IntersectionObserver === "undefined") {
    gateVisible.value = false;
    submitVisible.value = false;
    return;
  }
  const visibleTargets = new Set<Element>();
  gateObserver = new IntersectionObserver(
    (entries) => {
      let hasTarget = false;
      for (const entry of entries) {
        if (entry.target) {
          hasTarget = true;
          if (entry.isIntersecting) visibleTargets.add(entry.target);
          else visibleTargets.delete(entry.target);
        }
      }
      const visible = hasTarget
        ? visibleTargets.size > 0
        : entries.some((entry) => entry.isIntersecting);
      if (isVerified.value) {
        submitVisible.value = visible;
        gateVisible.value = false;
      } else {
        gateVisible.value = visible;
        submitVisible.value = false;
      }
    },
    { threshold: 0.15 },
  );
  for (const target of targets) {
    gateObserver.observe(target);
  }
}
let reviewHistoryPushed = false;
let pendingHistoryPops = 0;
let unregisterPopstate: (() => void) | null = null;

function pushReviewHistory(): void {
  if (
    typeof window === "undefined" ||
    reviewHistoryPushed ||
    pendingHistoryPops > 0 ||
    typeof window.history?.pushState !== "function"
  ) {
    return;
  }
  const base = `${window.location.pathname}${window.location.search}`;
  window.history.pushState({ bookingReview: true }, "", `${base}#review`);
  reviewHistoryPushed = true;
}

function popReviewHistory(): void {
  if (!reviewHistoryPushed) return;
  reviewHistoryPushed = false;
  if (
    typeof window !== "undefined" &&
    window.location.hash === "#review" &&
    typeof window.history?.back === "function"
  ) {
    pendingHistoryPops += 1;
    window.history.back();
  }
}

function returnToBookingForm(): void {
  const lostTime = availabilityEnabled.value && !availabilityAllowsTime.value;
  reviewing.value = false;
  void focusAfterRender(() =>
    lostTime ? document.querySelector<HTMLElement>("#f-time") : nameInput.value,
  );
}

function onReviewPopstate(event: PopStateEvent): boolean {
  if (pendingHistoryPops > 0) {
    pendingHistoryPops -= 1;
    if (reviewing.value && window.location.hash !== "#review") {
      pushReviewHistory();
    }
    return true;
  }
  if (reviewing.value && reviewHistoryPushed) {
    reviewHistoryPushed = false;
    if (bookingForm.processing) {
      pushReviewHistory();
      return true;
    }
    returnToBookingForm();
    return true;
  }
  const state = event.state as { bookingReview?: boolean } | null;
  if (!reviewing.value && state?.bookingReview) {
    if (typeof window.history?.back === "function") {
      pendingHistoryPops += 1;
      window.history.back();
    }
    return true;
  }
  return false;
}

function onDrawerBookingHandoff(event: Event): void {
  if (bookingPaused.value || !isGuest.value) return;
  if (!bookingForm.service && !bookingForm.date && !bookingForm.time) {
    return;
  }
  event.preventDefault();
  const detail = (event as CustomEvent<{ intent?: "login" | "register" }>)
    .detail;
  postHandoff(detail?.intent === "register" ? "register" : "login");
}
onMounted(() => {
  setupGateObserver();
  if (typeof window !== "undefined") {
    unregisterPopstate = registerPopstateInterceptor(onReviewPopstate);
    window.addEventListener("shinjoy:booking-handoff", onDrawerBookingHandoff);
  }
  if (
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function"
  ) {
    compactStackMedia = window.matchMedia("(max-width: 719px)");
    syncCompactStack();
    compactStackMedia.addEventListener?.("change", syncCompactStack);
  }
  if (typeof document !== "undefined") {
    document.addEventListener("visibilitychange", onUnverifiedVisibilityChange);
  }
});
watch(
  [resolvedAccountState, reviewing, detailsSection, gateSection, submitButton],
  () => {
    void nextTick(setupGateObserver);
  },
);
watch(
  [() => bookingForm.time, selectedHasSlotNotice, availabilityPlacement],
  async ([time, hasNotice, placement]) => {
    if (!time || !hasNotice || placement !== "in-group") return;
    await nextTick();
    const reduced =
      typeof window !== "undefined" &&
      typeof window.matchMedia === "function" &&
      window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    const statusEl = document.querySelector<HTMLElement>(
      "[data-picker-group-status]",
    );
    if (!statusEl) return;
    const rect = statusEl.getBoundingClientRect();
    const bar = document.querySelector<HTMLElement>(
      "[data-booking-phone-total]",
    );
    const barHeight =
      bar && !bar.classList.contains("bk-phone-total--hidden")
        ? bar.getBoundingClientRect().height
        : 0;
    const safeBottom = window.innerHeight - barHeight - 20;
    if (rect.height > 0 && rect.bottom > safeBottom) {
      window.scrollBy?.({
        top: Math.ceil(rect.bottom - safeBottom),
        behavior: reduced ? "auto" : "smooth",
      });
      return;
    }
    statusEl.scrollIntoView?.({
      behavior: reduced ? "auto" : "smooth",
      block: "nearest",
    });
  },
);
onUnmounted(() => {
  gateObserver?.disconnect();
  gateObserver = null;
  unregisterPopstate?.();
  unregisterPopstate = null;
  if (typeof window !== "undefined") {
    window.removeEventListener(
      "shinjoy:booking-handoff",
      onDrawerBookingHandoff,
    );
  }
  if (typeof document !== "undefined") {
    document.removeEventListener(
      "visibilitychange",
      onUnverifiedVisibilityChange,
    );
  }
  compactStackMedia?.removeEventListener?.("change", syncCompactStack);
  compactStackMedia = null;
  if (resendTimer !== null) {
    window.clearInterval(resendTimer);
    resendTimer = null;
  }
});
function scrollToSchedule(): void {
  const reduced =
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const target = bookingForm.date
    ? (document.querySelector<HTMLElement>("#f-time") ?? scheduleSection.value)
    : scheduleSection.value;
  target?.scrollIntoView({
    behavior: reduced ? "auto" : "smooth",
    block: "start",
  });
}
function scrollToGate(): void {
  const nextErrors = collectValidationErrors(false);
  localErrors.value = nextErrors;
  if (Object.keys(nextErrors).length) {
    focusFirstLocalError(nextErrors);
    return;
  }
  const reduced =
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  gateSection.value?.scrollIntoView({
    behavior: reduced ? "auto" : "smooth",
    block: "start",
  });
}
function onStickyAction(): void {
  if (needsSchedule.value) {
    scrollToSchedule();
    return;
  }
  if (isGuest.value || isUnverified.value) {
    scrollToGate();
  }
}
function collectValidationErrors(requireContact: boolean): BookingErrors {
  const nextErrors = validateBooking(
    {
      name: requireContact ? bookingForm.name : "guest",
      phone: requireContact ? bookingForm.phone : "",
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
  if (!requireContact) {
    delete nextErrors.name;
    delete nextErrors.phone;
  }
  if (availabilityStatus.value === "auth") {
    delete nextErrors.time;
  } else if (!availabilityAllowsTime.value && !nextErrors.time) {
    nextErrors.time = tr("b.err.time");
  }
  return nextErrors;
}
function focusFirstLocalError(errors: BookingErrors): void {
  const invalidField = Object.keys(errors).find(
    (field): field is keyof BookingErrors => field in errors,
  );
  const selector = invalidField
    ? serverErrorTargets[invalidField as SubmittedField]
    : undefined;
  void focusAfterRender(() =>
    selector ? document.querySelector<HTMLElement>(selector) : null,
  );
}
const shortDisplayDate = computed(() => {
  if (!bookingForm.date) return "";
  const parsed = new Date(`${bookingForm.date}T00:00:00Z`);
  if (Number.isNaN(parsed.getTime())) return bookingForm.date;
  return new Intl.DateTimeFormat(language.value === "id" ? "id-ID" : "en-GB", {
    timeZone: "UTC",
    day: "numeric",
    month: "short",
  }).format(parsed);
});
const stickyScheduleLabel = computed(() => {
  if (!bookingForm.date || !bookingForm.time) {
    return `${total.value.duration} ${tr("d.min")}`;
  }
  return shortDisplayDate.value !== bookingForm.date
    ? `${shortDisplayDate.value} ${bookingForm.time}`
    : bookingForm.time;
});
const stepRecapSchedule = computed(() => {
  if (shortDisplayDate.value && bookingForm.time) {
    return `${shortDisplayDate.value} · ${bookingForm.time} WIB`;
  }
  if (shortDisplayDate.value) {
    return `${shortDisplayDate.value} · ${tr("b.sumempty")}`;
  }
  return labels.value.schedulePending;
});
const checkingVerification = ref(false);
const unverifiedStillPending = ref(false);
const unverifiedError = ref(false);
const handoffError = ref(false);
const submitFailureKind = ref<MutationFailureKind | null>(null);
const submitFailureMessage = computed(() =>
  submitFailureKind.value ? tr(`b.submitError.${submitFailureKind.value}`) : "",
);
const resendingVerification = ref(false);
const verificationResent = ref(false);
const resendCooldown = ref(0);
let resendTimer: number | null = null;
function startResendCooldown(): void {
  if (typeof window === "undefined") return;
  if (resendTimer !== null) window.clearInterval(resendTimer);
  resendCooldown.value = 60;
  resendTimer = window.setInterval(() => {
    if (resendCooldown.value <= 1) {
      resendCooldown.value = 0;
      if (resendTimer !== null) {
        window.clearInterval(resendTimer);
        resendTimer = null;
      }
      return;
    }
    resendCooldown.value -= 1;
  }, 1000);
}
function resendVerificationInline(): void {
  if (resendingVerification.value || resendCooldown.value > 0) return;
  resendingVerification.value = true;
  verificationResent.value = false;
  unverifiedError.value = false;
  router.post(
    "/email/verification-notification",
    {},
    {
      preserveScroll: true,
      onSuccess: () => {
        verificationResent.value = true;
        startResendCooldown();
      },
      onError: () => {
        unverifiedError.value = true;
      },
      ...onUnexpectedVisitFailure(() => {
        unverifiedError.value = true;
        resendingVerification.value = false;
      }),
      onFinish: () => {
        resendingVerification.value = false;
      },
    },
  );
}
let lastUnverifiedVisibilityCheckAt = 0;
function onUnverifiedVisibilityChange(): void {
  if (
    typeof document === "undefined" ||
    document.visibilityState !== "visible" ||
    !isUnverified.value ||
    checkingVerification.value ||
    resendingVerification.value ||
    handoffBusy.value
  ) {
    return;
  }
  const now = Date.now();
  if (now - lastUnverifiedVisibilityCheckAt < 4000) return;
  lastUnverifiedVisibilityCheckAt = now;
  checkVerificationInline(false);
}
function checkVerificationInline(manual = true): void {
  if (checkingVerification.value) return;
  checkingVerification.value = true;
  if (manual) {
    unverifiedStillPending.value = false;
    unverifiedError.value = false;
  }
  router.reload({
    only: ["accountState", "auth"],
    onSuccess: () => {
      if (isVerified.value) {
        unverifiedStillPending.value = false;
        unverifiedError.value = false;
      } else if (manual) {
        unverifiedStillPending.value = true;
      }
    },
    onError: () => {
      if (manual) unverifiedError.value = true;
    },
    ...onUnexpectedVisitFailure(() => {
      if (manual) unverifiedError.value = true;
      checkingVerification.value = false;
    }),
    onFinish: () => {
      checkingVerification.value = false;
    },
  });
}
function postHandoff(intent: HandoffIntent): void {
  if (handoffBusy.value) return;
  handoffIntent.value = intent;
  handoffError.value = false;
  router.post(
    "/booking/handoff",
    {
      intent,
      service: bookingForm.service,
      mode: bookingForm.mode,
      duration: bookingForm.duration,
      extension: bookingForm.extension,
      date: bookingForm.date,
      time: bookingForm.time,
      guests: bookingForm.guests,
      ...(onlinePaymentsEnabled.value
        ? { payment_preference: bookingForm.payment_preference }
        : {}),
    },
    {
      preserveScroll: false,
      onSuccess: () => {
        window.scrollTo?.({ top: 0, left: 0, behavior: "instant" });
      },
      onError: () => {
        handoffError.value = true;
      },
      ...onUnexpectedVisitFailure(() => {
        handoffError.value = true;
        handoffIntent.value = null;
      }),
      onFinish: () => {
        handoffIntent.value = null;
      },
    },
  );
}
function startHandoff(intent: "register" | "login"): void {
  if (handoffBusy.value) return;
  const nextErrors = collectValidationErrors(false);
  localErrors.value = nextErrors;
  if (Object.keys(nextErrors).length) {
    focusFirstLocalError(nextErrors);
    return;
  }
  postHandoff(intent);
}
function submit(): void {
  if (bookingForm.processing || handoffBusy.value || recoveryRequired.value)
    return;

  if (!isVerified.value) {
    scrollToGate();
    return;
  }

  const nextErrors = collectValidationErrors(true);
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
    pushReviewHistory();
    void focusAfterRender(() => reviewHeading.value, "start");
    return;
  }

  focusFirstLocalError(localErrors.value);
}
function editSection(section: "treatment" | "schedule" | "guest"): void {
  if (bookingForm.processing) return;
  submitFailureKind.value = null;
  reviewing.value = false;
  popReviewHistory();
  void focusAfterRender(
    () => {
      if (section === "treatment") {
        return document.querySelector<HTMLElement>(
          "[data-booking-service-group]",
        );
      }
      if (section === "schedule") {
        return (
          document.querySelector<HTMLElement>("#f-time") ??
          scheduleSection.value
        );
      }
      return nameInput.value;
    },
    section === "guest" ? "center" : "start",
  );
}
function edit(): void {
  if (bookingForm.processing) return;
  submitFailureKind.value = null;
  returnToBookingForm();
  popReviewHistory();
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
  submitFailureKind.value = null;
  bookingForm
    .transform(() => payload)
    .post("/bookings", {
      preserveScroll: "errors",
      onSuccess: () => {
        submitFailureKind.value = null;
        reviewHistoryPushed = false;
        window.scrollTo?.({ top: 0, left: 0, behavior: "instant" });
      },
      onError: (errors) => {
        submitFailureKind.value = null;
        reviewing.value = false;
        popReviewHistory();
        if (availabilityEnabled.value && (errors.time || errors.date)) {
          refreshAvailability();
        }
        void focusSubmissionError(errors);
      },
      ...onUnexpectedVisitFailure((kind) => {
        submitFailureKind.value = kind;
      }),
    });
}
</script>

<template>
  <Head :title="`${tr('b.title')} · Shin Joy Spa Malang`" />
  <MainLayout>
    <header class="bk-head">
      <div class="container">
        <button
          v-if="reviewing && !bookingPaused"
          type="button"
          class="bk-head__back bk-head__back--button"
          data-booking-back-edit
          :disabled="bookingForm.processing"
          @click="edit"
        >
          <ArrowLeft aria-hidden="true" />{{ labels.backToForm }}
        </button>
        <Link v-else class="bk-head__back" href="/services">
          <ArrowLeft aria-hidden="true" />{{ labels.back }}
        </Link>
        <h1>{{ bookingPaused ? tr("b.closedTitle") : tr("b.title") }}</h1>
        <p>
          {{
            bookingPaused
              ? tr("b.closedIntro")
              : reviewing
                ? labels.reviewIntro
                : labels.intro
          }}
        </p>
      </div>
    </header>

    <section class="section bk-main">
      <div class="container">
        <section
          v-if="bookingPaused"
          class="bk-closed"
          role="status"
          data-booking-closed
        >
          <p class="bk-closed__badge">{{ tr("b.closedBadge") }}</p>
          <h2 class="h3">{{ tr("b.closedHeading") }}</h2>
          <p class="bk-closed__body">{{ tr("b.closedBody") }}</p>
          <div
            v-if="bookingPausedReason"
            class="bk-closed__note"
            data-booking-closed-reason
          >
            <p class="bk-closed__note-label">{{ tr("b.closedNoteLabel") }}</p>
            <p class="bk-closed__note-text">{{ bookingPausedReason }}</p>
          </div>
          <div class="bk-closed__actions">
            <Link class="btn btn-primary" href="/services">
              {{ tr("b.closedBrowseServices") }}
            </Link>
            <Link v-if="isVerified" class="btn btn-outline" href="/bookings">
              {{ tr("b.closedMyBookings") }}
            </Link>
          </div>
          <div
            v-if="contactInformation.phones.length"
            class="bk-closed__contact"
          >
            <p class="bk-closed__contact-label">
              {{ tr("b.closedContactHeading") }}
            </p>
            <div class="bk-closed__contact-links">
              <a
                v-for="item in contactInformation.phones"
                :key="item.phone"
                class="bk-closed__contact-link"
                :href="item.whatsappUrl || item.phoneUrl"
                :target="item.whatsappUrl ? '_blank' : undefined"
                :rel="item.whatsappUrl ? 'noopener noreferrer' : undefined"
              >
                <span>{{ item.label }} · {{ item.phone }}</span>
                <ExternalLink v-if="item.whatsappUrl" aria-hidden="true" />
              </a>
            </div>
          </div>
        </section>
        <section v-else-if="reviewing" class="form-success show">
          <h2 ref="reviewHeading" class="h3" tabindex="-1">
            {{ labels.review }}
          </h2>
          <p class="bk-review__status" role="status" aria-live="polite">
            {{ bookingForm.processing ? labels.pending : labels.noReservation }}
          </p>
          <p class="bk-review__note" data-booking-approval-note>
            {{ labels.approvalNote }}
          </p>
          <div class="booking-recap">
            <div class="booking-recap__group">
              <div class="booking-recap__group-head">
                <p class="booking-recap__group-title">
                  {{ tr("b.reviewGroupTreatment") }}
                </p>
                <button
                  type="button"
                  class="booking-recap__group-edit"
                  data-booking-edit-treatment
                  :disabled="bookingForm.processing"
                  :aria-label="`${tr('b.reviewEdit')} ${tr('b.reviewGroupTreatment')}`"
                  @click="editSection('treatment')"
                >
                  {{ tr("b.reviewEdit") }}
                </button>
              </div>
              <div class="summary-row">
                <span>{{ tr("b.reviewPackage") }}</span
                ><span>{{ packageName }}</span>
              </div>
              <div class="summary-row">
                <span>{{ labels.mode }}</span
                ><span>{{ modeLabel }}</span>
              </div>
              <div v-if="hasExtension" class="summary-row">
                <span>{{ labels.base }}</span
                ><span>{{ selected.duration }} {{ tr("d.min") }}</span>
              </div>
              <div v-if="hasExtension" class="summary-row">
                <span>{{ labels.extension }}</span
                ><span>{{ extensionLabel }}</span>
              </div>
              <div class="summary-row">
                <span>{{ tr("b.sumduration") }}</span
                ><span>{{ total.duration }} {{ tr("d.min") }}</span>
              </div>
            </div>
            <div class="booking-recap__group">
              <div class="booking-recap__group-head">
                <p class="booking-recap__group-title">
                  {{ tr("b.reviewGroupSchedule") }}
                </p>
                <button
                  type="button"
                  class="booking-recap__group-edit"
                  data-booking-edit-schedule
                  :disabled="bookingForm.processing"
                  :aria-label="`${tr('b.reviewEdit')} ${tr('b.reviewGroupSchedule')}`"
                  @click="editSection('schedule')"
                >
                  {{ tr("b.reviewEdit") }}
                </button>
              </div>
              <div class="summary-row">
                <span>{{ tr("b.sumdate") }}</span
                ><span>{{ displayDate }}</span>
              </div>
              <div class="summary-row">
                <span>{{ tr("b.sumtime") }}</span
                ><span>{{
                  bookingForm.time
                    ? `${bookingForm.time} WIB`
                    : tr("b.sumempty")
                }}</span>
              </div>
              <div
                class="summary-row summary-row--payment"
                data-booking-review-payment
              >
                <span>{{ labels.paymentMethod }}</span
                ><span>{{ reviewPaymentLabel }}</span>
              </div>
              <div class="summary-row">
                <span>{{ tr("b.fguests") }}</span
                ><span>{{ tr(`b.guest${bookingForm.guests}`) }}</span>
              </div>
            </div>
            <div class="booking-recap__group">
              <div class="booking-recap__group-head">
                <p class="booking-recap__group-title">
                  {{ tr("b.reviewGroupGuest") }}
                </p>
                <button
                  type="button"
                  class="booking-recap__group-edit"
                  data-booking-edit-guest
                  :disabled="bookingForm.processing"
                  :aria-label="`${tr('b.reviewEdit')} ${tr('b.reviewGroupGuest')}`"
                  @click="editSection('guest')"
                >
                  {{ tr("b.reviewEdit") }}
                </button>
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
            </div>
            <div class="summary-total">
              <span class="summary-total__label">
                <span>{{
                  pricingVerified ? tr("bookings.total") : tr("b.total")
                }}</span
                ><template v-if="pricingVerified"
                  >{{ " " }}<small>{{ pricingBasisLabel }}</small></template
                >
              </span>
              <span class="amt">Rp {{ idrFormatter.format(total.price) }}</span>
            </div>
            <p class="estimate-scope">{{ scopeCopy }}</p>
          </div>
          <RoomAvailability
            v-if="availabilityEnabled"
            :language="language"
            :status="availabilityStatus"
            :slots="roomSlots"
            :selected-time="bookingForm.time"
            :generated-at="availabilityGeneratedAt"
            compact
            reviewing
            handoff-sign-in
            @refresh="refreshAvailability"
            @sign-in="postHandoff('login')"
          />
          <p
            v-if="fieldError('submission_key')"
            id="booking-submit-error"
            class="err"
            role="alert"
            aria-live="assertive"
          >
            {{ fieldError("submission_key") }}
          </p>
          <p
            v-else-if="submitFailureMessage"
            id="booking-transport-error"
            class="err"
            role="alert"
            data-booking-transport-error
          >
            {{ submitFailureMessage }}
          </p>
          <div class="bk-review__actions">
            <button
              type="button"
              class="btn btn--primary"
              data-booking-confirm
              :disabled="bookingForm.processing || !availabilityAllowsTime"
              @click="confirm"
            >
              {{ bookingForm.processing ? labels.pending : labels.confirm }}
            </button>
            <button
              type="button"
              class="btn btn--ghost"
              data-booking-edit
              :disabled="bookingForm.processing"
              @click="edit"
            >
              {{ labels.edit }}
            </button>
          </div>
        </section>
        <div v-else class="booking-layout">
          <form
            novalidate
            class="bk-form"
            @submit.prevent="submit"
            @focusin="onFormFocusIn"
            @focusout="onFormFocusOut"
          >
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
                    <span class="bk-package__desc" data-booking-package-desc>{{
                      packageDescription(item)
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

            <section
              id="booking-schedule"
              ref="scheduleSection"
              class="bk-step"
            >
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
                        availabilityEnabled ? ['room-availability-status'] : [],
                      )
                    "
                    :empty-text="timesEmptyText"
                    :max-advance-days="props.bookingHorizonDays ?? undefined"
                    :show-date-input="false"
                    group-times
                    @update:month="visibleMonth = $event"
                  >
                    <template
                      v-if="
                        selectionTimeCleared ||
                        availabilityPlacement === 'before-times'
                      "
                      #times-top-status
                    >
                      <p
                        v-if="selectionTimeCleared"
                        class="bk-time-notice"
                        role="status"
                        aria-live="polite"
                        data-booking-time-cleared
                      >
                        {{
                          tr("b.timeClearedByChange", {
                            time: selectionTimeCleared,
                          })
                        }}
                      </p>
                      <RoomAvailability
                        v-if="availabilityPlacement === 'before-times'"
                        :language="language"
                        :status="availabilityStatus"
                        :slots="roomSlots"
                        :selected-time="bookingForm.time"
                        :generated-at="availabilityGeneratedAt"
                        :needs="availabilityQuery ? 'date' : 'treatment'"
                        :restored-time-lost="restoredTimeLost"
                        compact
                        docked
                        handoff-sign-in
                        @refresh="refreshAvailability"
                        @sign-in="postHandoff('login')"
                      />
                    </template>
                    <template
                      v-if="availabilityPlacement === 'in-group'"
                      #selected-time-status
                    >
                      <RoomAvailability
                        :language="language"
                        :status="availabilityStatus"
                        :slots="roomSlots"
                        :selected-time="bookingForm.time"
                        :generated-at="availabilityGeneratedAt"
                        :needs="availabilityQuery ? 'date' : 'treatment'"
                        :restored-time-lost="restoredTimeLost"
                        compact
                        docked
                        handoff-sign-in
                        @refresh="refreshAvailability"
                        @sign-in="postHandoff('login')"
                      />
                    </template>
                  </DateTimePicker>
                  <RoomAvailability
                    v-if="availabilityPlacement === 'below'"
                    :language="language"
                    :status="availabilityStatus"
                    :slots="roomSlots"
                    :selected-time="bookingForm.time"
                    :generated-at="availabilityGeneratedAt"
                    :needs="availabilityQuery ? 'date' : 'treatment'"
                    :restored-time-lost="restoredTimeLost"
                    compact
                    handoff-sign-in
                    @refresh="refreshAvailability"
                    @sign-in="postHandoff('login')"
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
                <div
                  v-if="guestOptions.length === 1"
                  class="bk-guest-static bk-fields__wide"
                  data-booking-single-guest
                >
                  <span class="bk-guest-static__label">{{
                    tr("b.fguests")
                  }}</span>
                  <span class="bk-guest-static__value">
                    <strong>{{ tr(`b.guest${guestOptions[0]}`) }}</strong>
                    <span class="bk-guest-static__hint">
                      {{ labels.singleGuestPrefix
                      }}<a
                        v-if="
                          contactInformation.whatsappUrl ||
                          contactInformation.phoneUrl
                        "
                        class="bk-guest-static__link"
                        :href="
                          contactInformation.whatsappUrl ||
                          contactInformation.phoneUrl
                        "
                        :target="
                          contactInformation.whatsappUrl ? '_blank' : undefined
                        "
                        :rel="
                          contactInformation.whatsappUrl
                            ? 'noopener noreferrer'
                            : undefined
                        "
                        >{{ labels.singleGuestLink }}</a
                      ><template v-else>{{ labels.singleGuestLink }}</template
                      >.
                    </span>
                  </span>
                </div>
                <div v-else class="field bk-fields__wide">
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
            </section>

            <section v-if="isVerified" ref="detailsSection" class="bk-step">
              <header class="bk-step__head">
                <h2>3. {{ labels.s3 }}</h2>
                <p data-booking-contact-note>{{ labels.s3sub }}</p>
              </header>
              <div
                v-if="total.duration > 0"
                class="bk-step-recap"
                data-booking-step-recap
              >
                <div class="bk-step-recap__top">
                  <span class="bk-step-recap__title">{{ packageName }}</span>
                  <strong class="bk-step-recap__price"
                    >Rp {{ idrFormatter.format(total.price) }}</strong
                  >
                </div>
                <p class="bk-step-recap__meta">
                  <span
                    >{{ modeLabel }} · {{ total.duration }}
                    {{ tr("d.min") }}</span
                  >
                  <span aria-hidden="true">·</span>
                  <span>{{ stepRecapSchedule }}</span>
                </p>
              </div>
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
                <div class="field" :class="{ invalid: fieldError('phone') }">
                  <label for="f-phone">{{ tr("b.fphone") }}</label
                  ><input
                    id="f-phone"
                    v-model="bookingForm.phone"
                    type="tel"
                    inputmode="tel"
                    maxlength="32"
                    autocomplete="tel"
                    :aria-invalid="fieldError('phone') ? 'true' : undefined"
                    :aria-describedby="
                      describedBy(
                        'phone',
                        showPhoneEmptyWarning
                          ? ['f-phone-hint', 'f-phone-warning']
                          : ['f-phone-hint'],
                      )
                    "
                  />
                  <span id="f-phone-hint" class="bk-field-hint">{{
                    tr("auth.register.phoneHint")
                  }}</span>
                  <p
                    v-if="showPhoneEmptyWarning"
                    id="f-phone-warning"
                    class="bk-phone-warning"
                    role="status"
                    aria-live="polite"
                    data-booking-phone-warning
                  >
                    {{ tr("b.phoneEmptyWarning") }}
                  </p>
                  <span id="f-phone-error" class="err">{{
                    fieldError("phone")
                  }}</span>
                </div>
                <div
                  class="field bk-fields__wide"
                  :class="{ invalid: fieldError('notes') }"
                >
                  <label for="f-notes">{{ tr("b.fnotes") }}</label
                  ><textarea
                    id="f-notes"
                    v-model="bookingForm.notes"
                    maxlength="1000"
                    :placeholder="tr('b.fnotesph')"
                    :aria-invalid="fieldError('notes') ? 'true' : undefined"
                    :aria-describedby="describedBy('notes', ['f-notes-hint'])"
                  ></textarea>
                  <span id="f-notes-hint" class="bk-field-hint">{{
                    tr("b.notesHint")
                  }}</span>
                  <span id="f-notes-error" class="err">{{
                    fieldError("notes")
                  }}</span>
                </div>
              </div>
            </section>

            <section
              v-else-if="isGuest"
              ref="gateSection"
              class="bk-step bk-account-gate"
              data-booking-guest-gate
            >
              <header class="bk-step__head">
                <h2>3. {{ labels.guestStepTitle }}</h2>
                <p>{{ labels.guestStepSub }}</p>
              </header>
              <div
                v-if="total.duration > 0"
                class="bk-step-recap"
                data-booking-step-recap
              >
                <div class="bk-step-recap__top">
                  <span class="bk-step-recap__title">{{ packageName }}</span>
                  <strong class="bk-step-recap__price"
                    >Rp {{ idrFormatter.format(total.price) }}</strong
                  >
                </div>
                <p class="bk-step-recap__meta">
                  <span
                    >{{ modeLabel }} · {{ total.duration }}
                    {{ tr("d.min") }}</span
                  >
                  <span aria-hidden="true">·</span>
                  <span>{{ stepRecapSchedule }}</span>
                </p>
              </div>
              <p
                v-if="!onlinePaymentsEnabled"
                class="bk-account-gate__reassure"
                data-booking-guest-pay-note
              >
                {{ tr("b.guestPayAtSpa") }}
              </p>
              <p
                v-if="handoffError"
                class="err"
                role="alert"
                aria-live="polite"
                data-booking-handoff-error
              >
                {{ tr("b.handoffError") }}
              </p>
              <div class="bk-account-gate__actions">
                <button
                  type="button"
                  class="btn btn--primary btn--lg"
                  data-booking-handoff-register
                  :disabled="handoffBusy"
                  @click="startHandoff('register')"
                >
                  {{
                    handoffIntent === "register"
                      ? labels.redirecting
                      : labels.guestRegister
                  }}
                  <ArrowRight
                    v-if="handoffIntent !== 'register'"
                    class="bk-submit__icon"
                    aria-hidden="true"
                  />
                </button>
                <button
                  type="button"
                  class="btn btn--ghost btn--lg"
                  data-booking-handoff-login
                  :disabled="handoffBusy"
                  @click="startHandoff('login')"
                >
                  {{
                    handoffIntent === "login"
                      ? labels.redirecting
                      : labels.guestLogin
                  }}
                </button>
              </div>
            </section>

            <section
              v-else
              ref="gateSection"
              class="bk-step bk-account-gate"
              data-booking-unverified-gate
            >
              <header class="bk-step__head">
                <h2>3. {{ labels.unverifiedStepTitle }}</h2>
                <p>{{ labels.unverifiedStepSub }}</p>
              </header>
              <div
                v-if="total.duration > 0"
                class="bk-step-recap"
                data-booking-step-recap
              >
                <div class="bk-step-recap__top">
                  <span class="bk-step-recap__title">{{ packageName }}</span>
                  <strong class="bk-step-recap__price"
                    >Rp {{ idrFormatter.format(total.price) }}</strong
                  >
                </div>
                <p class="bk-step-recap__meta">
                  <span
                    >{{ modeLabel }} · {{ total.duration }}
                    {{ tr("d.min") }}</span
                  >
                  <span aria-hidden="true">·</span>
                  <span>{{ stepRecapSchedule }}</span>
                </p>
              </div>
              <p
                v-if="user?.email"
                class="bk-account-gate__reassure"
                data-booking-unverified-email
              >
                {{ tr("b.unverifiedSentTo") }} <strong>{{ user.email }}</strong>
              </p>
              <p class="bk-account-gate__hint" data-booking-unverified-spam>
                {{ tr("auth.verify.spamHint") }}
              </p>
              <p
                v-if="unverifiedStillPending"
                class="bk-time-notice"
                role="status"
                aria-live="polite"
                data-booking-unverified-pending
              >
                {{ tr("b.unverifiedNotYet") }}
              </p>
              <p
                v-if="verificationResent"
                class="bk-time-notice"
                role="status"
                aria-live="polite"
                data-booking-unverified-resent
              >
                {{ tr("b.unverifiedResent") }}
              </p>
              <p
                v-if="unverifiedError || handoffError"
                class="err"
                role="alert"
                aria-live="polite"
                data-booking-unverified-error
              >
                {{
                  handoffError ? tr("b.handoffError") : tr("b.unverifiedError")
                }}
              </p>
              <div class="bk-account-gate__actions">
                <button
                  type="button"
                  class="btn btn--primary btn--lg"
                  data-booking-check-verified
                  :disabled="
                    checkingVerification || handoffBusy || resendingVerification
                  "
                  @click="checkVerificationInline(true)"
                >
                  {{
                    checkingVerification
                      ? tr("auth.verify.checking")
                      : tr("b.unverifiedCheck")
                  }}
                </button>
                <button
                  type="button"
                  class="btn btn--ghost btn--lg"
                  data-booking-resend-inline
                  :disabled="
                    resendingVerification ||
                    resendCooldown > 0 ||
                    checkingVerification ||
                    handoffBusy
                  "
                  @click="resendVerificationInline"
                >
                  {{
                    resendCooldown > 0
                      ? tr("auth.verify.resendCooldown", {
                          seconds: resendCooldown,
                        })
                      : tr("b.unverifiedResend")
                  }}
                </button>
                <button
                  type="button"
                  class="bk-account-gate__link"
                  data-booking-handoff-verify
                  :disabled="
                    handoffBusy || checkingVerification || resendingVerification
                  "
                  @click="postHandoff('change-email')"
                >
                  {{
                    handoffIntent === "change-email"
                      ? labels.redirecting
                      : tr("auth.verify.wrongEmail")
                  }}
                </button>
              </div>
            </section>

            <div
              v-if="total.duration"
              class="bk-phone-total"
              :class="{ 'bk-phone-total--hidden': hideStickyBar }"
              :aria-hidden="hideStickyBar ? 'true' : undefined"
              :inert="hideStickyBar || undefined"
              data-booking-phone-total
            >
              <div class="bk-phone-total__meta">
                <strong>Rp {{ idrFormatter.format(total.price) }}</strong>
                <span class="bk-phone-total__detail">
                  <span>{{ packageName }}</span
                  ><span aria-hidden="true">·</span
                  ><span>{{ stickyScheduleLabel }}</span>
                </span>
              </div>
              <button
                :type="stickyScrolls ? 'button' : 'submit'"
                class="btn btn--primary bk-phone-total__cta"
                data-booking-phone-submit
                :tabindex="hideStickyBar ? -1 : undefined"
                :disabled="
                  bookingForm.processing || handoffBusy || recoveryRequired
                "
                @click="stickyScrolls ? onStickyAction() : undefined"
              >
                <span>{{ stickyActionLabel }}</span>
                <ArrowDown
                  v-if="
                    stickyScrolls && !bookingForm.processing && !handoffBusy
                  "
                  class="bk-submit__icon"
                  aria-hidden="true"
                />
              </button>
            </div>

            <button
              v-if="isVerified"
              ref="submitButton"
              type="submit"
              class="btn btn--primary btn--lg btn--block bk-submit"
              :disabled="bookingForm.processing || recoveryRequired"
            >
              {{ bookingForm.processing ? labels.pending : labels.action }}
              <ArrowRight class="bk-submit__icon" aria-hidden="true" />
            </button>
          </form>
          <aside
            class="summary-card"
            :class="{
              'summary-card--no-mobile-help': !contactInformation.whatsappUrl,
            }"
            :aria-label="tr('b.summary')"
          >
            <div class="summary-card__head">
              <span class="summary-card__eyebrow">{{ tr("b.summary") }}</span>
              <h3>{{ packageName }}</h3>
              <p v-if="servicePackage">{{ modeLabel }}</p>
            </div>
            <div v-if="hasExtension" class="summary-row">
              <span>{{ labels.base }}</span
              ><span>{{
                selected.duration ? `${selected.duration} ${tr("d.min")}` : "—"
              }}</span>
            </div>
            <div v-if="hasExtension" class="summary-row">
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
              ><span>{{
                bookingForm.time ? `${bookingForm.time} WIB` : tr("b.sumempty")
              }}</span>
            </div>
            <div class="summary-row">
              <span>{{ labels.paymentMethod }}</span
              ><span>{{ paymentPreferenceLabel }}</span>
            </div>
            <div class="summary-total">
              <span class="summary-total__label">
                <span>{{
                  pricingVerified ? tr("bookings.total") : tr("b.total")
                }}</span
                ><template v-if="pricingVerified"
                  >{{ " " }}<small>{{ pricingBasisLabel }}</small></template
                >
              </span>
              <span class="amt">{{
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
.bk-head__back--button {
  padding: 0;
  border: 0;
  background: transparent;
  font-family: inherit;
  cursor: pointer;
}
.bk-head__back--button:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
.bk-head__back:hover {
  color: var(--rose-strong);
}
.bk-head__back--button:focus-visible {
  outline: 3px solid var(--rose);
  outline-offset: 3px;
  border-radius: 4px;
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
  scroll-margin-top: 92px;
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
  align-items: start;
  gap: 0.15rem 0.65rem;
  margin: 0;
  padding: 0.85rem 1rem;
  border: 1px solid var(--field-border);
  border-radius: 0.75rem;
  background: var(--paper);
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
  grid-row: span 3;
  align-self: start;
  width: 1.1rem;
  height: 1.1rem;
  min-height: 0;
  margin: 0.22rem 0 0;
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
.bk-package__desc {
  color: var(--text-muted);
  font-size: 0.8125rem;
  font-weight: 400;
  line-height: 1.4;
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
  border: 1px solid var(--field-border);
  border-radius: 0.75rem;
  background: var(--paper);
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
  border: 1px solid var(--field-border);
  border-radius: 0.75rem;
  background: var(--paper);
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
  border-color: var(--rose);
  box-shadow: 0 0 0 3px var(--rose-soft);
}
.bk-form .field input:not([type="radio"]):focus-visible,
.bk-form .field select:focus-visible,
.bk-form .field textarea:focus-visible {
  outline: 2px solid var(--rose-strong);
  outline-offset: 2px;
}
.bk-form .field input[aria-invalid="true"],
.bk-form .field select[aria-invalid="true"],
.bk-form .field textarea[aria-invalid="true"] {
  border-color: var(--rose-strong);
}
.bk-guest-static {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.25rem 0.75rem;
  padding: 0.7rem 0.9rem;
  border: 1px solid var(--line);
  border-radius: 0.75rem;
  background: var(--surface);
  font-size: 0.875rem;
}
.bk-guest-static__label {
  color: var(--text-muted);
  font-weight: 600;
}
.bk-guest-static__value {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.25rem 0.5rem;
  color: var(--ink);
}
.bk-guest-static__hint {
  color: var(--text-muted);
  font-size: 0.8rem;
}
.bk-guest-static__link {
  position: relative;
  color: var(--rose-strong);
  font-weight: 700;
  text-decoration: underline;
  text-underline-offset: 3px;
}
@media (pointer: coarse) {
  .bk-guest-static__link {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    margin-block: -0.65rem;
  }
}
.bk-account-gate__reassure {
  margin: -0.35rem 0 0;
  color: var(--ink);
  font-size: 0.875rem;
  font-weight: 600;
}
.bk-account-gate__hint {
  margin: -0.35rem 0 0;
  color: var(--text-muted);
  font-size: 0.85rem;
  line-height: 1.5;
}
.bk-account-gate__link {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--rose-strong);
  font: inherit;
  font-size: 0.875rem;
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
  cursor: pointer;
}
.bk-account-gate__link:focus-visible {
  outline: 3px solid var(--rose);
  outline-offset: 3px;
  border-radius: 4px;
}
.bk-account-gate__link:disabled {
  cursor: default;
  opacity: 0.55;
}
.bk-time-notice {
  margin: 0 0 0.5rem;
  padding: 0.625rem 0.875rem;
  border: 1px solid color-mix(in srgb, var(--gold-deep) 35%, transparent);
  border-radius: 0.625rem;
  background: var(--gold-soft);
  color: var(--ink);
  font-size: 0.85rem;
  font-weight: 600;
  line-height: 1.5;
}
.bk-account-gate__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}
.bk-account-gate__actions .btn {
  gap: 0.5em;
}
.bk-submit {
  gap: 0.55em;
}
.bk-submit__icon {
  width: 1rem;
  height: 1rem;
}
.bk-phone-warning {
  margin: 0.2rem 0 0;
  padding: 0.55rem 0.75rem;
  border: 1px solid color-mix(in srgb, var(--gold-deep) 40%, transparent);
  border-radius: 0.625rem;
  background: var(--gold-soft);
  color: var(--ink);
  font-size: 0.8125rem;
  line-height: 1.45;
}
.bk-step-recap {
  display: none;
}
.bk-phone-total {
  display: none;
}
/* The summary drops below the form here, so the total and primary CTA stay reachable. */
@media (max-width: 900px) {
  .bk-step-recap {
    display: grid;
    gap: 0.2rem;
    padding: 0.7rem 0.9rem;
    border: 1px solid var(--line);
    border-radius: 0.75rem;
    background: var(--surface);
  }
  .bk-step-recap__top {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.75rem;
  }
  .bk-step-recap__title {
    min-width: 0;
    color: var(--ink);
    font-size: 0.9375rem;
    font-weight: 700;
    overflow-wrap: anywhere;
  }
  .bk-step-recap__price {
    flex: none;
    color: var(--ink);
    font-family: var(--font-body);
    font-size: 0.95rem;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .bk-step-recap__meta {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0.1rem 0.4rem;
    margin: 0;
    color: var(--text-muted);
    font-size: 0.8125rem;
    line-height: 1.4;
    font-variant-numeric: tabular-nums;
  }
  /* A sticky grid item could not leave its own row. */
  .bk-form {
    display: flex;
    flex-direction: column;
  }
  .bk-main {
    padding-bottom: calc(5.5rem + env(safe-area-inset-bottom));
  }
  .bk-phone-total {
    position: fixed;
    left: 0;
    right: 0;
    bottom: 0;
    z-index: 40;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 0.75rem;
    padding: 0.65rem var(--gutter) calc(0.65rem + env(safe-area-inset-bottom));
    border-top: 1px solid var(--line);
    background: var(--bg);
    box-shadow: 0 -2px 8px rgba(36, 26, 24, 0.06);
    color: var(--text-muted);
    font-size: 0.8rem;
    /* Return shortly after leaving a typed field so a tap near the bottom edge lands cleanly. */
    transition:
      opacity 0.2s ease 0.35s,
      transform 0.2s var(--ease-out-expo) 0.35s,
      pointer-events 0s linear 0.35s;
  }
  .bk-phone-total--hidden {
    opacity: 0;
    transform: translateY(100%);
    pointer-events: none;
    visibility: hidden;
    transition:
      opacity 0.18s ease,
      transform 0.2s var(--ease-out-expo);
  }
  .bk-phone-total:focus-within {
    transition: none;
  }
  .bk-phone-total__meta {
    display: grid;
    gap: 0.1rem;
    min-width: 0;
  }
  .bk-phone-total__detail {
    display: flex;
    align-items: baseline;
    gap: 0.35rem;
    overflow: hidden;
    white-space: nowrap;
  }
  .bk-phone-total__detail span:first-child {
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .bk-phone-total__detail span:last-child {
    flex: none;
    font-variant-numeric: tabular-nums;
  }
  .bk-phone-total strong {
    color: var(--ink);
    font-family: var(--font-body);
    font-size: 1rem;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
  .bk-phone-total__cta {
    flex: none;
    min-height: 44px;
    padding: 0.6rem 1.05rem;
    font-size: 0.9rem;
    white-space: nowrap;
  }
  /* Move out of the way while typing without hiding from the Tab order or snapping back mid-tap. */
  .bk-form:has(:is(input:not([type="radio"]), select, textarea):focus)
    .bk-phone-total {
    opacity: 0;
    transform: translateY(100%);
    pointer-events: none;
    visibility: hidden;
    transition: none;
  }
  .bk-form :is(button, input, select, textarea) {
    scroll-margin-bottom: 5.5rem;
  }
}
@media (max-width: 360px) {
  .bk-phone-total {
    gap: 0.4rem;
    padding-inline: 0.75rem;
  }
  .bk-phone-total__detail {
    gap: 0.25rem;
    font-size: 0.75rem;
  }
  .bk-phone-total__cta {
    padding: 0.55rem 0.75rem;
    font-size: 0.8125rem;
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
.bk-closed {
  max-width: 42rem;
  display: grid;
  gap: 1.15rem;
  padding: clamp(1.5rem, 4vw, 2.5rem);
  border: 1px solid color-mix(in srgb, var(--ink) 14%, transparent);
  border-radius: 1.25rem;
  background: var(--surface, #fff);
  text-align: left;
}
.bk-closed__badge {
  width: fit-content;
  margin: 0;
  padding: 0.3rem 0.75rem;
  border: 1px solid color-mix(in srgb, var(--gold, #b08b4f) 45%, transparent);
  border-radius: 999px;
  background: color-mix(in srgb, var(--rose, #f3e4e0) 55%, transparent);
  color: var(--ink);
  font-size: 0.8125rem;
  font-weight: 700;
  letter-spacing: 0.02em;
}
.bk-closed h2 {
  margin: 0;
}
.bk-closed__body {
  margin: 0;
  color: var(--muted);
  line-height: 1.65;
}
.bk-closed__note {
  display: grid;
  gap: 0.35rem;
  padding: 1rem 1.15rem;
  border-left: 3px solid var(--gold, #b08b4f);
  border-radius: 0.5rem;
  background: color-mix(in srgb, var(--rose, #f3e4e0) 38%, transparent);
}
.bk-closed__note-label {
  margin: 0;
  color: var(--muted);
  font-size: 0.8125rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
.bk-closed__note-text {
  margin: 0;
  color: var(--ink);
  line-height: 1.6;
  white-space: pre-line;
  overflow-wrap: anywhere;
}
.bk-closed__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  padding-top: 0.25rem;
}
.bk-closed__actions .btn {
  min-height: 44px;
}
.bk-closed__contact {
  display: grid;
  gap: 0.55rem;
  padding-top: 1rem;
  border-top: 1px solid color-mix(in srgb, var(--ink) 12%, transparent);
}
.bk-closed__contact-label {
  margin: 0;
  color: var(--muted);
  font-size: 0.875rem;
  font-weight: 600;
}
.bk-closed__contact-links {
  display: flex;
  flex-wrap: wrap;
  gap: 0.6rem;
}
.bk-closed__contact-link {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  min-height: 44px;
  padding: 0.5rem 0.9rem;
  border: 1px solid color-mix(in srgb, var(--ink) 18%, transparent);
  border-radius: 0.75rem;
  color: var(--ink);
  font-size: 0.9rem;
  font-weight: 600;
  text-decoration: none;
  transition:
    background-color 150ms ease,
    border-color 150ms ease;
}
.bk-closed__contact-link:hover {
  border-color: var(--ink);
  background: color-mix(in srgb, var(--rose, #f3e4e0) 45%, transparent);
}
.bk-closed__contact-link svg {
  width: 0.95rem;
  height: 0.95rem;
  flex-shrink: 0;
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
.bk-review__status {
  display: inline-flex;
  align-items: center;
  width: fit-content;
  margin: 0.7rem 0 0.55rem;
  padding: 0.3rem 0.75rem;
  border: 1px solid var(--line);
  border-radius: 999px;
  background: var(--gold-soft);
  color: var(--ink);
  font-size: 0.8125rem;
  font-weight: 700;
  line-height: 1.3;
}
.bk-review__note {
  margin: 0;
  color: var(--text-muted);
  font-size: 0.92rem;
  line-height: 1.55;
}
.booking-recap__group {
  padding-top: 0.55rem;
}
.booking-recap__group + .booking-recap__group {
  margin-top: 0.55rem;
  padding-top: 0.75rem;
  border-top: 1px solid var(--line);
}
.booking-recap__group-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
  margin-bottom: 0.1rem;
}
.booking-recap__group-title {
  margin: 0;
  font-size: 0.75rem;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--text-muted);
}
.booking-recap__group-edit {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  min-width: 44px;
  min-height: 44px;
  margin: -0.6rem -0.25rem -0.5rem 0;
  padding: 0 0.25rem;
  border: 0;
  background: transparent;
  color: var(--rose-strong);
  font: inherit;
  font-size: 0.8125rem;
  font-weight: 700;
  text-decoration: underline;
  text-underline-offset: 3px;
  cursor: pointer;
}
.booking-recap__group-edit:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.booking-recap__group-edit:focus-visible {
  outline: 2px solid var(--rose-strong);
  outline-offset: 2px;
  border-radius: 0.25rem;
}
.bk-field-hint {
  color: var(--text-muted);
  font-size: 0.78rem;
  line-height: 1.45;
}
.booking-recap__group .summary-row:last-child {
  border-bottom: 0;
}
.booking-recap .summary-row {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  column-gap: 1rem;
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
.summary-total__label {
  display: grid;
  gap: 0.1rem;
  min-width: 0;
}
.summary-total__label > span {
  font-weight: 700;
  color: var(--ink);
}
.summary-total__label > small {
  font-size: 0.78rem;
  font-weight: 500;
  color: var(--text-muted);
  line-height: 1.3;
}
.booking-recap .summary-total {
  align-items: center;
  gap: 0.75rem;
}
.booking-recap .summary-total .amt {
  flex: 0 0 auto;
  font-family: var(--font-body);
  font-weight: 800;
  font-variant-numeric: tabular-nums;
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
.summary-card .summary-total .summary-total__label > span {
  font-size: 0.85rem;
  font-weight: 600;
  color: var(--text-muted);
}
.summary-card .summary-total .amt {
  font-family: var(--font-body);
  font-size: 1.55rem;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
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
  min-height: 44px;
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
@media (max-width: 900px) {
  /* On phone, Step 1 and the sticky bar already show the live total; keep the bottom aside as a quiet WhatsApp help strip. */
  .summary-card {
    padding: 0.65rem 1.1rem;
    border-radius: 1rem;
  }
  .summary-card--no-mobile-help {
    display: none;
  }
  .summary-card__head,
  .summary-card .summary-row,
  .summary-card .summary-total,
  .summary-card .estimate-scope {
    display: none;
  }
  .summary-card__help {
    margin-top: 0;
    padding-top: 0;
    border-top: 0;
  }
}
@media (max-width: 620px) {
  .bk-head {
    padding-top: calc(78px + 0.75rem);
  }
  .bk-main {
    padding-top: 1.15rem;
  }
  .bk-form {
    gap: 1.25rem;
  }
  .bk-step {
    gap: 0.75rem;
  }
  .bk-step + .bk-step {
    padding-top: 1.1rem;
  }
  .bk-packages {
    gap: 0.55rem;
    margin-bottom: 0.7rem;
  }
  .bk-form .field .bk-package {
    padding: 0.65rem 0.85rem;
  }
  .summary-card {
    padding: 0.65rem 1rem;
  }
  .bk-closed {
    padding: 1.25rem 1rem;
  }
  .bk-closed__actions {
    flex-direction: column;
  }
  .bk-closed__actions .btn,
  .bk-closed__contact-link {
    width: 100%;
    justify-content: center;
  }
  .form-success {
    padding: 1.25rem 1rem;
  }
  .booking-recap {
    margin-top: 1rem;
    padding: 0.25rem 0 0;
    border-inline: 0;
    border-bottom: 0;
    border-radius: 0;
    background: transparent;
  }
  .booking-recap .summary-row {
    padding: 0.55rem 0;
  }
  .bk-fields {
    grid-template-columns: 1fr;
    gap: 0.85rem;
  }
  .bk-fields__wide {
    grid-column: auto;
  }
  .bk-review__actions {
    flex-direction: column;
  }
  .bk-review__actions .btn,
  .bk-account-gate__actions .btn {
    width: 100%;
  }
}
@media (max-width: 480px) {
  .booking-recap .summary-row--payment,
  .booking-recap .summary-row--phone {
    grid-template-columns: minmax(0, 1fr);
    gap: 0.15rem;
  }
  .booking-recap .summary-row--payment span:last-child,
  .booking-recap .summary-row--phone span:last-child {
    text-align: left;
    font-variant-numeric: tabular-nums;
  }
}
@media (pointer: coarse) {
  .bk-form textarea {
    resize: none;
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
</style>
