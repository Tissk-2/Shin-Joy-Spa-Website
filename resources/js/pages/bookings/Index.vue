<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { ChevronRight } from "lucide-vue-next";
import { computed } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import MainLayout from "@/layouts/MainLayout.vue";
import type { BookingSummaryData, BookingStatus } from "@/types";

const props = defineProps<{
  upcoming: BookingSummaryData[];
  past: BookingSummaryData[];
}>();

const { language, tr } = useLanguage();

const dateLocale = computed(() =>
  language.value === "id" ? "id-ID" : "en-GB",
);

const hasAnyBookings = computed(
  () => props.upcoming.length > 0 || props.past.length > 0,
);
const groups = computed(() => [
  {
    key: "upcoming",
    id: "upcoming-bookings-title",
    heading: tr("bookings.upcomingHeading", { count: props.upcoming.length }),
    bookings: props.upcoming,
    empty: tr("bookings.emptyUpcoming"),
  },
  {
    key: "past",
    id: "past-bookings-title",
    heading: tr("bookings.pastHeading", { count: props.past.length }),
    bookings: props.past,
    empty: tr("bookings.emptyPast"),
  },
]);

function packageName(booking: BookingSummaryData): string {
  return language.value === "id"
    ? booking.package.nameId
    : booking.package.nameEn;
}

function showVipBadge(booking: BookingSummaryData): boolean {
  return booking.package.isVip && !/\bvip\b/i.test(packageName(booking));
}

// The day leads each row, so it carries the weekday as well.
function formatDate(date: string): string {
  const [year, month, day] = date.split("-").map(Number);
  return new Intl.DateTimeFormat(dateLocale.value, {
    weekday: "short",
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

function modeLabel(booking: BookingSummaryData): string {
  return tr(`bookings.treatmentMode.${booking.treatmentMode}`);
}

const refundBadgeStates = new Set([
  "refund_due",
  "refund_requested",
  "refunded",
]);
function paymentBadge(booking: BookingSummaryData): string | null {
  const state = booking.paymentState;
  if (!state || !refundBadgeStates.has(state)) return null;
  return tr(`bookings.payment.state.${state}`);
}
</script>

<template>
  <Head :title="`${tr('bookings.title')} · Shin Joy Spa Malang`" />

  <MainLayout>
    <section class="page-hero booking-page-hero">
      <div class="container">
        <nav class="breadcrumb" :aria-label="tr('nav.breadcrumb')">
          <Link class="ulink" href="/">{{ tr("nav.home") }}</Link>
          <span aria-hidden="true">›</span>
          <span>{{ tr("bookings.title") }}</span>
        </nav>
        <div class="booking-page-hero__row">
          <div>
            <h1>{{ tr("bookings.title") }}</h1>
            <p class="lead">{{ tr("bookings.sub") }}</p>
          </div>
          <Link
            v-if="hasAnyBookings"
            class="btn btn--primary booking-page-hero__cta"
            href="/booking"
            data-bookings-new
            >{{ tr("bookings.reserveTreatment") }}</Link
          >
        </div>
      </div>
    </section>

    <section class="section booking-ledger-section">
      <div class="container booking-ledger">
        <div
          v-if="!hasAnyBookings"
          class="booking-empty booking-empty--all"
          data-bookings-empty-all
        >
          <p>{{ tr("bookings.emptyAll") }}</p>
          <Link class="btn btn--primary" href="/booking">{{
            tr("bookings.reserveTreatment")
          }}</Link>
        </div>

        <section
          v-for="group in groups"
          v-else
          :key="group.id"
          class="booking-ledger__group"
          :aria-labelledby="group.id"
        >
          <div class="booking-ledger__heading">
            <h2 :id="group.id">{{ group.heading }}</h2>
          </div>

          <ul v-if="group.bookings.length" class="booking-list" role="list">
            <li
              v-for="booking in group.bookings"
              :key="booking.reference"
              class="booking-row"
            >
              <Link
                class="booking-row__link"
                :href="`/bookings/${booking.reference}`"
              >
                <span class="booking-row__date">
                  <span>{{ formatDate(booking.appointment.date) }}</span>
                  <span
                    >{{ booking.appointment.time }}
                    {{ timezoneLabel(booking.appointment.timezone) }}</span
                  >
                </span>
                <span class="booking-row__main">
                  <span class="booking-row__package">
                    {{ packageName(booking) }}
                    <span v-if="showVipBadge(booking)" class="booking-vip">{{
                      tr("bookings.vip")
                    }}</span>
                  </span>
                  <span class="booking-row__meta">
                    <span>{{ modeLabel(booking) }}</span
                    ><span aria-hidden="true">·</span
                    ><span>{{ formatGuests(booking.guests) }}</span
                    ><span aria-hidden="true">·</span
                    ><span>{{
                      formatDuration(booking.totalDurationMinutes)
                    }}</span>
                  </span>
                  <span class="booking-row__reference">{{
                    booking.reference
                  }}</span>
                </span>
                <span class="booking-row__total">
                  <span
                    class="booking-status"
                    :class="`booking-status--${booking.status}`"
                    >{{ statusLabel(booking.status) }}</span
                  >
                  <span
                    v-if="paymentBadge(booking)"
                    class="booking-payment-badge"
                    :class="`booking-payment-badge--${booking.paymentState}`"
                    >{{ paymentBadge(booking) }}</span
                  >
                  <strong>{{ formatPrice(booking.totalPriceIdr) }}</strong>
                </span>
                <ChevronRight class="booking-row__chevron" aria-hidden="true" />
              </Link>
            </li>
          </ul>

          <div v-else class="booking-empty">
            <p>{{ group.empty }}</p>
            <Link
              v-if="group.key === 'upcoming'"
              class="btn btn--primary"
              href="/booking"
              >{{ tr("bookings.reserveTreatment") }}</Link
            >
          </div>
        </section>
      </div>
    </section>
  </MainLayout>
</template>
