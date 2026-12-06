<script setup lang="ts">
import { Head, router, useForm, usePage } from "@inertiajs/vue3";
import { Eye, EyeOff } from "lucide-vue-next";
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from "vue";
import { useContactInformation } from "@/composables/useContactInformation";
import { useLanguage } from "@/composables/useLanguage";
import AuthLayout from "@/layouts/AuthLayout.vue";
import { onUnexpectedVisitFailure } from "@/lib/inertiaMutationError";
import type { AppPageProps, BookingAuthContext } from "@/types";

const props = defineProps<{
  status?: string;
  bookingContext?: BookingAuthContext | null;
  openEmailChange?: boolean;
}>();

const { tr } = useLanguage();
const contactInformation = useContactInformation();
const page = usePage<AppPageProps>();
const account = computed(() => page.props.auth?.user ?? null);

// A mistyped address could never be verified: it is corrected here, behind the
// account password, and the server sends a new link to the corrected address.
const changeForm = useForm({
  name: account.value?.name ?? "",
  email: "",
  current_password: "",
});
const changing = ref(Boolean(props.openEmailChange));
const changeFailure = ref("");
const showChangePassword = ref(false);
const changeToggle = ref<HTMLButtonElement | null>(null);
const changeEmailInput = ref<HTMLInputElement | null>(null);

const form = useForm({});
const resendError = ref("");
const checking = ref(false);
const loggingOut = ref(false);
const notVerifiedYet = ref(false);
const resendCooldown = ref(0);
let cooldownTimer: ReturnType<typeof setInterval> | null = null;
let lastVisibilityCheckAt = 0;

const pageTitle = computed(
  () => `${tr("auth.verify.title")} · ${tr("auth.brand")}`,
);
const sendFailed = computed(() => props.status === "verification-link-failed");
const statusMessage = computed(() => {
  if (sendFailed.value) return "";
  return props.status === "verification-link-sent"
    ? tr("auth.verify.sent")
    : props.status;
});
const noticeMessage = computed(() =>
  notVerifiedYet.value ? tr("auth.verify.notYetVerified") : statusMessage.value,
);
const changePasswordLabel = computed(() =>
  showChangePassword.value ? tr("auth.hidePassword") : tr("auth.showPassword"),
);
const resendLabel = computed(() => {
  if (form.processing) return tr("auth.verify.resending");
  if (resendCooldown.value > 0) {
    return tr("auth.verify.resendCooldown", { seconds: resendCooldown.value });
  }
  return tr("auth.verify.resend");
});

function clearCooldownTimer(): void {
  if (cooldownTimer !== null) {
    clearInterval(cooldownTimer);
    cooldownTimer = null;
  }
}

function startResendCooldown(seconds = 60): void {
  clearCooldownTimer();
  resendCooldown.value = seconds;
  cooldownTimer = setInterval(() => {
    if (resendCooldown.value <= 1) {
      resendCooldown.value = 0;
      clearCooldownTimer();
      return;
    }
    resendCooldown.value -= 1;
  }, 1000);
}

function checkVerification(manual = true): void {
  if (checking.value || changing.value || form.processing) return;
  if (typeof router.get !== "function") return;
  if (manual) {
    notVerifiedYet.value = false;
    resendError.value = "";
  }
  router.get(
    "/verify-email",
    {},
    {
      preserveScroll: true,
      preserveState: true,
      onStart: () => {
        checking.value = true;
      },
      onSuccess: (visitPage) => {
        if (
          manual &&
          (!visitPage || visitPage.component === "auth/VerifyEmail")
        ) {
          notVerifiedYet.value = true;
        }
      },
      onError: () => {
        if (manual) resendError.value = tr("b.unverifiedError");
      },
      ...onUnexpectedVisitFailure(() => {
        if (manual) resendError.value = tr("b.unverifiedError");
        checking.value = false;
      }),
      onFinish: () => {
        checking.value = false;
      },
    },
  );
}

function onVisibilityChange(): void {
  if (
    typeof document === "undefined" ||
    document.visibilityState !== "visible" ||
    sendFailed.value ||
    changing.value ||
    checking.value ||
    form.processing
  ) {
    return;
  }
  const now = Date.now();
  if (now - lastVisibilityCheckAt < 4000) return;
  lastVisibilityCheckAt = now;
  checkVerification(false);
}

onMounted(() => {
  if (typeof document !== "undefined") {
    document.addEventListener("visibilitychange", onVisibilityChange);
  }
  if (changing.value) {
    void nextTick(() => changeEmailInput.value?.focus());
  }
});

onUnmounted(() => {
  clearCooldownTimer();
  if (typeof document !== "undefined") {
    document.removeEventListener("visibilitychange", onVisibilityChange);
  }
});

