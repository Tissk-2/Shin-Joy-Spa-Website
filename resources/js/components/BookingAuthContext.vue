<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import type { BookingAuthContext as BookingAuthContextData } from "@/types";

const props = defineProps<{
  bookingContext: BookingAuthContextData;
  step: "login" | "register" | "verify" | "forgot";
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

const scheduleDateText = computed(() => {
  const { date } = props.bookingContext;
  if (!date) return null;
  const parsed = new Date(`${date}T00:00:00Z`);
  if (!Number.isNaN(parsed.getTime())) {
    return new Intl.DateTimeFormat(
      language.value === "id" ? "id-ID" : "en-GB",
      {
        timeZone: "UTC",
        weekday: "short",
        day: "numeric",
        month: "short",
        year: "numeric",
      },
    ).format(parsed);
  }
  return date;
});

const scheduleTimeText = computed(() =>
  props.bookingContext.time ? `${props.bookingContext.time} WIB` : null,
);

const modeText = computed(() =>
  props.bookingContext.mode === "double_therapist"
    ? tr("bookings.treatmentMode.double_therapist")
    : props.bookingContext.mode === "regular"
      ? tr("bookings.treatmentMode.regular")
      : null,
);

const minutesText = computed(() => {
  const minutes =
    props.bookingContext.totalDurationMinutes ??
    props.bookingContext.durationMinutes;
  return minutes ? `${minutes} ${tr("bookings.minutes")}` : null;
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
      <div class="auth-booking-context__title">
        <h2>{{ treatmentName }}</h2>
        <p v-if="modeText || minutesText" class="auth-booking-context__meta">
          <span v-if="modeText">{{ modeText }}</span
          ><span v-if="modeText && minutesText" aria-hidden="true">·</span
          ><span v-if="minutesText">{{ minutesText }}</span>
        </p>
      </div>
      <Link
        v-if="bookingContext.returnUrl"
        :href="bookingContext.returnUrl"
        class="auth-booking-context__change"
        :aria-label="tr('auth.booking.changeSelection')"
        data-booking-auth-change
      >
        {{ tr("auth.booking.changeShort") }}
      </Link>
    </div>
    <div
      v-if="scheduleDateText || scheduleTimeText || formattedPrice"
      class="auth-booking-context__facts"
    >
      <p
        v-if="scheduleDateText || scheduleTimeText"
        class="auth-booking-context__schedule"
        data-booking-auth-schedule
      >
        <span class="sr-only">{{ tr("auth.booking.schedule") }}</span>
        <strong v-if="scheduleDateText">{{ scheduleDateText }}</strong
        ><template v-if="scheduleDateText && scheduleTimeText"
          >{{ " " }}<span aria-hidden="true">·</span>{{ " " }}</template
        ><strong v-if="scheduleTimeText">{{ scheduleTimeText }}</strong>
      </p>
      <p v-if="formattedPrice" class="auth-booking-context__price">
        <span>{{ priceLabel }}</span
        >{{ " " }}<strong>{{ formattedPrice }}</strong>
      </p>
    </div>

    <template v-if="!hasSchedule">
      <div v-if="step === 'login'" class="auth-booking-context__steps">
        <p>{{ tr("auth.booking.login.existing") }}</p>
        <p>{{ tr("auth.booking.login.new") }}</p>
      </div>
      <p v-else-if="step === 'register'" class="auth-booking-context__steps">
        {{ tr("auth.booking.register.next") }}
      </p>
      <p v-else-if="step === 'forgot'" class="auth-booking-context__steps">
        {{ tr("auth.booking.forgot.next") }}
      </p>
      <p v-else class="auth-booking-context__steps">
        {{ tr("auth.booking.verify.next") }}
      </p>
    </template>
  </section>
</template>
