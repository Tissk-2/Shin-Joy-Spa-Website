<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import { Eye, EyeOff, LogOut } from "lucide-vue-next";
import { computed, nextTick, reactive, ref } from "vue";
import DeleteUser from "@/components/DeleteUser.vue";
import { useLanguage } from "@/composables/useLanguage";
import MainLayout from "@/layouts/MainLayout.vue";
import {
  onUnexpectedVisitFailure,
  type MutationFailureKind,
} from "@/lib/inertiaMutationError";
import { isValidPhoneNumber } from "@/lib/phone";
import type { AppPageProps } from "@/types";

const props = withDefaults(
  defineProps<{
    activeBookingsCount?: number;
  }>(),
  { activeBookingsCount: 0 },
);
const page = usePage<AppPageProps>();
const { tr } = useLanguage();
const account = computed(() => page.props.auth.user);

const details = useForm({
  name: account.value?.name ?? "",
  email: account.value?.email ?? "",
  phone: account.value?.phone ?? "",
  current_password: "",
});
const detailsClientErrors = reactive({
  name: "",
  email: "",
  phone: "",
  current_password: "",
});
const nameInput = ref<HTMLInputElement | null>(null);
const emailInput = ref<HTMLInputElement | null>(null);
const phoneInput = ref<HTMLInputElement | null>(null);
const detailsPasswordInput = ref<HTMLInputElement | null>(null);
const showDetailsPassword = ref(false);
const detailsFailureKind = ref<MutationFailureKind | null>(null);

// The server asks for the password whenever the email changes.
const emailChanged = computed(
  () =>
    details.email.trim().toLowerCase() !==
    (account.value?.email ?? "").trim().toLowerCase(),
);

function detailError(
  field: keyof typeof detailsClientErrors,
): string | undefined {
  return detailsClientErrors[field] || details.errors[field];
}