function submit(): void {
  if (form.processing || resendCooldown.value > 0) return;
  resendError.value = "";
  notVerifiedYet.value = false;
  form.post("/email/verification-notification", {
    onSuccess: () => {
      startResendCooldown();
    },
    onError: () => {
      resendError.value = tr("auth.verify.error");
    },
    ...onUnexpectedVisitFailure(() => {
      resendError.value = tr("auth.verify.error");
    }),
  });
}

function logout(): void {
  if (loggingOut.value) return;
  loggingOut.value = true;
  resendError.value = "";
  router.post(
    "/logout",
    {},
    {
      onError: () => {
        resendError.value = tr("auth.error.logout");
      },
      ...onUnexpectedVisitFailure(() => {
        resendError.value = tr("auth.error.logout");
        loggingOut.value = false;
      }),
      onFinish: () => {
        loggingOut.value = false;
      },
    },
  );
}

function openChange(): void {
  changing.value = true;
  changeFailure.value = "";
  notVerifiedYet.value = false;
  void nextTick(() => changeEmailInput.value?.focus());
}

const changeClientErrors = reactive({
  email: "",
  current_password: "",
});
const changePasswordInput = ref<HTMLInputElement | null>(null);

function changeError(field: keyof typeof changeClientErrors): string {
  return changeClientErrors[field] || changeForm.errors[field] || "";
}

function clearChangeError(field: keyof typeof changeClientErrors): void {
  changeClientErrors[field] = "";
  changeFailure.value = "";
  changeForm.clearErrors?.(field);
}

function closeChange(): void {
  changing.value = false;
  changeFailure.value = "";
  showChangePassword.value = false;
  changeClientErrors.email = "";
  changeClientErrors.current_password = "";
  changeForm.clearErrors?.();
  changeForm.reset();
  void nextTick(() => changeToggle.value?.focus());
}

function submitChange(): void {
  changeFailure.value = "";
  const normalized = String(changeForm.email).trim().toLowerCase();
  changeClientErrors.email = !normalized
    ? tr("auth.error.required")
    : !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(normalized)
      ? tr("auth.error.email")
      : account.value?.email &&
          normalized === account.value.email.trim().toLowerCase()
        ? tr("auth.verify.sameEmail")
        : "";
  changeClientErrors.current_password = changeForm.current_password
    ? ""
    : tr("auth.error.required");

  if (changeClientErrors.email) {
    changeEmailInput.value?.focus();
    return;
  }
  if (changeClientErrors.current_password) {
    changePasswordInput.value?.focus();
    return;
  }

  changeForm
    .transform((data) => ({
      ...data,
      name: account.value?.name ?? data.name,
      email: normalized,
    }))
    .patch("/settings/profile", {
      preserveScroll: true,
      onSuccess: () => {
        changing.value = false;
        showChangePassword.value = false;
        changeForm.defaults("current_password", "").reset("current_password");
      },
      onError: (errors) => {
        changeForm.defaults("current_password", "").reset("current_password");
        const target = errors.email
          ? changeEmailInput.value
          : changePasswordInput.value;
        void nextTick(() => {
          target?.scrollIntoView?.({ block: "center" });
          target?.focus();
        });
      },
      ...onUnexpectedVisitFailure(() => {
        changeFailure.value = tr("auth.verify.changeError");
      }),
    });
}
</script>

