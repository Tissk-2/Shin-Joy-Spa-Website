<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import type { BookingAuthContext as BookingAuthContextData } from "@/types";

const props = defineProps<{
  bookingContext: BookingAuthContextData;
  step: "login" | "register" | "verify";
}>();

const { language, tr } = useLanguage();
const idrFormatter = new Intl.NumberFormat("id-ID");

const treatmentName = computed(() =>
  language.value === "id"
    ? (props.bookingContext.nameId ?? "")
    : (props.bookingContext.nameEn ?? ""),
);

const hasSchedule = computed(() =>
  Boolean(props.bookingContext.date && props.bookingContext.time),
);

const scheduleText = computed(() => {
  const { date, time } = props.bookingContext;
  if (!date && !time) return null;
  const parts: string[] = [];
  if (date) {
    const parsed = new Date(`${date}T00:00:00Z`);
    if (!Number.isNaN(parsed.getTime())) {
      parts.push(
        new Intl.DateTimeFormat(language.value === "id" ? "id-ID" : "en-GB", {
          timeZone: "UTC",
          weekday: "short",
          day: "numeric",
          month: "long",
          year: "numeric",
        }).format(parsed),
      );
    } else {
      parts.push(date);
    }
  }
  if (time) parts.push(`${time} WIB`);
  return parts.join(" · ");
});

const durationText = computed(() => {
  const minutes =
    props.bookingContext.totalDurationMinutes ??
    props.bookingContext.durationMinutes;
  if (!minutes) return null;
  const mode =
    props.bookingContext.mode === "double_therapist"
      ? tr("bookings.treatmentMode.double_therapist")
      : props.bookingContext.mode === "regular"
        ? tr("bookings.treatmentMode.regular")
        : null;
  const duration = `${minutes} ${tr("bookings.minutes")}`;
  return mode ? `${mode} · ${duration}` : duration;
});

const priceLabel = computed(() => {
  if (typeof props.bookingContext.totalPriceIdr === "number") {
    return props.bookingContext.pricingVerified
      ? tr("auth.booking.total")
      : tr("auth.booking.estimatedTotal");
  }
  return tr("auth.booking.startingPrice");
});

const formattedPrice = computed(() => {
  const amount =
    typeof props.bookingContext.totalPriceIdr === "number"
      ? props.bookingContext.totalPriceIdr
      : props.bookingContext.startingPriceIdr;
  if (typeof amount !== "number") return null;
  return `Rp ${idrFormatter.format(amount)}`;
});
</script>

<template>
  <section
    class="auth-booking-context"
    data-booking-auth-context
    :aria-label="tr('auth.booking.selection')"
  >
    <div class="auth-booking-context__head">
      <p class="auth-booking-context__eyebrow">
        {{ tr("auth.booking.selection") }}
      </p>
      <Link
        v-if="bookingContext.returnUrl && step !== 'verify'"
        :href="bookingContext.returnUrl"
        class="auth-booking-context__change"
        data-booking-auth-change
      >
        {{ tr("auth.booking.changeSelection") }}
      </Link>
    </div>
    <h2>{{ treatmentName }}</h2>
    <p v-if="durationText" class="auth-booking-context__meta">
      {{ durationText }}
    </p>
    <p
      v-if="scheduleText"
      class="auth-booking-context__schedule"
      data-booking-auth-schedule
    >
      <span>{{ tr("auth.booking.schedule") }}</span>
      <strong>{{ scheduleText }}</strong>
    </p>
    <p v-if="formattedPrice" class="auth-booking-context__price">
      <span>{{ priceLabel }}</span>
      <strong>{{ formattedPrice }}</strong>
    </p>

    <template v-if="hasSchedule">
      <p v-if="step === 'login'" class="auth-booking-context__steps">
        {{ tr("auth.booking.login.withSchedule") }}
      </p>
      <p v-else-if="step === 'register'" class="auth-booking-context__steps">
        {{ tr("auth.booking.register.withSchedule") }}
      </p>
      <p v-else class="auth-booking-context__steps">
        {{ tr("auth.booking.verify.withSchedule") }}
      </p>
    </template>
    <template v-else>
      <div v-if="step === 'login'" class="auth-booking-context__steps">
        <p>{{ tr("auth.booking.login.existing") }}</p>
        <p>{{ tr("auth.booking.login.new") }}</p>
      </div>
      <p v-else-if="step === 'register'" class="auth-booking-context__steps">
        {{ tr("auth.booking.register.next") }}
      </p>
      <p v-else class="auth-booking-context__steps">
        {{ tr("auth.booking.verify.next") }}
      </p>
    </template>
  </section>
</template>
