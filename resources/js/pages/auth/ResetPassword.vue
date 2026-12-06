<script setup lang="ts">
import { Head, Link, useForm } from "@inertiajs/vue3";
import { computed, nextTick, onMounted, ref } from "vue";
import { Eye, EyeOff } from "lucide-vue-next";
import { useLanguage } from "@/composables/useLanguage";
import AuthLayout from "@/layouts/AuthLayout.vue";
import {
  onUnexpectedVisitFailure,
  type MutationFailureKind,
} from "@/lib/inertiaMutationError";
import type { BookingAuthContext } from "@/types";

const props = defineProps<{
  email: string;
  token: string;
  bookingContext?: BookingAuthContext | null;
}>();

const { tr } = useLanguage();
const resetErrorEl = ref<HTMLParagraphElement | null>(null);
const passwordInput = ref<HTMLInputElement | null>(null);
const passwordConfirmationInput = ref<HTMLInputElement | null>(null);
const showPassword = ref(false);
const showPasswordConfirmation = ref(false);
const form = useForm({
  email: props.email,
  token: props.token,
  password: "",
  password_confirmation: "",
});
const clientErrors = ref<
  Partial<Record<"password" | "password_confirmation", string>>
>({});
const submitFailureKind = ref<MutationFailureKind | null>(null);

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
    passwordInput.value?.focus({ preventScroll: true });
  }
});

const fieldError = (field: "password" | "password_confirmation"): string =>
  clientErrors.value[field] || form.errors[field] || "";

function clearFieldError(field: "password" | "password_confirmation"): void {
  if (clientErrors.value[field]) {
    delete clientErrors.value[field];
  }
  submitFailureKind.value = null;
  form.clearErrors?.(field);
}

const pageTitle = computed(
  () => `${tr("auth.reset.title")} · ${tr("auth.brand")}`,
);
const passwordLabel = computed(() =>
  showPassword.value ? tr("auth.hidePassword") : tr("auth.showPassword"),
);
const passwordConfirmationLabel = computed(() =>
  showPasswordConfirmation.value
    ? tr("auth.hidePassword")
    : tr("auth.showPassword"),
);

function submit(): void {
  const nextErrors: Partial<
    Record<"password" | "password_confirmation", string>
  > = {};
  if (!form.password) {
    nextErrors.password = tr("auth.error.required");
  } else if (
    form.password.length < 8 ||
    !/[A-Za-z]/.test(form.password) ||
    !/\d/.test(form.password)
  ) {
    nextErrors.password = tr("auth.error.passwordMin");
  }
  if (!form.password_confirmation) {
    nextErrors.password_confirmation = tr("auth.error.required");
  } else if (form.password !== form.password_confirmation) {
    nextErrors.password_confirmation = tr("auth.error.passwordMatch");
  }
  clientErrors.value = nextErrors;
  if (Object.keys(nextErrors).length > 0) {
    focusField(
      nextErrors.password
        ? passwordInput.value
        : passwordConfirmationInput.value,
    );
    return;
  }

  submitFailureKind.value = null;
  form.post("/reset-password", {
    onSuccess: () => form.reset("password", "password_confirmation"),
    onError: (errors) => {
      form.reset("password", "password_confirmation");
      void nextTick(() =>
        focusField(
          errors.email || errors.token
            ? resetErrorEl.value
            : errors.password
              ? passwordInput.value
              : errors.password_confirmation
                ? passwordConfirmationInput.value
                : passwordInput.value,
        ),
      );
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
    :title="tr('auth.reset.title')"
    :description="tr('auth.reset.sub')"
    :booking-context="bookingContext"
    booking-step="forgot"
  >
    <form class="auth-form" novalidate @submit.prevent="submit">
      <div
        v-if="form.errors.email || form.errors.token"
        class="auth-reset-alert"
      >
        <p
          ref="resetErrorEl"
          class="err"
          role="alert"
          tabindex="-1"
          data-reset-error
        >
          {{ form.errors.email || form.errors.token }}
        </p>
        <Link
          href="/forgot-password"
          class="auth-reset-recovery"
          data-reset-request-link
        >
          {{ tr("auth.reset.requestNewLink") }}
        </Link>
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
            @input="clearFieldError('password')"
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
            ref="passwordConfirmationInput"
            v-model="form.password_confirmation"
            name="password_confirmation"
            :type="showPasswordConfirmation ? 'text' : 'password'"
            autocomplete="new-password"
            required
            :aria-invalid="Boolean(fieldError('password_confirmation'))"
            aria-describedby="password-confirmation-error"
            @input="clearFieldError('password_confirmation')"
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
        data-reset-transport-error
      >
        {{ tr(`auth.error.${submitFailureKind}`) }}
      </p>

      <button
        type="submit"
        class="btn btn--primary btn--block"
        :disabled="form.processing"
      >
        {{
          form.processing ? tr("auth.reset.pending") : tr("auth.reset.submit")
        }}
      </button>
    </form>

    <p class="auth-alt">
      {{ tr("auth.existingUser") }}
      <Link href="/login">{{ tr("auth.goLogin") }}</Link>
    </p>
  </AuthLayout>
</template>

<style scoped>
.auth-reset-alert {
  display: grid;
  gap: 0.15rem;
}
.auth-reset-alert .err {
  margin: 0;
}
.auth-reset-alert .err:focus {
  outline: 2px solid var(--rose-strong);
  outline-offset: 2px;
  border-radius: 4px;
}
.auth-reset-recovery {
  display: inline-flex;
  align-items: center;
  justify-self: start;
  min-height: 44px;
  color: var(--rose-strong);
  font-size: 0.9rem;
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
}
.auth-reset-recovery:focus-visible {
  outline: 2px solid var(--rose-strong);
  outline-offset: 2px;
  border-radius: 4px;
}
</style>