<template>
  <Head :title="pageTitle" />

  <AuthLayout
    :title="tr('auth.verify.title')"
    :description="
      bookingContext?.slug
        ? tr('auth.verify.bookingSub')
        : tr('auth.verify.sub')
    "
    :booking-context="bookingContext"
    booking-step="verify"
  >
    <p
      v-if="noticeMessage"
      class="auth-notice"
      role="status"
      aria-live="polite"
      aria-atomic="true"
    >
      {{ noticeMessage }}
    </p>
    <p
      v-if="sendFailed"
      class="err"
      role="alert"
      aria-live="assertive"
      aria-atomic="true"
      data-verify-send-failed
    >
      {{ tr("auth.verify.sendFailed") }}
    </p>
    <p
      v-if="resendError"
      class="err"
      role="alert"
      aria-live="assertive"
      aria-atomic="true"
    >
      {{ resendError }}
    </p>

    <div v-if="account?.email" class="verify-address">
      <p class="verify-address__text">
        {{ tr(sendFailed ? "auth.verify.addressLabel" : "auth.verify.sentTo") }}
        <strong>{{ account.email }}</strong>
      </p>
      <button
        v-if="!changing"
        ref="changeToggle"
        type="button"
        class="verify-link verify-link--inline"
        data-verify-change-email
        @click="openChange"
      >
        {{ tr("auth.verify.wrongEmail") }}
      </button>
    </div>

    <p v-if="!sendFailed && !changing" class="verify-spam-hint">
      {{ tr("auth.verify.spamHint") }}
    </p>

    <form
      v-if="changing"
      class="auth-form"
      novalidate
      data-verify-change-form
      @submit.prevent="submitChange"
    >
      <p class="verify-hint">{{ tr("auth.verify.changeHint") }}</p>
      <div class="field" :class="{ invalid: changeError('email') }">
        <label for="verify-new-email">{{ tr("auth.verify.newEmail") }}</label>
        <input
          id="verify-new-email"
          ref="changeEmailInput"
          v-model="changeForm.email"
          type="email"
          required
          autocomplete="email"
          :aria-invalid="changeError('email') ? 'true' : undefined"
          :aria-describedby="
            changeError('email') ? 'verify-new-email-error' : undefined
          "
          @input="clearChangeError('email')"
        />
        <span
          v-if="changeError('email')"
          id="verify-new-email-error"
          class="err"
          >{{ changeError("email") }}</span
        >
      </div>
      <div
        class="field"
        :class="{ invalid: changeError('current_password') }"
      >
        <label for="verify-password">{{ tr("auth.password") }}</label>
        <div class="input-wrap">
          <input
            id="verify-password"
            ref="changePasswordInput"
            v-model="changeForm.current_password"
            :type="showChangePassword ? 'text' : 'password'"
            required
            autocomplete="current-password"
            :aria-invalid="
              changeError('current_password') ? 'true' : undefined
            "
            :aria-describedby="
              changeError('current_password')
                ? 'verify-password-error'
                : undefined
            "
            @input="clearChangeError('current_password')"
          />
          <button
            type="button"
            class="pw-toggle"
            :aria-pressed="showChangePassword"
            :aria-label="changePasswordLabel"
            @click="showChangePassword = !showChangePassword"
          >
            <Eye v-if="!showChangePassword" aria-hidden="true" />
            <EyeOff v-else aria-hidden="true" />
          </button>
        </div>
        <span
          v-if="changeError('current_password')"
          id="verify-password-error"
          class="err"
          >{{ changeError("current_password") }}</span
        >
      </div>
      <p
        v-if="changeFailure"
        class="err"
        role="alert"
        aria-live="assertive"
        aria-atomic="true"
        data-verify-change-error
      >
        {{ changeFailure }}
      </p>
      <button
        type="submit"
        class="btn btn--primary btn--block"
        :disabled="changeForm.processing"
      >
        {{ tr("auth.verify.change") }}
      </button>
      <button type="button" class="verify-link" @click="closeChange">
        {{ tr("auth.verify.cancel") }}
      </button>
    </form>

    <form v-else class="auth-form" @submit.prevent="submit">
      <button
        v-if="!sendFailed"
        type="button"
        class="btn btn--primary btn--block"
        data-verify-check
        :disabled="checking || form.processing"
        @click="checkVerification(true)"
      >
        {{
          checking
            ? tr("auth.verify.checking")
            : tr("auth.verify.verifiedContinue")
        }}
      </button>

      <button
        type="submit"
        class="btn btn--block"
        :class="sendFailed ? 'btn--primary' : 'btn--ghost'"
        data-verify-resend
        :disabled="form.processing || checking || resendCooldown > 0"
      >
        {{ resendLabel }}
      </button>

      <div class="verify-footer">
        <p v-if="contactInformation.whatsappUrl" class="verify-help">
          <span>{{ tr("auth.verify.needHelp") }}</span>
          <a
            :href="contactInformation.whatsappUrl"
            target="_blank"
            rel="noopener noreferrer"
            data-verify-whatsapp
          >
            {{ tr("auth.verify.chatWhatsapp") }}
          </a>
        </p>

        <button
          type="button"
          class="auth-forgot"
          :disabled="form.processing || checking || loggingOut"
          @click="logout"
        >
          {{ tr("auth.verify.logout") }}
        </button>
      </div>
    </form>
  </AuthLayout>
</template>

<style scoped>
.verify-address {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  column-gap: 0.65rem;
  row-gap: 0.1rem;
  margin: 0.75rem 0 0.5rem;
  color: var(--text-muted);
  overflow-wrap: anywhere;
}
.verify-address__text {
  margin: 0;
}
.verify-address strong {
  color: var(--ink);
}
.verify-spam-hint {
  margin: 0 0 1.15rem;
  color: var(--text-muted);
  font-size: 0.875rem;
  line-height: 1.5;
}
.verify-hint {
  margin: 0;
  color: var(--text-muted);
  font-size: 0.875rem;
}
.verify-link {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--rose-strong);
  font: inherit;
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
  cursor: pointer;
}
.verify-link--inline {
  margin-left: 0;
}
.verify-footer {
  display: grid;
  justify-items: center;
  gap: 0.15rem;
  margin-top: 0.25rem;
}
.verify-help {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 0.35rem;
  margin: 0;
  color: var(--text-muted);
  font-size: 0.875rem;
}
.verify-help a {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  color: var(--rose-strong);
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
}
.auth-form .verify-link,
.auth-form .auth-forgot {
  justify-self: center;
  margin-left: 0;
}
</style>