function clearDetailError(field: keyof typeof detailsClientErrors): void {
  detailsClientErrors[field] = "";
  detailsFailureKind.value = null;
  details.clearErrors?.(field);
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

function saveDetails(): void {
  const email = details.email.trim();
  const phone = details.phone.trim();
  detailsClientErrors.name = details.name.trim()
    ? ""
    : tr("profile.error.required");
  detailsClientErrors.email = !email
    ? tr("profile.error.required")
    : /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
      ? ""
      : tr("auth.error.email");
  detailsClientErrors.phone = !phone
    ? tr("profile.error.required")
    : isValidPhoneNumber(phone)
      ? ""
      : tr("auth.error.phone");
  detailsClientErrors.current_password =
    emailChanged.value && !details.current_password
      ? tr("profile.error.required")
      : "";

  const firstInvalid: Array<
    [keyof typeof detailsClientErrors, HTMLInputElement | null]
  > = [
    ["name", nameInput.value],
    ["email", emailInput.value],
    ["current_password", detailsPasswordInput.value],
    ["phone", phoneInput.value],
  ];
  const failing = firstInvalid.find(([key]) => Boolean(detailsClientErrors[key]));
  if (failing) {
    focusField(failing[1]);
    return;
  }

  detailsFailureKind.value = null;
  details.email = email.toLowerCase();
  const clearDetailsPassword = () => {
    showDetailsPassword.value = false;
    // A successful save copies the submitted data into the form's defaults,
    // so clear the default too, or reset() would put the password back.
    details.defaults("current_password", "").reset("current_password");
  };
  details.patch("/settings/profile", {
    preserveScroll: true,
    onSuccess: clearDetailsPassword,
    onError: (errors) => {
      clearDetailsPassword();
      const serverFailing = firstInvalid.find(([key]) => Boolean(errors[key]));
      if (serverFailing) {
        void nextTick(() => focusField(serverFailing[1]));
      }
    },
    ...onUnexpectedVisitFailure((kind) => {
      detailsFailureKind.value = kind;
    }),
  });
}

const password = useForm({
  current_password: "",
  password: "",
  password_confirmation: "",
});
const passwordClientErrors = reactive({
  current_password: "",
  password: "",
  password_confirmation: "",
});
const currentPasswordInput = ref<HTMLInputElement | null>(null);
const newPasswordInput = ref<HTMLInputElement | null>(null);
const confirmPasswordInput = ref<HTMLInputElement | null>(null);
const showCurrentPassword = ref(false);
const showNewPassword = ref(false);
const showConfirmPassword = ref(false);
const loggingOut = ref(false);
const passwordFailureKind = ref<MutationFailureKind | null>(null);

function passwordError(
  field: keyof typeof passwordClientErrors,
): string | undefined {
  return passwordClientErrors[field] || password.errors[field];
}

function clearPasswordError(field: keyof typeof passwordClientErrors): void {
  passwordClientErrors[field] = "";
  passwordFailureKind.value = null;
  password.clearErrors?.(field);
}

function savePassword(): void {
  passwordClientErrors.current_password = password.current_password
    ? ""
    : tr("profile.error.required");
  passwordClientErrors.password = !password.password
    ? tr("profile.error.required")
    : password.password.length < 8 ||
        !/[A-Za-z]/.test(password.password) ||
        !/\d/.test(password.password)
      ? tr("auth.error.passwordMin")
      : "";
  passwordClientErrors.password_confirmation = !password.password_confirmation
    ? tr("profile.error.required")
    : password.password !== password.password_confirmation
      ? tr("auth.error.passwordMatch")
      : "";

  const firstInvalid: Array<
    [keyof typeof passwordClientErrors, HTMLInputElement | null]
  > = [
    ["current_password", currentPasswordInput.value],
    ["password", newPasswordInput.value],
    ["password_confirmation", confirmPasswordInput.value],
  ];
  const failing = firstInvalid.find(([key]) =>
    Boolean(passwordClientErrors[key]),
  );
  if (failing) {
    focusField(failing[1]);
    return;
  }

  passwordFailureKind.value = null;
  password.put("/settings/password", {
    preserveScroll: true,
    onSuccess: () => {
      showCurrentPassword.value = false;
      showNewPassword.value = false;
      showConfirmPassword.value = false;
      password.reset();
    },
    onError: (errors) => {
      if (errors.current_password) {
        password.reset("current_password");
        void nextTick(() => focusField(currentPasswordInput.value));
      } else if (errors.password) {
        void nextTick(() => focusField(newPasswordInput.value));
      }
    },
    ...onUnexpectedVisitFailure((kind) => {
      passwordFailureKind.value = kind;
    }),
  });
}

const logoutError = ref(false);

function logout(): void {
  if (loggingOut.value) return;
  loggingOut.value = true;
  logoutError.value = false;
  router.post(
    "/logout",
    {},
    {
      onError: () => {
        logoutError.value = true;
      },
      ...onUnexpectedVisitFailure(() => {
        logoutError.value = true;
        loggingOut.value = false;
      }),
      onFinish: () => {
        loggingOut.value = false;
      },
    },
  );
}
</script>

<template>
  <Head :title="`${tr('profile.title')} · Shin Joy Spa Malang`" />

  <MainLayout>
    <section class="page-hero">
      <div class="container">
        <nav class="breadcrumb" :aria-label="tr('nav.breadcrumb')">
          <Link class="ulink" href="/">{{ tr("nav.home") }}</Link>
          <span aria-hidden="true">›</span>
          <span>{{ tr("profile.title") }}</span>
        </nav>
        <h1>{{ tr("profile.title") }}</h1>
        <p class="lead">{{ tr("profile.sub") }}</p>
      </div>
    </section>

    <section class="section account-section">
      <div class="container">
        <div class="account">
          <section
            class="account-block"
            aria-labelledby="account-details-title"
          >
            <h2 id="account-details-title">{{ tr("profile.details") }}</h2>
            <p
              v-if="account && account.email_verified_at === null"
              class="account-verify-notice"
              role="status"
              data-profile-unverified-notice
            >
              <span>{{ tr("profile.emailUnverified") }}</span>
              <Link class="ulink" href="/verify-email">{{
                tr("profile.verifyNow")
              }}</Link>
            </p>
            <form
              class="account-form"
              novalidate
              @submit.prevent="saveDetails"
            >
              <div class="field" :class="{ invalid: detailError('name') }">
                <label for="name">{{ tr("profile.name") }}</label>
                <input
                  id="name"
                  ref="nameInput"
                  v-model="details.name"
                  type="text"
                  required
                  autocomplete="name"
                  :aria-invalid="detailError('name') ? 'true' : undefined"
                  :aria-describedby="
                    detailError('name') ? 'name-error' : undefined
                  "
                  @input="clearDetailError('name')"
                />
                <span v-if="detailError('name')" id="name-error" class="err">{{
                  detailError("name")
                }}</span>
              </div>

              <div class="field" :class="{ invalid: detailError('email') }">
                <label for="email">{{ tr("profile.email") }}</label>
                <input
                  id="email"
                  ref="emailInput"
                  v-model="details.email"
                  type="email"
                  required
                  autocomplete="username"
                  :aria-invalid="detailError('email') ? 'true' : undefined"
                  :aria-describedby="
                    detailError('email') ? 'email-error' : undefined
                  "
                  @input="clearDetailError('email')"
                />
                <span
                  v-if="detailError('email')"
                  id="email-error"
                  class="err"
                  >{{ detailError("email") }}</span
                >
              </div>

              <div
                v-if="emailChanged"
                class="field"
                :class="{ invalid: detailError('current_password') }"
              >
                <label for="current_password">{{
                  tr("profile.currentPassword")
                }}</label>
                <div class="input-wrap">
                  <input
                    id="current_password"
                    ref="detailsPasswordInput"
                    v-model="details.current_password"
                    :type="showDetailsPassword ? 'text' : 'password'"
                    required
                    autocomplete="current-password"
                    :aria-invalid="
                      detailError('current_password') ? 'true' : undefined
                    "
                    :aria-describedby="
                      detailError('current_password')
                        ? 'current_password_hint current_password_error'
                        : 'current_password_hint'
                    "
                    @input="clearDetailError('current_password')"
                  />
                  <button
                    type="button"
                    class="pw-toggle"
                    :aria-pressed="showDetailsPassword"
                    :aria-label="
                      showDetailsPassword
                        ? tr('auth.hidePassword')
                        : tr('auth.showPassword')
                    "
                    @click="showDetailsPassword = !showDetailsPassword"
                  >
                    <Eye v-if="!showDetailsPassword" aria-hidden="true" />
                    <EyeOff v-else aria-hidden="true" />
                  </button>
                </div>
                <p id="current_password_hint" class="account-hint">
                  {{ tr("profile.emailPasswordHint") }}
                </p>
                <span
                  v-if="detailError('current_password')"
                  id="current_password_error"
                  class="err"
                  >{{ detailError("current_password") }}</span
                >
              </div>

              <div class="field" :class="{ invalid: detailError('phone') }">
                <label for="phone">{{ tr("profile.phone") }}</label>
                <input
                  id="phone"
                  ref="phoneInput"
                  v-model="details.phone"
                  type="tel"
                  inputmode="tel"
                  required
                  autocomplete="tel"
                  :aria-invalid="detailError('phone') ? 'true' : undefined"
                  :aria-describedby="
                    detailError('phone')
                      ? 'phone-hint phone-error'
                      : 'phone-hint'
                  "
                  @input="clearDetailError('phone')"
                />
                <p id="phone-hint" class="account-hint">
                  {{ tr("auth.register.phoneHint") }}
                </p>
                <span
                  v-if="detailError('phone')"
                  id="phone-error"
                  class="err"
                  >{{ detailError("phone") }}</span
                >
              </div>

              <p
                v-if="detailsFailureKind"
                class="err"
                role="alert"
                data-profile-details-error
              >
                {{ tr(`auth.error.${detailsFailureKind}`) }}
              </p>

              <div class="account-actions">
                <button
                  type="submit"
                  class="btn btn--primary"
                  :disabled="details.processing"
                >
                  {{ tr("profile.save") }}
                </button>
                <p
                  v-if="details.recentlySuccessful"
                  class="account-saved"
                  role="status"
                >
                  {{ tr("profile.saved") }}
                </p>
              </div>
            </form>
          </section>

          <section
            id="password"
            class="account-block"
            aria-labelledby="account-password-title"
          >
            <h2 id="account-password-title">
              {{ tr("profile.passwordTitle") }}
            </h2>
            <form
              class="account-form"
              novalidate
              @submit.prevent="savePassword"
            >
              <div
                class="field"
                :class="{ invalid: passwordError('current_password') }"
              >
                <label for="password_current">{{
                  tr("profile.currentPassword")
                }}</label>
                <div class="input-wrap">
                  <input
                    id="password_current"
                    ref="currentPasswordInput"
                    v-model="password.current_password"
                    :type="showCurrentPassword ? 'text' : 'password'"
                    autocomplete="current-password"
                    :aria-invalid="
                      passwordError('current_password') ? 'true' : undefined
                    "
                    :aria-describedby="
                      passwordError('current_password')
                        ? 'password-current-error'
                        : undefined
                    "
                    @input="clearPasswordError('current_password')"
                  />
                  <button
                    type="button"
                    class="pw-toggle"
                    :aria-pressed="showCurrentPassword"
                    :aria-label="
                      showCurrentPassword
                        ? tr('auth.hidePassword')
                        : tr('auth.showPassword')
                    "
                    @click="showCurrentPassword = !showCurrentPassword"
                  >
                    <Eye v-if="!showCurrentPassword" aria-hidden="true" />
                    <EyeOff v-else aria-hidden="true" />
                  </button>
                </div>
                <span
                  v-if="passwordError('current_password')"
                  id="password-current-error"
                  class="err"
                  >{{ passwordError("current_password") }}</span
                >
              </div>
              <div
                class="field"
                :class="{ invalid: passwordError('password') }"
              >
                <label for="password_new">{{
                  tr("profile.newPassword")
                }}</label>
                <div class="input-wrap">
                  <input
                    id="password_new"
                    ref="newPasswordInput"
                    v-model="password.password"
                    :type="showNewPassword ? 'text' : 'password'"
                    autocomplete="new-password"
                    :aria-invalid="
                      passwordError('password') ? 'true' : undefined
                    "
                    :aria-describedby="
                      passwordError('password')
                        ? 'password-new-hint password-new-error'
                        : 'password-new-hint'
                    "
                    @input="clearPasswordError('password')"
                  />
                  <button
                    type="button"
                    class="pw-toggle"
                    :aria-pressed="showNewPassword"
                    :aria-label="
                      showNewPassword
                        ? tr('auth.hidePassword')
                        : tr('auth.showPassword')
                    "
                    @click="showNewPassword = !showNewPassword"
                  >
                    <Eye v-if="!showNewPassword" aria-hidden="true" />
                    <EyeOff v-else aria-hidden="true" />
                  </button>
                </div>
                <span id="password-new-hint" class="field-hint">{{
                  tr("auth.register.passwordHint")
                }}</span>
                <span
                  v-if="passwordError('password')"
                  id="password-new-error"
                  class="err"
                  >{{ passwordError("password") }}</span
                >
              </div>
              <div
                class="field"
                :class="{ invalid: passwordError('password_confirmation') }"
              >
                <label for="password_confirmation">{{
                  tr("profile.confirmPassword")
                }}</label>
                <div class="input-wrap">
                  <input
                    id="password_confirmation"
                    ref="confirmPasswordInput"
                    v-model="password.password_confirmation"
                    :type="showConfirmPassword ? 'text' : 'password'"
                    autocomplete="new-password"
                    :aria-invalid="
                      passwordError('password_confirmation')
                        ? 'true'
                        : undefined
                    "
                    :aria-describedby="
                      passwordError('password_confirmation')
                        ? 'password-confirmation-error'
                        : undefined
                    "
                    @input="clearPasswordError('password_confirmation')"
                  />
                  <button
                    type="button"
                    class="pw-toggle"
                    :aria-pressed="showConfirmPassword"
                    :aria-label="
                      showConfirmPassword
                        ? tr('auth.hidePassword')
                        : tr('auth.showPassword')
                    "
                    @click="showConfirmPassword = !showConfirmPassword"
                  >
                    <Eye v-if="!showConfirmPassword" aria-hidden="true" />
                    <EyeOff v-else aria-hidden="true" />
                  </button>
                </div>
                <span
                  v-if="passwordError('password_confirmation')"
                  id="password-confirmation-error"
                  class="err"
                  >{{ passwordError("password_confirmation") }}</span
                >
              </div>
              <p
                v-if="passwordFailureKind"
                class="err"
                role="alert"
                data-profile-password-error
              >
                {{ tr(`auth.error.${passwordFailureKind}`) }}
              </p>

              <div class="account-actions">
                <button
                  type="submit"
                  class="btn btn--primary"
                  :disabled="password.processing"
                >
                  {{ tr("profile.savePassword") }}
                </button>
                <p
                  v-if="password.recentlySuccessful"
                  class="account-saved"
                  role="status"
                >
                  {{ tr("profile.passwordSaved") }}
                </p>
              </div>
            </form>
          </section>

          <section class="account-block" aria-labelledby="booking-history-link">
            <h2 id="booking-history-link">{{ tr("profile.bookingsTitle") }}</h2>
            <p class="account-hint">
              {{ tr("profile.bookingsBody") }}
              <Link class="ulink" href="/bookings">{{
                tr("profile.bookingsAction")
              }}</Link>
            </p>
          </section>

          <div class="account-block account-session">
            <p v-if="account?.email" class="account-hint">
              {{ tr("profile.sessionHint", { email: account.email }) }}
            </p>
            <button
              type="button"
              class="btn btn--ghost account-session__logout"
              data-profile-logout
              :disabled="loggingOut"
              @click="logout"
            >
              <LogOut aria-hidden="true" />
              <span>{{ tr("nav.logout") }}</span>
            </button>
            <p
              v-if="logoutError"
              class="err"
              role="alert"
              aria-live="polite"
              data-profile-logout-error
            >
              {{ tr("auth.error.logout") }}
            </p>
          </div>

          <DeleteUser :active-bookings-count="props.activeBookingsCount" />
        </div>
      </div>
    </section>
  </MainLayout>
</template>
