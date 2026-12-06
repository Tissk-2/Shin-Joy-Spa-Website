<script setup lang="ts">
import { Head, Link, useForm } from "@inertiajs/vue3";
import { computed, nextTick, onMounted, reactive, ref } from "vue";
import { Eye, EyeOff } from "lucide-vue-next";
import { useLanguage } from "@/composables/useLanguage";
import AuthLayout from "@/layouts/AuthLayout.vue";
import {
  onUnexpectedVisitFailure,
  type MutationFailureKind,
} from "@/lib/inertiaMutationError";
import { isValidPhoneNumber } from "@/lib/phone";
import type { BookingAuthContext } from "@/types";

const props = defineProps<{
  bookingContext?: BookingAuthContext | null;
}>();

const { tr } = useLanguage();
const hasBookingIntent = computed(() =>
  Boolean(props.bookingContext?.hasBookingIntent || props.bookingContext?.slug),
);
const headingTitle = computed(() =>
  tr(
    hasBookingIntent.value
      ? "auth.register.bookingTitle"
      : "auth.register.title",
  ),
);
const headingDescription = computed(() =>
  tr(hasBookingIntent.value ? "auth.register.bookingSub" : "auth.register.sub"),
);
const nameInput = ref<HTMLInputElement | null>(null);
const emailInput = ref<HTMLInputElement | null>(null);
const phoneInput = ref<HTMLInputElement | null>(null);
const passwordInput = ref<HTMLInputElement | null>(null);
const passwordConfirmInput = ref<HTMLInputElement | null>(null);
const showPassword = ref(false);
onMounted(() => {
  if (
    !hasBookingIntent.value &&
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(pointer: fine)").matches
  ) {
    nameInput.value?.focus({ preventScroll: true });
  }
});
const showPasswordConfirmation = ref(false);
const form = useForm({
  name: "",
  email: "",
  phone: "",
  password: "",
  password_confirmation: "",
});
const clientErrors = reactive({
  name: "",
  email: "",
  phone: "",
  password: "",
  password_confirmation: "",
});
const submitFailureKind = ref<MutationFailureKind | null>(null);
const pageTitle = computed(
  () => `${tr("auth.register.title")} · ${tr("auth.brand")}`,
);
const passwordLabel = computed(() =>
  showPassword.value ? tr("auth.hidePassword") : tr("auth.showPassword"),
);
const passwordConfirmationLabel = computed(() =>
  showPasswordConfirmation.value
    ? tr("auth.hidePassword")
    : tr("auth.showPassword"),
);

function fieldError(field: keyof typeof clientErrors): string {
  return clientErrors[field] || form.errors[field] || "";
}

function clearField(field: keyof typeof clientErrors): void {
  clientErrors[field] = "";
  submitFailureKind.value = null;
  form.clearErrors?.(field);
}

