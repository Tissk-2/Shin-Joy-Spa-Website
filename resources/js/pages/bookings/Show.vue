<script setup lang="ts">
import { Head, Link, router } from "@inertiajs/vue3";
import {
  ArrowLeft,
  CalendarPlus,
  ChevronDown,
  ChevronUp,
  Clock,
  MapPin,
  Navigation,
} from "lucide-vue-next";
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from "vue";
import { useContactInformation } from "@/composables/useContactInformation";
import { useLanguage } from "@/composables/useLanguage";
import MainLayout from "@/layouts/MainLayout.vue";
import { downloadBookingCard } from "@/lib/bookingCard";
import { downloadBookingIcs } from "@/lib/calendar";
import { onUnexpectedVisitFailure } from "@/lib/inertiaMutationError";
import { bookingUrl } from "@/lib/serviceSelection";
import type {
  BookingChoiceData,
  BookingDetailData,
  BookingReviewExpectationData,
  BookingStatus,
  MidtransConfigData,
} from "@/types";

declare global {
  interface Window {
    snap?: {
      pay: (
        token: string,
        callbacks?: {
          onSuccess?: () => void;
          onPending?: () => void;
          onError?: () => void;
          onClose?: () => void;
        },
      ) => void;
    };
  }
}

const props = defineProps<{
  booking: BookingDetailData;
  justSubmitted?: boolean;
  reviewExpectation?: BookingReviewExpectationData | null;
  midtrans?: MidtransConfigData | null;
}>();

const { language, tr } = useLanguage();
const contactInformation = useContactInformation();
const downloading = ref(false);
const downloadError = ref(false);
const copied = ref(false);
const copyFailed = ref(false);

const dateLocale = computed(() =>
  language.value === "id" ? "id-ID" : "en-GB",
);

const localizedPackageName = computed(() =>
  language.value === "id"
    ? props.booking.package.nameId
    : props.booking.package.nameEn,
);

function formatDate(date: string): string {
  const [year, month, day] = date.split("-").map(Number);
  return new Intl.DateTimeFormat(dateLocale.value, {
    weekday: "long",
    day: "numeric",
    month: "long",
    year: "numeric",
  }).format(new Date(year, month - 1, day));
}

function timezoneLabel(timezone: string): string {
  return timezone === "Asia/Jakarta" ? "WIB" : timezone;
}

function formatPrice(amount: number): string {
  return `Rp ${amount.toLocaleString("id-ID")}`;
}

function formatDuration(minutes: number): string {
  return `${minutes} ${tr("bookings.minutes")}`;
}

function formatGuests(count: number): string {
  return tr(count === 1 ? "bookings.guestOne" : "bookings.guestMany", {
    count,
  });
}

function statusLabel(status: BookingStatus): string {
  return tr(`bookings.status.${status}`);
}

const statusNote = computed(() => {
  if (props.booking.status === "cancelled" && props.booking.expired)
    return tr("bookings.statusNote.expired");
  if (props.booking.status === "cancelled" && props.booking.slotFull)
    return tr("bookings.statusNote.slotFull");
  return ["pending", "confirmed", "cancelled"].includes(props.booking.status)
    ? tr(`bookings.statusNote.${props.booking.status}`)
    : null;
});
// Paying at the spa and changing the visit only make sense before it starts;
// staff may mark a finished visit done later.
const visitAhead = computed(() => {
  const { date, time, timezone } = props.booking.appointment;
  if (timezone !== "Asia/Jakarta") return true;
  return new Date(`${date}T${time}:00+07:00`).getTime() > Date.now();
});
const canStillChange = computed(
  () =>
    visitAhead.value &&
    ["pending", "awaiting_payment", "confirmed"].includes(props.booking.status),
);
const isPending = computed(() => props.booking.status === "pending");
const isCancelled = computed(() => props.booking.status === "cancelled");
const isConfirmedUpcoming = computed(
  () => props.booking.status === "confirmed" && visitAhead.value,
);
const hasExtension = computed(() => Boolean(props.booking.extension));
const showBaseSummaryRow = computed(
  () =>
    props.booking.base.durationMinutes !== props.booking.totalDurationMinutes ||
    props.booking.base.priceIdr !== props.booking.totalPriceIdr,
);
const whatsappContactUrl = computed(() => {
  const base = contactInformation.value.whatsappUrl;
  if (!base) return null;
  const message = tr("bookings.whatsappPrefill", {
    reference: props.booking.reference,
    packageName: localizedPackageName.value,
    date: formatDate(props.booking.appointment.date),
    time: `${props.booking.appointment.time} ${timezoneLabel(props.booking.appointment.timezone)}`,
  });
  return `${base}?text=${encodeURIComponent(message)}`;
});
const showVipBadge = computed(
  () =>
    props.booking.package.isVip && !/\bvip\b/i.test(localizedPackageName.value),
);
const showBookAgain = computed(
  () =>
    !isPending.value &&
    !isConfirmedUpcoming.value &&
    props.booking.status !== "awaiting_payment",
);
const hasNotes = computed(() => Boolean(props.booking.notes?.trim()));
const expectationText = computed(() => {
  const info = props.reviewExpectation;
  if (!info) return tr("bookings.expect.fallback");
  if (info.withinHours === true) {
    if (info.targetMinutes && info.hoursLabel) {
      return tr("bookings.expect.inHours", {
        minutes: info.targetMinutes,
        hours: info.hoursLabel,
      });
    }
    if (info.hoursLabel) {
      return tr("bookings.expect.inHoursNoTarget", { hours: info.hoursLabel });
    }
    return tr("bookings.expect.fallback");
  }
  if (info.withinHours === false && info.nextOpenLabel) {
    return tr("bookings.expect.outOfHours", { nextOpen: info.nextOpenLabel });
  }
  return tr("bookings.expect.fallback");
});
const channelText = computed(() => {
  const hasPhone = Boolean(props.booking.customer.phone?.trim());
  const emailsOn = props.reviewExpectation?.customerEmailsEnabled === true;
  if (hasPhone) {
    return tr(
      emailsOn ? "bookings.expect.channelWaEmail" : "bookings.expect.channelWa",
    );
  }
  return tr(
    emailsOn
      ? "bookings.expect.channelNoPhoneEmail"
      : "bookings.expect.channelNoPhone",
  );
});

