<script setup lang="ts">
import { Head, Link, useForm } from "@inertiajs/vue3";
import { computed, nextTick, onMounted, ref } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import AuthLayout from "@/layouts/AuthLayout.vue";
import {
  onUnexpectedVisitFailure,
  type MutationFailureKind,
} from "@/lib/inertiaMutationError";
import type { BookingAuthContext } from "@/types";

const props = defineProps<{
  status?: string;
  bookingContext?: BookingAuthContext | null;
}>();

const { tr } = useLanguage();
const emailInput = ref<HTMLInputElement | null>(null);
function focusField(el: HTMLElement | null): void {
  if (!el) return;
  const reduced =
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  el.scrollIntoView?.({
    behavior: reduced ? "auto" : "smooth",
    block: "center",
  });
  el.focus();
}
onMounted(() => {
  if (
    !props.bookingContext?.hasBookingIntent &&
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(pointer: fine)").matches
  ) {
    emailInput.value?.focus({ preventScroll: true });
  }
});
const form = useForm({
  email: "",
});
const emailClientError = ref("");
const submitFailureKind = ref<MutationFailureKind | null>(null);
const emailError = computed(
  () => emailClientError.value || form.errors.email || "",
);
function clearEmailError(): void {
  emailClientError.value = "";
  submitFailureKind.value = null;
  form.clearErrors?.("email");
}
const pageTitle = computed(
  () => `${tr("auth.forgot.title")} · ${tr("auth.brand")}`,
);

function submit(): void {
  const email = form.email.trim();
  emailClientError.value = !email
    ? tr("auth.error.required")
    : /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
      ? ""
      : tr("auth.error.email");
  if (emailClientError.value) {
    focusField(emailInput.value);
    return;
  }

  submitFailureKind.value = null;
  form
    .transform((data) => ({ ...data, email: data.email.trim() }))
    .post("/forgot-password", {
      onError: () => {
        void nextTick(() => focusField(emailInput.value));
      },
      ...onUnexpectedVisitFailure((kind) => {
        submitFailureKind.value = kind;
      }),
    });
}
</script>

<template>
  <Head :title="pageTitle" />

  <AuthLayout
    :title="tr('auth.forgot.title')"
    :description="tr('auth.forgot.sub')"
    :booking-context="bookingContext"
    booking-step="forgot"
  >
    <p
      v-if="status"
      class="auth-notice"
      role="status"
      aria-live="polite"
      aria-atomic="true"
    >
      {{ status || tr("auth.forgot.sent") }}
    </p>

    <form class="auth-form" novalidate @submit.prevent="submit">
      <div class="field" :class="{ invalid: emailError }">
        <label for="email">{{ tr("auth.email") }}</label>
        <input
          id="email"
          ref="emailInput"
          v-model="form.email"
          name="email"
          type="email"
          autocomplete="email"
          required
          :aria-invalid="Boolean(emailError)"
          :aria-describedby="'email-error'"
          @input="clearEmailError"
        />
        <span id="email-error" class="err" aria-live="polite">{{
          emailError
        }}</span>
      </div>

      <p
        v-if="submitFailureKind"
        class="err"
        role="alert"
        data-forgot-transport-error
      >
        {{ tr(`auth.error.${submitFailureKind}`) }}
      </p>

      <button
        type="submit"
        class="btn btn--primary btn--block"
        :disabled="form.processing"
      >
        {{
          form.processing ? tr("auth.forgot.pending") : tr("auth.forgot.submit")
        }}
      </button>
    </form>

    <p class="auth-alt">
      {{ tr("auth.forgot.remembered") }}
      <Link href="/login">{{ tr("auth.goLogin") }}</Link>
    </p>
  </AuthLayout>
</template>
