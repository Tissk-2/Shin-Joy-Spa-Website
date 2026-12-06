import { flushPromises, mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { reactive } from "vue";

type VisitOptions = {
  onSuccess?: () => void;
  onError?: (errors: Record<string, string>) => void;
  onHttpException?: (response: { status: number }) => unknown;
  onNetworkError?: (error: Error) => unknown;
  onFinish?: () => void;
};

const inertia = vi.hoisted(() => ({
  page: {
    url: "/login",
    props: {
      locale: "id",
      auth: {
        user: {
          name: "Sari",
          email: "sari@example.test",
          phone: "+628123456789",
          email_verified_at: null as string | null,
        },
        canAccessAdmin: false,
      },
      flash: {},
      catalog: { packages: [] },
    },
  },
  calls: [] as Array<{ method: string; url: string; options?: VisitOptions }>,
  reloads: [] as Array<Record<string, unknown>>,
}));

vi.mock("@inertiajs/vue3", () => ({
  Head: "span",
  Link: {
    name: "Link",
    props: ["href"],
    template: '<a :href="href"><slot /></a>',
  },
  usePage: () => inertia.page,
  router: {
    post: vi.fn((url: string, _data?: unknown, options?: VisitOptions) => {
      inertia.calls.push({ method: "post", url, options });
    }),
    reload: vi.fn((options?: Record<string, unknown>) => {
      inertia.reloads.push(options ?? {});
    }),
    visit: vi.fn(),
  },
  useForm: <T extends Record<string, unknown>>(initial: T) => {
    const defaults = { ...initial };
    const state = reactive({
      ...initial,
      errors: {} as Record<string, string>,
      processing: false,
      recentlySuccessful: false,
      transform: () => state,
      clearErrors: (field?: string) => {
        if (field) delete state.errors[field];
        else state.errors = {};
      },
      defaults: (field?: string, value?: unknown) => {
        if (field) (defaults as Record<string, unknown>)[field] = value;
        return state;
      },
      reset: (...fields: string[]) => {
        const targets = fields.length ? fields : Object.keys(defaults);
        for (const key of targets) {
          (state as Record<string, unknown>)[key] = (
            defaults as Record<string, unknown>
          )[key];
        }
      },
      post: (url: string, options?: VisitOptions) => {
        inertia.calls.push({ method: "post", url, options });
      },
      patch: (url: string, options?: VisitOptions) => {
        inertia.calls.push({ method: "patch", url, options });
      },
      put: (url: string, options?: VisitOptions) => {
        inertia.calls.push({ method: "put", url, options });
      },
      delete: (url: string, options?: VisitOptions) => {
        inertia.calls.push({ method: "delete", url, options });
      },
    });
    return state;
  },
}));

import DeleteUser from "@/components/DeleteUser.vue";
import PackageConfigurator from "@/components/PackageConfigurator.vue";
import PackageMenuCard from "@/components/PackageMenuCard.vue";
import RoomAvailability from "@/components/booking/RoomAvailability.vue";
import translations from "@/data/translations";
import Booking from "@/pages/Booking.vue";
import Profile from "@/pages/Profile.vue";
import ForgotPassword from "@/pages/auth/ForgotPassword.vue";
import Login from "@/pages/auth/Login.vue";
import Register from "@/pages/auth/Register.vue";
import ResetPassword from "@/pages/auth/ResetPassword.vue";
import VerifyEmail from "@/pages/auth/VerifyEmail.vue";
import Show from "@/pages/bookings/Show.vue";
import type { BookingDetailData, PackageData } from "@/types";

const samplePackage: PackageData = {
  slug: "nezuko",
  nameId: "Nezuko",
  nameEn: "Nezuko",
  descId: "Pijat lembut.",
  descEn: "Gentle massage.",
  longId: "Pijat lembut.",
  longEn: "Gentle massage.",
  benefitId: null,
  benefitEn: null,
  image: "/img/massage.jpg",
  gallery: [],
  isVip: false,
  variants: [
    { code: "nezuko-regular-60", mode: "regular", duration: 60, price: 199000 },
    {
      code: "nezuko-double-60",
      mode: "double_therapist",
      duration: 60,
      price: 250000,
    },
  ],
  extensions: [],
};

describe("pass 10 UX reliability, contrast-ready markup, and copy fixes", () => {
  beforeEach(() => {
    inertia.calls = [];
    inertia.reloads = [];
    inertia.page.props.locale = "id";
    Element.prototype.scrollIntoView = vi.fn();
  });

  it("preserves typed password and shows inline alert on Login network failure (F1)", async () => {
    const wrapper = mount(Login, { props: { canResetPassword: true } });
    await wrapper.get("#email").setValue("sari@example.test");
    await wrapper.get("#password").setValue("secret123");
    await wrapper.get("form").trigger("submit");

    const call = inertia.calls.at(-1);
    expect(call?.url).toBe("/login");
    expect(call?.options?.onNetworkError?.(new Error("offline"))).toBe(false);
    await flushPromises();

    expect(wrapper.get("[data-login-transport-error]").text()).toBe(
      translations.id["auth.error.network"],
    );
    expect((wrapper.get("#password").element as HTMLInputElement).value).toBe(
      "secret123",
    );
    wrapper.unmount();
  });

  it("preserves typed passwords and suppresses modal on ResetPassword 419 error (F4)", async () => {
    const wrapper = mount(ResetPassword, {
      props: { email: "sari@example.test", token: "tok-123" },
    });
    await wrapper.get("#password").setValue("calmspa99");
    await wrapper.get("#password_confirmation").setValue("calmspa99");
    await wrapper.get("form").trigger("submit");

    const call = inertia.calls.at(-1);
    expect(call?.url).toBe("/reset-password");
    expect(call?.options?.onHttpException?.({ status: 419 })).toBe(false);
    await flushPromises();

    expect(wrapper.get("[data-reset-transport-error]").text()).toBe(
      translations.id["auth.error.sessionExpired"],
    );
    expect((wrapper.get("#password").element as HTMLInputElement).value).toBe(
      "calmspa99",
    );
    wrapper.unmount();
  });

  it("blocks blank password submission and handles 500 error on DeleteUser (F6)", async () => {
    const wrapper = mount(DeleteUser, { attachTo: document.body });
    await wrapper.get("button").trigger("click");
    await flushPromises();

    const dialog = document.body.querySelector('[role="alertdialog"]')!;
    const submit = dialog.querySelector<HTMLButtonElement>(
      'form button[type="submit"]',
    )!;
    submit.click();
    await flushPromises();

    expect(inertia.calls).toHaveLength(0);
    expect(dialog.querySelector(".field")?.classList.contains("invalid")).toBe(
      true,
    );
    expect(dialog.querySelector("#delete-password-error")?.textContent).toBe(
      translations.id["profile.error.required"],
    );

    const input = dialog.querySelector<HTMLInputElement>("#delete-password")!;
    input.value = "calmspa99";
    input.dispatchEvent(new Event("input"));
    await flushPromises();
    submit.click();
    await flushPromises();

    const call = inertia.calls.at(-1);
    expect(call?.method).toBe("delete");
    expect(call?.options?.onHttpException?.({ status: 500 })).toBe(false);
    await flushPromises();

    expect(
      dialog.querySelector("[data-delete-transport-error]")?.textContent?.trim(),
    ).toBe(translations.id["auth.error.server"]);
    expect(input.value).toBe("calmspa99");
    wrapper.unmount();
  });

  it("uses dedicated email-change error copy on VerifyEmail transport error (F7)", async () => {
    const wrapper = mount(VerifyEmail);
    await wrapper.get("[data-verify-change-email]").trigger("click");
    await wrapper.get("#verify-new-email").setValue("baru@example.test");
    await wrapper.get("#verify-password").setValue("calmspa99");
    await wrapper.get("[data-verify-change-form]").trigger("submit");

    const call = inertia.calls.at(-1);
    expect(call?.method).toBe("patch");
    expect(call?.options?.onNetworkError?.(new Error("offline"))).toBe(false);
    await flushPromises();

    expect(wrapper.get('[role="alert"]').text()).toBe(
      translations.id["auth.verify.changeError"],
    );
    expect(wrapper.get('[role="alert"]').text()).not.toBe(
      translations.id["auth.verify.error"],
    );
    wrapper.unmount();
  });

  it("renders loading copy and draft-preserving sign-in link in reviewing RoomAvailability (F8, F9)", async () => {
    const loading = mount(RoomAvailability, {
      props: {
        language: "id",
        status: "loading",
        slots: [],
        selectedTime: "10:30",
        generatedAt: null,
        compact: true,
        reviewing: true,
        handoffSignIn: true,
      },
    });
    expect(loading.get("[data-availability-loading]").text()).toContain(
      "Memuat ketersediaan",
    );
    expect(loading.get("[data-availability-refresh]").text()).toBe(
      "Memeriksa…",
    );
    loading.unmount();

    const expired = mount(RoomAvailability, {
      props: {
        language: "id",
        status: "auth",
        slots: [],
        selectedTime: "10:30",
        generatedAt: null,
        compact: true,
        reviewing: true,
        handoffSignIn: true,
      },
    });
    const link = expired.get("[data-availability-login]");
    expect(link.attributes("href")).toBe("/login");
    await link.trigger("click");
    expect(expired.emitted("signIn")).toHaveLength(1);
    expired.unmount();
  });

  it("renders inline alert on Register, ForgotPassword, and Profile transport errors (F2, F3, F5)", async () => {
    const reg = mount(Register);
    await reg.get("#name").setValue("Sari");
    await reg.get("#email").setValue("sari@example.test");
    await reg.get("#phone").setValue("081234567890");
    await reg.get("#password").setValue("calmspa99");
    await reg.get("#password_confirmation").setValue("calmspa99");
    await reg.get("form").trigger("submit");
    expect(inertia.calls.at(-1)?.options?.onHttpException?.({ status: 429 })).toBe(false);
    await flushPromises();
    expect(reg.get("[data-register-transport-error]").text()).toBe(
      translations.id["auth.error.rateLimit"],
    );
    reg.unmount();

    const forgot = mount(ForgotPassword);
    await forgot.get("#email").setValue("sari@example.test");
    await forgot.get("form").trigger("submit");
    expect(inertia.calls.at(-1)?.options?.onNetworkError?.(new Error("offline"))).toBe(false);
    await flushPromises();
    expect(forgot.get("[data-forgot-transport-error]").text()).toBe(
      translations.id["auth.error.network"],
    );
    forgot.unmount();

    const profile = mount(Profile);
    await profile.get("#name").setValue("Sari Baru");
    await profile.findAll("form")[0].trigger("submit");
    expect(inertia.calls.at(-1)?.options?.onHttpException?.({ status: 500 })).toBe(false);
    await flushPromises();
    expect(profile.get("[data-profile-details-error]").text()).toBe(
      translations.id["auth.error.server"],
    );

    await profile.get("#password_current").setValue("oldpass99");
    await profile.get("#password_new").setValue("newpass99");
    await profile.get("#password_confirmation").setValue("newpass99");
    await profile.findAll("form")[1].trigger("submit");
    expect(inertia.calls.at(-1)?.options?.onHttpException?.({ status: 419 })).toBe(false);
    await flushPromises();
    expect(profile.get("[data-profile-password-error]").text()).toBe(
      translations.id["auth.error.sessionExpired"],
    );
    profile.unmount();
  });

  it("shows spam hint, wrong-email link, and auto-checks verification on visibilitychange in Booking (F10, F11)", async () => {
    const wrapper = mount(Booking, {
      props: {
        packages: [samplePackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a10",
        accountState: "unverified",
        availabilityEnabled: false,
      },
    });
    await flushPromises();

    expect(wrapper.get("[data-booking-unverified-spam]").text()).toBe(
      translations.id["auth.verify.spamHint"],
    );
    const wrongEmail = wrapper.get("[data-booking-handoff-verify]");
    expect(wrongEmail.text()).toBe(translations.id["auth.verify.wrongEmail"]);
    expect(wrongEmail.classes()).not.toContain("btn--ghost");

    Object.defineProperty(document, "visibilityState", {
      configurable: true,
      get: () => "visible",
    });
    document.dispatchEvent(new Event("visibilitychange"));
    await flushPromises();
    expect(inertia.reloads.length).toBeGreaterThanOrEqual(1);
    wrapper.unmount();
  });

  it("focuses the safe keep-booking button when opening the self-cancel dialog (F14)", async () => {
    const booking: BookingDetailData = {
      reference: "SJ-TEST0001",
      status: "pending",
      package: {
        slug: "nezuko",
        nameId: "Nezuko",
        nameEn: "Nezuko",
        isVip: false,
      },
      treatmentMode: "regular",
      appointment: {
        date: "2026-12-10",
        time: "10:30",
        timezone: "Asia/Jakarta",
      },
      guests: 1,
      totalDurationMinutes: 60,
      totalPriceIdr: 199000,
      customer: {
        name: "Sari",
        email: "sari@example.test",
        phone: "+628123456789",
      },
      base: {
        choiceCode: "nezuko-regular-60",
        durationMinutes: 60,
        priceIdr: 199000,
      },
      extension: null,
      notes: null,
      payment: {
        state: "awaiting_customer",
        deadline: null,
        snapToken: null,
        checkout_url: null,
        providerOrderId: null,
        paymentChannel: null,
        paidAt: null,
        lastErrorMessage: null,
        refunds: [],
      },
      selfCancel: { allowed: true, cutoffHours: 2 },
    };
    const wrapper = mount(Show, {
      attachTo: document.body,
      props: { booking },
    });

    await wrapper
      .findAll("button")
      .find((b) => b.text().includes(translations.id["bookings.cancel.action"]))!
      .trigger("click");
    await flushPromises();

    expect(document.activeElement?.textContent?.trim()).toBe(
      translations.id["bookings.cancel.keep"],
    );
    wrapper.unmount();
  });

  it("labels quick-book duration links with package, mode, duration, and price & keeps numeral mode copy (F15, F28, F41)", () => {
    const card = mount(PackageMenuCard, {
      props: { servicePackage: samplePackage },
    });
    expect(
      card.get('[data-quick-book="nezuko-regular-60"]').attributes("aria-label"),
    ).toBe("Reservasi Nezuko, 1 terapis, 60 menit, Rp 199.000");
    expect(
      card.get('[data-quick-book="nezuko-double-60"]').attributes("aria-label"),
    ).toBe("Reservasi Nezuko, 2 terapis, 60 menit, Rp 250.000");
    card.unmount();

    const cfg = mount(PackageConfigurator, {
      props: {
        servicePackage: samplePackage,
        modelValue: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
      },
    });
    expect(cfg.text()).toContain("1 terapis");
    expect(cfg.text()).toContain("2 terapis");
    cfg.unmount();

    expect(translations.id["b.submitError.network"]).not.toContain(
      "kode pengiriman",
    );
    expect(translations.id["b.submitError.server"]).not.toContain(
      "kode pengiriman",
    );
    expect(translations.en["b.submitError.network"]).not.toContain(
      "submission key",
    );
    expect(translations.en["b.submitError.server"]).not.toContain(
      "submission key",
    );
  });
});