// Pending requests poll every 60 seconds while the tab is visible.
const POLL_INTERVAL_MS = 60_000;
const checkingStatus = ref(false);
const pollError = ref(false);
const lastCheckedAt = ref(Date.now());
const lastCheckedTime = computed(() =>
  new Intl.DateTimeFormat("en-GB", {
    timeZone: "Asia/Jakarta",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  }).format(new Date(lastCheckedAt.value)),
);
let pollTimer: number | null = null;

function checkStatusNow(): void {
  if (checkingStatus.value || !isPending.value) return;
  checkingStatus.value = true;
  pollError.value = false;
  router.reload({
    only: ["booking", "reviewExpectation"],
    onSuccess: () => {
      lastCheckedAt.value = Date.now();
    },
    onError: () => {
      pollError.value = true;
    },
    ...onUnexpectedVisitFailure(() => {
      pollError.value = true;
      checkingStatus.value = false;
    }),
    onFinish: () => {
      checkingStatus.value = false;
    },
  });
}

function startPolling(): void {
  if (typeof window === "undefined" || pollTimer !== null) return;
  pollTimer = window.setInterval(() => {
    if (document.visibilityState === "visible") {
      checkStatusNow();
    }
  }, POLL_INTERVAL_MS);
}

function stopPolling(): void {
  if (pollTimer === null) return;
  window.clearInterval(pollTimer);
  pollTimer = null;
}

function handleVisibilityChange(): void {
  if (
    isPending.value &&
    document.visibilityState === "visible" &&
    Date.now() - lastCheckedAt.value >= POLL_INTERVAL_MS
  ) {
    checkStatusNow();
  }
}

watch(
  isPending,
  (pending) => {
    if (pending) startPolling();
    else stopPolling();
  },
  { immediate: true },
);

// Lazy-load the arrival map on confirmed upcoming visits so initial render stays light.
const mapLoaded = ref(false);
const mapContainer = ref<HTMLElement | null>(null);
const compactMap = ref(false);
const mapExpanded = ref(false);
let mapObserver: IntersectionObserver | null = null;
let mapMediaQuery: MediaQueryList | null = null;

const showMapFrame = computed(() => !compactMap.value || mapExpanded.value);

function setupMapObserver(): void {
  if (!isConfirmedUpcoming.value || compactMap.value || mapLoaded.value) return;
  const container = mapContainer.value;
  if (!container) return;
  if (typeof IntersectionObserver === "undefined") {
    mapLoaded.value = true;
    return;
  }
  mapObserver?.disconnect();
  mapObserver = new IntersectionObserver(
    (entries) => {
      if (!entries.some((entry) => entry.isIntersecting)) return;
      mapLoaded.value = true;
      mapObserver?.disconnect();
      mapObserver = null;
    },
    { rootMargin: "250px 0px" },
  );
  mapObserver.observe(container);
}

function handleMapViewportChange(event: MediaQueryListEvent): void {
  compactMap.value = event.matches;
  if (!event.matches) {
    setupMapObserver();
  }
}

function toggleCompactMap(): void {
  mapExpanded.value = !mapExpanded.value;
  if (mapExpanded.value) {
    mapLoaded.value = true;
  }
}

onMounted(() => {
  if (typeof document !== "undefined") {
    document.addEventListener("visibilitychange", handleVisibilityChange);
  }
  if (typeof window !== "undefined" && typeof window.matchMedia === "function") {
    mapMediaQuery = window.matchMedia("(max-width: 819px)");
    compactMap.value = mapMediaQuery.matches;
    mapMediaQuery.addEventListener?.("change", handleMapViewportChange);
  }
  setupMapObserver();
});

