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
import type { BookingAuthContext } from "@/types";

const props = defineProps<{
  status?: string;
  canResetPassword: boolean;
  bookingContext?: BookingAuthContext | null;
}>();

const { tr } = useLanguage();
const hasBookingIntent = computed(() =>
  Boolean(props.bookingContext?.hasBookingIntent || props.bookingContext?.slug),
);
const headingTitle = computed(() =>
  tr(hasBookingIntent.value ? "auth.login.bookingTitle" : "auth.login.title"),
);
const headingDescription = computed(() =>
  tr(hasBookingIntent.value ? "auth.login.bookingSub" : "auth.login.sub"),
);
const emailInput = ref<HTMLInputElement | null>(null);
const passwordInput = ref<HTMLInputElement | null>(null);
const showPassword = ref(false);
onMounted(() => {
  if (
    !hasBookingIntent.value &&
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(pointer: fine)").matches
  ) {
    emailInput.value?.focus({ preventScroll: true });
  }
});
const form = useForm({
  email: "",
  password: "",
  remember: false,
});
const clientErrors = reactive({
  email: "",
  password: "",
});
const submitFailureKind = ref<MutationFailureKind | null>(null);
const pageTitle = computed(
  () => `${tr("auth.login.title")} · ${tr("auth.brand")}`,
);
const passwordLabel = computed(() =>
  showPassword.value ? tr("auth.hidePassword") : tr("auth.showPassword"),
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
  clientErrors.email = !email
    ? tr("auth.error.required")
    : /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
      ? ""
      : tr("auth.error.email");
  clientErrors.password = form.password ? "" : tr("auth.error.required");

  if (clientErrors.email) {
    focusField(emailInput.value);
    return;
  }
  if (clientErrors.password) {
    focusField(passwordInput.value);
    return;
  }

  submitFailureKind.value = null;
  form
    .transform((data) => ({ ...data, email: data.email.trim() }))
    .post("/login", {
      onSuccess: () => form.reset("password"),
      onError: (errors) => {
        form.reset("password");
        const target = errors.email ? emailInput.value : passwordInput.value;
        void nextTick(() => focusField(target));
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
    booking-step="login"
  >
    <p
      v-if="status"
      class="auth-notice"
      role="status"
      aria-live="polite"
      aria-atomic="true"
    >
      {{ status }}
    </p>

    <form class="auth-form" novalidate @submit.prevent="submit">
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
          :aria-describedby="'email-error'"
          @input="clearField('email')"
        />
        <span id="email-error" class="err" aria-live="polite">{{
          fieldError("email")
        }}</span>
      </div>

      <div class="field" :class="{ invalid: fieldError('password') }">
        <div class="auth-row">
          <label for="password">{{ tr("auth.password") }}</label>
          <Link
            v-if="canResetPassword"
            class="auth-forgot"
            href="/forgot-password"
          >
            {{ tr("auth.login.forgot") }}
          </Link>
        </div>
        <div class="input-wrap">
          <input
            id="password"
            ref="passwordInput"
            v-model="form.password"
            name="password"
            :type="showPassword ? 'text' : 'password'"
            autocomplete="current-password"
            required
            :aria-invalid="Boolean(fieldError('password'))"
            :aria-describedby="'password-error'"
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
        <span id="password-error" class="err" aria-live="polite">{{
          fieldError("password")
        }}</span>
      </div>

      <div class="auth-row">
        <label class="checkbox" for="remember">
          <input
            id="remember"
            v-model="form.remember"
            name="remember"
            type="checkbox"
          />
          <span>{{ tr("auth.remember") }}</span>
        </label>
      </div>

      <p
        v-if="submitFailureKind"
        class="err"
        role="alert"
        data-login-transport-error
      >
        {{ tr(`auth.error.${submitFailureKind}`) }}
      </p>

      <button
        type="submit"
        class="btn btn--primary btn--block"
        :disabled="form.processing"
      >
        {{
          form.processing ? tr("auth.login.pending") : tr("auth.login.submit")
        }}
      </button>
    </form>

    <p class="auth-alt">
      {{ tr("auth.newUser") }}
      <Link href="/register">{{ tr("auth.goRegister") }}</Link>
    </p>
  </AuthLayout>
</template>