function focusField(el: HTMLInputElement | null): void {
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

function submit(): void {
  const email = form.email.trim();
  const phone = form.phone.trim();
  clientErrors.name = form.name.trim() ? "" : tr("auth.error.required");
  clientErrors.email = !email
    ? tr("auth.error.required")
    : /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
      ? ""
      : tr("auth.error.email");
  clientErrors.phone = !phone
    ? tr("auth.error.required")
    : isValidPhoneNumber(phone)
      ? ""
      : tr("auth.error.phone");
  clientErrors.password = !form.password
    ? tr("auth.error.required")
    : form.password.length < 8 ||
        !/[A-Za-z]/.test(form.password) ||
        !/\d/.test(form.password)
      ? tr("auth.error.passwordMin")
      : "";
  clientErrors.password_confirmation = !form.password_confirmation
    ? tr("auth.error.required")
    : form.password !== form.password_confirmation
      ? tr("auth.error.passwordMatch")
      : "";

  const order: Array<[keyof typeof clientErrors, HTMLInputElement | null]> = [
    ["name", nameInput.value],
    ["email", emailInput.value],
    ["phone", phoneInput.value],
    ["password", passwordInput.value],
    ["password_confirmation", passwordConfirmInput.value],
  ];
  const firstInvalid = order.find(([key]) => Boolean(clientErrors[key]));
  if (firstInvalid) {
    focusField(firstInvalid[1]);
    return;
  }

  submitFailureKind.value = null;
  form.post("/register", {
    onSuccess: () => form.reset("password", "password_confirmation"),
    onError: (errors) => {
      if (errors.password || errors.password_confirmation) {
        form.reset("password", "password_confirmation");
      }
      const firstServerError = order.find(([key]) => Boolean(errors[key]));
      if (firstServerError) {
        void nextTick(() => focusField(firstServerError[1]));
      }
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
    :title="headingTitle"
    :description="headingDescription"
    :booking-context="bookingContext"
    booking-step="register"
  >
    <form class="auth-form" novalidate @submit.prevent="submit">
      <div class="field" :class="{ invalid: fieldError('name') }">
        <label for="name">{{ tr("auth.name") }}</label>
        <input
          id="name"
          ref="nameInput"
          v-model="form.name"
          name="name"
          type="text"
          autocomplete="name"
          required
          :aria-invalid="Boolean(fieldError('name'))"
          :aria-describedby="'name-error'"
          @input="clearField('name')"
        />
        <span id="name-error" class="err" aria-live="polite">{{
          fieldError("name")
        }}</span>
      </div>

      <div class="field" :class="{ invalid: fieldError('email') }">
        <label for="email">{{ tr("auth.email") }}</label>
        <input
          id="email"
          ref="emailInput"
          v-model="form.email"
          name="email"
          type="email"
          autocomplete="email"
          required
          :aria-invalid="Boolean(fieldError('email'))"
          :aria-describedby="'register-email-error'"
          @input="clearField('email')"
        />
        <span id="register-email-error" class="err" aria-live="polite">{{
          fieldError("email")
        }}</span>
      </div>

      <div class="field" :class="{ invalid: fieldError('phone') }">
        <label for="phone">{{ tr("auth.phone") }}</label>
        <input
          id="phone"
          ref="phoneInput"
          v-model="form.phone"
          name="phone"
          type="tel"
          autocomplete="tel"
          required
          :aria-invalid="Boolean(fieldError('phone'))"
          aria-describedby="phone-hint phone-error"
          @input="clearField('phone')"
        />
        <span id="phone-hint" class="field-hint">{{
          tr("auth.register.phoneHint")
        }}</span>
        <span id="phone-error" class="err" aria-live="polite">{{
          fieldError("phone")
        }}</span>
      </div>

      <div class="field" :class="{ invalid: fieldError('password') }">
        <label for="password">{{ tr("auth.password") }}</label>
        <div class="input-wrap">
          <input
            id="password"
            ref="passwordInput"
            v-model="form.password"
            name="password"
            :type="showPassword ? 'text' : 'password'"
            autocomplete="new-password"
            required
            :aria-invalid="Boolean(fieldError('password'))"
            aria-describedby="password-hint password-error"
            @input="clearField('password')"
          />
          <button
            type="button"
            class="pw-toggle"
            :aria-pressed="showPassword"
            :aria-label="passwordLabel"
            @click="showPassword = !showPassword"
          >
            <Eye v-if="!showPassword" aria-hidden="true" />
            <EyeOff v-else aria-hidden="true" />
          </button>
        </div>
        <span id="password-hint" class="field-hint">{{
          tr("auth.register.passwordHint")
        }}</span>
        <span id="password-error" class="err" aria-live="polite">{{
          fieldError("password")
        }}</span>
      </div>

      <div
        class="field"
        :class="{ invalid: fieldError('password_confirmation') }"
      >
        <label for="password_confirmation">{{
          tr("auth.confirmPassword")
        }}</label>
        <div class="input-wrap">
          <input
            id="password_confirmation"
            ref="passwordConfirmInput"
            v-model="form.password_confirmation"
            name="password_confirmation"
            :type="showPasswordConfirmation ? 'text' : 'password'"
            autocomplete="new-password"
            required
            :aria-invalid="Boolean(fieldError('password_confirmation'))"
            :aria-describedby="'password-confirmation-error'"
            @input="clearField('password_confirmation')"
          />
          <button
            type="button"
            class="pw-toggle"
            :aria-pressed="showPasswordConfirmation"
            :aria-label="passwordConfirmationLabel"
            @click="showPasswordConfirmation = !showPasswordConfirmation"
          >
            <Eye v-if="!showPasswordConfirmation" aria-hidden="true" />
            <EyeOff v-else aria-hidden="true" />
          </button>
        </div>
        <span id="password-confirmation-error" class="err" aria-live="polite">{{
          fieldError("password_confirmation")
        }}</span>
      </div>

      <p
        v-if="submitFailureKind"
        class="err"
        role="alert"
        data-register-transport-error
      >
        {{ tr(`auth.error.${submitFailureKind}`) }}
      </p>

      <button
        type="submit"
        class="btn btn--primary btn--block"
        :disabled="form.processing"
      >
        {{
          form.processing
            ? tr("auth.register.pending")
            : tr("auth.register.submit")
        }}
      </button>
    </form>

    <p class="auth-alt">
      {{ tr("auth.existingUser") }}
      <Link href="/login">{{ tr("auth.goLogin") }}</Link>
    </p>
  </AuthLayout>
</template>