watch(isConfirmedUpcoming, (active) => {
  if (active) {
    void nextTick(setupMapObserver);
  } else {
    mapObserver?.disconnect();
    mapObserver = null;
  }
});

onUnmounted(() => {
  stopPolling();
  if (typeof document !== "undefined") {
    document.removeEventListener("visibilitychange", handleVisibilityChange);
  }
  mapMediaQuery?.removeEventListener?.("change", handleMapViewportChange);
  mapMediaQuery = null;
  mapObserver?.disconnect();
  mapObserver = null;
});

function addToCalendar(): void {
  downloadBookingIcs(
    props.booking,
    language.value,
    contactInformation.value.address,
  );
}
// Opens the booking form on the same treatment; the form checks it against
// today's menu and lets the customer change any part of it.
const bookAgainUrl = computed(() =>
  bookingUrl({
    service: props.booking.package.slug,
    mode: props.booking.treatmentMode,
    duration: props.booking.base.durationMinutes,
    extension: props.booking.extension?.choiceCode ?? "",
  }),
);

const payment = computed(() => props.booking.payment ?? null);
const showPaymentPanel = computed(() => {
  if (!payment.value) return false;
  return (
    props.booking.paymentPreference === "online" ||
    payment.value.refunds.length > 0 ||
    (payment.value.state !== "at_spa_unrecorded" &&
      payment.value.state !== "unknown")
  );
});
const paymentState = computed(() => payment.value?.state ?? null);
const paymentStateLabel = computed(() =>
  paymentState.value ? tr(`bookings.payment.state.${paymentState.value}`) : "",
);

function formatDateTime(value: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  const formatted = new Intl.DateTimeFormat(dateLocale.value, {
    timeZone: "Asia/Jakarta",
    day: "numeric",
    month: "long",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
    hourCycle: "h23",
  }).format(date);
  return `${formatted} WIB`;
}

const deadlineMs = computed(() => {
  const value = payment.value?.deadline;
  if (!value) return null;
  const parsed = new Date(value).getTime();
  return Number.isNaN(parsed) ? null : parsed;
});

const countdownNow = ref(Date.now());
let countdownTimer: number | null = null;
function startCountdown(): void {
  if (countdownTimer !== null) return;
  countdownTimer = window.setInterval(() => {
    countdownNow.value = Date.now();
  }, 1000);
}
function stopCountdown(): void {
  if (countdownTimer === null) return;
  window.clearInterval(countdownTimer);
  countdownTimer = null;
}
const showCountdown = computed(
  () =>
    props.booking.status === "awaiting_payment" &&
    payment.value?.state === "awaiting_customer" &&
    deadlineMs.value !== null &&
    deadlineMs.value > countdownNow.value,
);
watch(
  showCountdown,
  (visible) => {
    if (visible) startCountdown();
    else stopCountdown();
  },
  { immediate: true },
);
onUnmounted(stopCountdown);
const countdownText = computed(() => {
  const remaining = Math.max(0, (deadlineMs.value ?? 0) - countdownNow.value);
  const totalSeconds = Math.ceil(remaining / 1000);
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  return `${String(minutes).padStart(2, "0")}:${String(seconds).padStart(2, "0")}`;
});

const paymentNote = computed(() => {
  switch (paymentState.value) {
    case "pending_intent":
      return tr("bookings.payment.pendingNote");
    case "awaiting_customer":
      return tr("bookings.payment.awaitingNote");
    case "expired":
      return tr("bookings.payment.expiredNote");
    case "failed":
      return tr("bookings.payment.failedNote");
    case "paid":
      return tr("bookings.payment.paidNote");
    case "refund_requested":
    case "refund_due":
      return tr("bookings.payment.refundDueNote");
    case "refunded":
      return tr("bookings.payment.refundedNote");
    default:
      return null;
  }
});

function refundTriggerLabel(trigger: string): string {
  const key = `bookings.payment.refundTrigger.${trigger}`;
  const label = tr(key);
  return label === key ? trigger : label;
}
function refundStateLabel(state: string): string {
  return tr(`bookings.payment.refundState.${state}`);
}

const canPay = computed(
  () =>
    props.booking.status === "awaiting_payment" &&
    payment.value !== null &&
    ["pending_intent", "awaiting_customer", "failed"].includes(
      payment.value.state,
    ) &&
    deadlineMs.value !== null &&
    deadlineMs.value > Date.now(),
);
const payButtonLabel = computed(() =>
  payment.value?.snapToken
    ? tr("bookings.payment.payNow")
    : tr("bookings.payment.retryPayment"),
);
const payBusy = ref(false);
const payError = ref(false);

function xsrfToken(): string {
  const entry = document.cookie
    .split("; ")
    .find((item) => item.startsWith("XSRF-TOKEN="));
  return entry ? decodeURIComponent(entry.slice("XSRF-TOKEN=".length)) : "";
}

async function requestSnapToken(): Promise<string> {
  const token = xsrfToken();
  const response = await fetch(
    `/bookings/${props.booking.reference}/payment/retry`,
    {
      method: "POST",
      credentials: "same-origin",
      headers: {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
        ...(token ? { "X-XSRF-TOKEN": token } : {}),
      },
    },
  );
  if (!response.ok) throw new Error(`retry failed: ${response.status}`);
  const data = (await response.json()) as { snapToken?: unknown };
  if (typeof data.snapToken !== "string" || data.snapToken === "")
    throw new Error("missing snap token");
  return data.snapToken;
}

let snapLoading: Promise<void> | null = null;
function loadSnap(): Promise<void> {
  if (window.snap) return Promise.resolve();
  if (snapLoading) return snapLoading;
  const config = props.midtrans;
  if (!config) return Promise.reject(new Error("payments disabled"));

  snapLoading = new Promise<void>((resolve, reject) => {
    const script = document.createElement("script");
    script.src = config.snapScriptUrl;
    script.async = true;
    if (config.clientKey) script.dataset.clientKey = config.clientKey;
    script.addEventListener("load", () => resolve());
    script.addEventListener("error", () => {
      snapLoading = null;
      script.remove();
      reject(new Error("snap script failed"));
    });
    document.head.appendChild(script);
  });
  return snapLoading;
}

async function openSnap(token: string): Promise<void> {
  await loadSnap();
  if (!window.snap) throw new Error("snap unavailable");
  window.snap.pay(token, {
    onSuccess: () => router.reload(),
    onPending: () => router.reload(),
    onError: () => {
      payError.value = true;
    },
  });
}

async function pay(): Promise<void> {
  if (payBusy.value || !payment.value) return;
  payBusy.value = true;
  payError.value = false;
  try {
    const token = payment.value.snapToken ?? (await requestSnapToken());
    await openSnap(token);
  } catch {
    payError.value = true;
  } finally {
    payBusy.value = false;
  }
}

// An open checkout shows its QR once on arrival; pressing pay reuses its token.
const autoLaunchAttempted = ref(false);
onMounted(() => {
  if (autoLaunchAttempted.value) return;
  if (props.booking.status !== "awaiting_payment") return;
  if (payment.value?.state !== "awaiting_customer") return;
  if (!payment.value.snapToken) return;
  autoLaunchAttempted.value = true;
  void openSnap(payment.value.snapToken).catch(() => {
    payError.value = true;
  });
});

const canSelfCancel = computed(
  () => props.booking.selfCancel?.allowed === true,
);
const cutoffHours = computed(
  () => props.booking.selfCancel?.cutoffHours ?? null,
);
const cancelDialogOpen = ref(false);
const cancelProcessing = ref(false);
const cancelError = ref(false);
const cancelConfirmButton = ref<HTMLButtonElement | null>(null);
const cancelBody = computed(() =>
  ["paid", "refund_due", "refund_requested", "refunded"].includes(
    paymentState.value ?? "",
  )
    ? tr("bookings.cancel.bodyPaid")
    : tr("bookings.cancel.bodyUnpaid"),
);

async function openCancelDialog(): Promise<void> {
  cancelError.value = false;
  cancelDialogOpen.value = true;
  await nextTick();
  cancelConfirmButton.value?.focus();
}

function closeCancelDialog(): void {
  if (cancelProcessing.value) return;
  cancelDialogOpen.value = false;
}

function submitCancel(): void {
  if (cancelProcessing.value) return;
  cancelProcessing.value = true;
  cancelError.value = false;
  router.post(
    `/bookings/${props.booking.reference}/cancel`,
    {},
    {
      preserveScroll: true,
      onSuccess: () => {
        cancelDialogOpen.value = false;
      },
      onError: () => {
        cancelError.value = true;
      },
      ...onUnexpectedVisitFailure(() => {
        cancelError.value = true;
        cancelProcessing.value = false;
      }),
      onFinish: () => {
        cancelProcessing.value = false;
      },
    },
  );
}

function modeLabel(): string {
  return tr(`bookings.treatmentMode.${props.booking.treatmentMode}`);
}

// The choice code is an internal catalogue key; guests see duration and price.
function choiceMeta(choice: BookingChoiceData): string {
  return `${formatDuration(choice.durationMinutes)} · ${formatPrice(choice.priceIdr)}`;
}

async function copyReference(): Promise<void> {
  copyFailed.value = false;
  try {
    if (!navigator.clipboard?.writeText) {
      throw new Error("clipboard unavailable");
    }
    await navigator.clipboard.writeText(props.booking.reference);
    copied.value = true;
    window.setTimeout(() => (copied.value = false), 2000);
  } catch {
    copied.value = false;
    copyFailed.value = true;
  }
}

async function downloadCard(): Promise<void> {
  if (downloading.value) return;

  downloading.value = true;
  downloadError.value = false;

  try {
    await downloadBookingCard(
      props.booking,
      language.value,
      contactInformation.value,
    );
  } catch {
    downloadError.value = true;
  } finally {
    downloading.value = false;
  }
}
</script>

<template>
  <Head :title="`${props.booking.reference} · Shin Joy Spa Malang`" />

  <MainLayout>
    <section class="page-hero booking-page-hero">
      <div class="container">
        <Link class="booking-back" href="/bookings">
          <ArrowLeft aria-hidden="true" />{{ tr("bookings.title") }}
        </Link>

        <div class="booking-detail-title">
          <div>
            <h1>{{ localizedPackageName }}</h1>
            <p class="booking-detail-title__when">
              <span class="booking-detail-title__date">{{
                formatDate(props.booking.appointment.date)
              }}</span
              >{{ " "
              }}<span class="booking-detail-title__sep" aria-hidden="true"
                >·</span
              >{{ " "
              }}<span class="booking-detail-title__time"
                >{{ props.booking.appointment.time }}
                {{ timezoneLabel(props.booking.appointment.timezone) }}</span
              >
            </p>
            <p class="booking-reference">
              <span>{{ tr("bookings.reference") }}</span>
              <span class="booking-reference__code" data-booking-reference>{{
                props.booking.reference
              }}</span>
              <button
                type="button"
                class="booking-reference__copy"
                data-booking-copy-reference
                :aria-label="
                  tr('bookings.copyReferenceLabel', {
                    reference: props.booking.reference,
                  })
                "
                @click="copyReference"
              >
                {{ copied ? tr("bookings.copied") : tr("bookings.copy") }}
              </button>
              <span v-if="copied" class="sr-only" role="status">{{
                tr("bookings.copied")
              }}</span>
            </p>
            <p v-if="copyFailed" class="err" role="status" data-copy-error>
              {{ tr("bookings.copyFailed") }}
            </p>
          </div>
          <span
            class="booking-status"
            :class="`booking-status--${props.booking.status}`"
            >{{ statusLabel(props.booking.status) }}</span
          >
        </div>
      </div>
    </section>

    <section class="section booking-detail-section">
      <div class="container booking-detail">
        <article
          v-if="isPending"
          class="booking-pending-banner"
          data-booking-pending-banner
          :data-booking-just-submitted="justSubmitted ? '' : undefined"
        >
          <div class="booking-pending-banner__head">
            <Clock class="booking-pending-banner__icon" aria-hidden="true" />
            <h2>
              {{
                justSubmitted
                  ? tr("bookings.sentTitle")
                  : tr("bookings.pendingTitle")
              }}
            </h2>
          </div>

          <ol
            class="booking-steps"
            :aria-label="tr('bookings.stepsLabel')"
            data-booking-steps
          >
            <li class="booking-step booking-step--done">
              <span class="booking-step__dot" aria-hidden="true"></span>
              <span>{{ tr("bookings.step.sent") }}</span>
            </li>
            <li class="booking-step booking-step--current" aria-current="step">
              <span class="booking-step__dot" aria-hidden="true"></span>
              <span>{{ tr("bookings.step.review") }}</span>
            </li>
            <li class="booking-step booking-step--upcoming">
              <span class="booking-step__dot" aria-hidden="true"></span>
              <span>{{ tr("bookings.step.confirmed") }}</span>
            </li>
          </ol>

          <p class="booking-pending-banner__expect" data-booking-expectation>
            {{ expectationText }}
          </p>
          <p class="booking-pending-banner__channel" data-booking-channel-note>
            {{ channelText }}
          </p>
          <p
            v-if="statusNote"
            class="booking-status-note booking-status-note--quiet"
            data-booking-status-note
          >
            {{ statusNote }}
          </p>

          <div class="booking-poll">
            <span>
              {{ tr("bookings.poll.auto") }}
              {{ tr("bookings.poll.checkedAt", { time: lastCheckedTime }) }}
            </span>
            <button
              type="button"
              class="booking-poll__button"
              data-booking-check-now
              :disabled="checkingStatus"
              @click="checkStatusNow"
            >
              {{
                checkingStatus
                  ? tr("bookings.poll.checking")
                  : tr("bookings.poll.checkNow")
              }}
            </button>
          </div>
          <p
            v-if="pollError"
            class="err"
            role="status"
            aria-live="polite"
            data-booking-poll-error
          >
            {{ tr("bookings.poll.error") }}
          </p>
        </article>

        <article
          v-else-if="isConfirmedUpcoming"
          class="booking-arrival"
          data-booking-arrival
        >
          <div class="booking-arrival__body">
            <p class="booking-arrival__eyebrow">
              {{ tr("bookings.arrival.eyebrow") }}
            </p>
            <h2>{{ tr("bookings.arrival.title") }}</h2>
            <p class="booking-arrival__meta">
              <span>{{
                formatDuration(props.booking.totalDurationMinutes)
              }}</span
              ><template v-if="props.booking.room"
                ><span aria-hidden="true">·</span
                ><span data-booking-room
                  >{{ tr("bookings.room") }}: {{ props.booking.room }}</span
                ></template
              ><span class="booking-arrival__price"
                >{{ formatPrice(props.booking.totalPriceIdr)
                }}<template v-if="props.booking.paymentPreference === 'at_spa'">
                  · {{ tr("bookings.payment.atSpaShort") }}</template
                ></span
              >
            </p>
            <p class="booking-arrival__hint">
              {{ tr("bookings.arrival.hint") }}
            </p>
            <p
              v-if="statusNote"
              class="booking-status-note booking-status-note--quiet"
              data-booking-status-note
            >
              {{ statusNote }}
            </p>
            <address class="booking-arrival__address">
              <strong>{{ tr("bookings.arrival.addressLabel") }}</strong>
              <span>{{ contactInformation.address }}</span>
            </address>
            <div class="booking-arrival__actions">
              <a
                class="btn btn--primary"
                :href="contactInformation.directionsUrl"
                target="_blank"
                rel="noopener noreferrer"
                data-booking-directions
              >
                <Navigation aria-hidden="true" />
                <span>{{ tr("bookings.arrival.directions") }}</span>
                <span class="sr-only">{{ tr("bookings.newTab") }}</span>
              </a>
              <button
                type="button"
                class="btn btn--ghost"
                data-booking-calendar
                @click="addToCalendar"
              >
                <CalendarPlus aria-hidden="true" />
                <span>{{ tr("bookings.arrival.addCalendar") }}</span>
              </button>
            </div>
          </div>
          <div ref="mapContainer" class="booking-arrival__map">
            <button
              v-if="compactMap"
              type="button"
              class="booking-arrival__map-toggle"
              data-booking-map-toggle
              :aria-expanded="mapExpanded"
              aria-controls="booking-arrival-map"
              @click="toggleCompactMap"
            >
              <span class="booking-arrival__map-toggle-label">
                <MapPin
                  class="booking-arrival__map-toggle-icon"
                  aria-hidden="true"
                />
                <span>{{
                  mapExpanded ? tr("loc.hideMap") : tr("loc.showMap")
                }}</span>
              </span>
              <ChevronUp
                v-if="mapExpanded"
                class="booking-arrival__map-toggle-chevron"
                aria-hidden="true"
              />
              <ChevronDown
                v-else
                class="booking-arrival__map-toggle-chevron"
                aria-hidden="true"
              />
            </button>
            <div
              v-if="showMapFrame"
              id="booking-arrival-map"
              class="booking-arrival__map-frame"
            >
              <div
                class="booking-arrival__map-placeholder"
                :class="{
                  'booking-arrival__map-placeholder--underlay': mapLoaded,
                }"
                aria-hidden="true"
              >
                <MapPin aria-hidden="true" />
                <p>{{ contactInformation.address }}</p>
              </div>
              <iframe
                v-if="mapLoaded"
                :title="tr('loc.title')"
                :src="contactInformation.mapEmbedUrl"
                loading="lazy"
                referrerpolicy="no-referrer-when-downgrade"
              ></iframe>
            </div>
          </div>
        </article>

        <article
          v-else-if="isCancelled"
          class="booking-cancelled-banner"
          data-booking-cancelled-banner
        >
          <p
            v-if="statusNote"
            class="booking-status-note"
            data-booking-status-note
          >
            {{ statusNote }}
          </p>
          <p
            v-if="props.booking.cancellationReason"
            class="booking-cancel-reason"
            data-booking-cancel-reason
          >
            <span>{{ tr("bookings.cancelReason") }}</span>
            {{ props.booking.cancellationReason }}
          </p>
          <Link
            class="btn btn--primary booking-cancelled-banner__cta"
            :href="bookAgainUrl"
            data-booking-again
            >{{ tr("bookings.bookAgain") }}</Link
          >
        </article>

        <p
          v-else-if="statusNote"
          class="booking-status-note"
          data-booking-status-note
        >
          {{ statusNote }}
        </p>
        <p
          v-if="!isCancelled && props.booking.cancellationReason"
          class="booking-cancel-reason"
          data-booking-cancel-reason
        >
          <span>{{ tr("bookings.cancelReason") }}</span>
          {{ props.booking.cancellationReason }}
        </p>

        <div class="booking-detail-grid">
          <article
            class="booking-panel booking-total-panel booking-receipt"
            :class="{ 'booking-total-panel--merged': !hasExtension }"
            data-booking-receipt
          >
            <div class="booking-receipt__head">
              <h2>{{ tr("bookings.treatmentBreakdown") }}</h2>
              <p class="booking-receipt__pkg">
                {{ localizedPackageName }}
                <span v-if="showVipBadge" class="booking-vip">{{
                  tr("bookings.vip")
                }}</span>
              </p>
            </div>

            <dl class="booking-receipt__rows">
              <div>
                <dt>{{ tr("bookings.guests") }}</dt>
                <dd>{{ formatGuests(props.booking.guests) }}</dd>
              </div>
              <div>
                <dt>{{ tr("bookings.treatmentType") }}</dt>
                <dd>{{ modeLabel() }}</dd>
              </div>
              <div
                v-if="props.booking.room && !isConfirmedUpcoming"
                data-booking-room
              >
                <dt>{{ tr("bookings.room") }}</dt>
                <dd>{{ props.booking.room }}</dd>
              </div>
              <div v-if="hasExtension || showBaseSummaryRow">
                <dt>{{ tr("bookings.baseTreatment") }}</dt>
                <dd>{{ choiceMeta(props.booking.base) }}</dd>
              </div>
              <div>
                <dt>{{ tr("bookings.extension") }}</dt>
                <dd v-if="props.booking.extension">
                  {{ choiceMeta(props.booking.extension) }}
                </dd>
                <dd v-else>{{ tr("bookings.noExtension") }}</dd>
              </div>
              <div>
                <dt>{{ tr("bookings.totalDuration") }}</dt>
                <dd>
                  {{ formatDuration(props.booking.totalDurationMinutes) }}
                </dd>
              </div>
            </dl>

            <div class="booking-receipt__total">
              <span class="booking-receipt__total-label">{{
                tr("bookings.totalPrice")
              }}</span>
              <span class="booking-receipt__total-amt">{{
                formatPrice(props.booking.totalPriceIdr)
              }}</span>
            </div>

            <div class="booking-receipt__notes">
              <p
                v-if="props.booking.pricingVerified"
                class="booking-total-note"
                data-booking-price-fixed
              >
                {{ tr("bookings.priceFixed") }}
              </p>
              <p v-else class="booking-total-note" data-booking-price-estimate>
                {{ tr("bookings.priceEstimate") }}
              </p>
              <p
                v-if="
                  canStillChange && props.booking.paymentPreference === 'at_spa'
                "
                class="booking-total-note"
                data-booking-pay-at-spa
              >
                {{ tr("bookings.payAtSpa") }}
              </p>
            </div>
          </article>

          <article
            v-if="showPaymentPanel && payment"
            class="booking-panel booking-payment-panel"
            data-booking-payment
          >
            <div class="booking-panel__header">
              <h2>{{ tr("bookings.payment.title") }}</h2>
              <span
                class="payment-state"
                :class="`payment-state--${payment.state}`"
                >{{ paymentStateLabel }}</span
              >
            </div>
            <dl class="booking-breakdown-list">
              <div v-if="showCountdown" class="payment-countdown">
                <dt>{{ tr("bookings.payment.countdown") }}</dt>
                <dd>
                  <span data-payment-countdown>{{ countdownText }}</span>
                </dd>
              </div>
              <div
                v-else-if="
                  payment.deadline &&
                  props.booking.status === 'awaiting_payment'
                "
              >
                <dt>{{ tr("bookings.payment.deadline") }}</dt>
                <dd>{{ formatDateTime(payment.deadline) }}</dd>
              </div>
              <div v-if="payment.paymentChannel">
                <dt>{{ tr("bookings.payment.channel") }}</dt>
                <dd class="payment-channel">
                  {{ payment.paymentChannel.toUpperCase() }}
                </dd>
              </div>
              <div v-if="payment.providerOrderId">
                <dt>{{ tr("bookings.payment.orderId") }}</dt>
                <dd class="payment-order-id">
                  {{ payment.providerOrderId }}
                </dd>
              </div>
              <div v-if="payment.paidAt">
                <dt>{{ tr("bookings.payment.paidAt") }}</dt>
                <dd>{{ formatDateTime(payment.paidAt) }}</dd>
              </div>
            </dl>
            <p
              v-if="paymentNote"
              class="booking-total-note"
              data-booking-payment-note
            >
              {{ paymentNote }}
            </p>
            <p v-if="payError" class="err" role="alert">
              {{ tr("bookings.payment.startError") }}
            </p>
            <div v-if="canPay || canSelfCancel" class="booking-payment-actions">
              <button
                v-if="canPay"
                type="button"
                class="btn btn--primary"
                :disabled="payBusy"
                @click="pay"
              >
                {{ payButtonLabel }}
              </button>
              <button
                v-if="canSelfCancel"
                type="button"
                class="btn btn--ghost"
                @click="openCancelDialog"
              >
                {{ tr("bookings.cancel.action") }}
              </button>
            </div>
            <div v-if="payment.refunds.length" class="payment-refunds">
              <h3>{{ tr("bookings.payment.refunds") }}</h3>
              <ul role="list">
                <li v-for="refund in payment.refunds" :key="refund.id">
                  <span class="payment-refund-trigger">{{
                    refundTriggerLabel(refund.trigger)
                  }}</span>
                  <span class="payment-refund-amount">{{
                    formatPrice(refund.amountIdr)
                  }}</span>
                  <span class="payment-refund-state">{{
                    refundStateLabel(refund.state)
                  }}</span>
                  <span v-if="refund.staffNote" class="payment-refund-note">{{
                    refund.staffNote
                  }}</span>
                </li>
              </ul>
            </div>
          </article>

          <article
            v-if="hasNotes"
            class="booking-panel booking-notes-panel"
            data-booking-notes
          >
            <h2>{{ tr("bookings.notes") }}</h2>
            <p>{{ props.booking.notes }}</p>
          </article>

          <details
            class="booking-panel booking-disclosure"
            data-booking-guest-details
          >
            <summary class="booking-disclosure__summary">
              <span class="booking-disclosure__title">{{
                tr("bookings.customerSnapshot")
              }}</span>
              <span class="booking-disclosure__preview">{{
                props.booking.customer.name
              }}</span>
            </summary>
            <dl class="booking-receipt__rows booking-receipt__rows--guest">
              <div>
                <dt>{{ tr("bookings.customerName") }}</dt>
                <dd>{{ props.booking.customer.name }}</dd>
              </div>
              <div class="booking-receipt__row--stack">
                <dt>{{ tr("bookings.customerEmail") }}</dt>
                <dd>{{ props.booking.customer.email }}</dd>
              </div>
              <div class="booking-receipt__row--stack">
                <dt>{{ tr("bookings.customerPhone") }}</dt>
                <dd>
                  {{ props.booking.customer.phone || tr("bookings.noPhone") }}
                </dd>
              </div>
            </dl>
          </details>

          <article
            v-if="canStillChange"
            class="booking-panel booking-changes-panel"
            data-booking-changes
          >
            <h2>{{ tr("bookings.changesTitle") }}</h2>
            <p>{{ tr("bookings.changesBody") }}</p>
            <p
              v-if="
                props.booking.paymentPreference === 'online' &&
                cutoffHours !== null
              "
              data-booking-cancel-cutoff
            >
              {{ tr("bookings.cancel.cutoff", { hours: cutoffHours }) }}
            </p>
            <p
              v-if="
                props.booking.paymentPreference === 'online' &&
                props.booking.status === 'confirmed' &&
                !canSelfCancel
              "
              data-booking-cancel-closed
            >
              {{ tr("bookings.cancel.tooLate") }}
            </p>
            <div class="booking-changes-panel__actions">
              <a
                v-if="whatsappContactUrl"
                :href="whatsappContactUrl"
                class="btn btn--ghost booking-changes-panel__contact"
                target="_blank"
                rel="noopener noreferrer"
                data-booking-contact
                >{{ tr("bookings.contactSpa") }}
                <span class="sr-only">{{ tr("bookings.newTab") }}</span></a
              >
              <a
                v-else
                class="btn btn--ghost booking-changes-panel__contact"
                :href="'tel:' + contactInformation.phone.replace(/[^+\d]/g, '')"
                >{{ contactInformation.phone }}</a
              >
              <Link
                class="btn btn--ghost"
                :href="bookAgainUrl"
                data-booking-new-request
                >{{ tr("bookings.newBooking") }}</Link
              >
            </div>
          </article>
        </div>

        <div class="booking-actions">
          <Link
            v-if="showBookAgain && !isCancelled"
            class="btn btn--primary"
            :href="bookAgainUrl"
            data-booking-again
            >{{ tr("bookings.bookAgain") }}</Link
          >
          <button
            type="button"
            class="btn btn--ghost"
            data-testid="download-booking-card"
            :disabled="downloading"
            @click="downloadCard"
          >
            {{ tr("bookings.downloadCard") }}
          </button>
          <Link class="booking-actions__back" href="/bookings">{{
            tr("bookings.backToBookings")
          }}</Link>
        </div>
        <p v-if="downloadError" class="booking-download-error" role="alert">
          {{ tr("bookings.downloadError") }}
        </p>

        <div v-if="cancelDialogOpen" class="booking-dialog">
          <div
            class="booking-dialog__backdrop"
            aria-hidden="true"
            @click="closeCancelDialog"
          ></div>
          <div
            class="booking-dialog__panel"
            role="alertdialog"
            aria-modal="true"
            aria-labelledby="booking-cancel-title"
            aria-describedby="booking-cancel-body"
            tabindex="-1"
            @keydown.esc.prevent="closeCancelDialog"
          >
            <h2 id="booking-cancel-title">{{ tr("bookings.cancel.title") }}</h2>
            <p id="booking-cancel-body">{{ cancelBody }}</p>
            <p v-if="cancelError" class="err" role="alert">
              {{ tr("bookings.cancel.error") }}
            </p>
            <form
              class="booking-dialog__actions"
              @submit.prevent="submitCancel"
            >
              <button
                ref="cancelConfirmButton"
                type="submit"
                class="btn btn--primary"
                :disabled="cancelProcessing"
              >
                {{
                  cancelProcessing
                    ? tr("bookings.cancel.pending")
                    : tr("bookings.cancel.confirm")
                }}
              </button>
              <button
                type="button"
                class="btn btn--ghost"
                :disabled="cancelProcessing"
                @click="closeCancelDialog"
              >
                {{ tr("bookings.cancel.keep") }}
              </button>
            </form>
          </div>
        </div>
      </div>
    </section>
  </MainLayout>
</template>
