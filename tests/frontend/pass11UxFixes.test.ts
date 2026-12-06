import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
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
    url: "/booking",
    props: {
      locale: "id" as "id" | "en",
      auth: {
        user: null as {
          name: string;
          email: string;
          phone: string;
          email_verified_at: string | null;
        } | null,
        canAccessAdmin: false,
      },
      flash: {},
      catalog: { packages: [] },
    },
  },
  calls: [] as Array<{
    method: string;
    url: string;
    data?: Record<string, unknown>;
    options?: VisitOptions;
  }>,
  forms: [] as Array<{
    errors: Record<string, string>;
    processing: boolean;
  }>,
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
    post: vi.fn(
      (
        url: string,
        data?: Record<string, unknown>,
        options?: VisitOptions,
      ) => {
        inertia.calls.push({ method: "post", url, data, options });
      },
    ),
    get: vi.fn(),
    reload: vi.fn(),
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
    });
    inertia.forms.push(state);
    return state;
  },
}));

import PackageMenuCard from "@/components/PackageMenuCard.vue";
import translations from "@/data/translations";
import { todayIso } from "@/lib/booking";
import Booking from "@/pages/Booking.vue";
import ResetPassword from "@/pages/auth/ResetPassword.vue";
import VerifyEmail from "@/pages/auth/VerifyEmail.vue";
import type { PackageData } from "@/types";

const nezukoPackage: PackageData = {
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

const vipPackage: PackageData = {
  slug: "nezuko-vip",
  nameId: "Nezuko VIP",
  nameEn: "Nezuko VIP",
  descId: "Pijat VIP.",
  descEn: "VIP massage.",
  longId: "Pijat VIP.",
  longEn: "VIP massage.",
  benefitId: null,
  benefitEn: null,
  image: "/img/package.jpg",
  gallery: [],
  isVip: true,
  variants: [
    { code: "vip-regular-60", mode: "regular", duration: 60, price: 299000 },
  ],
  extensions: [],
};

const root = resolve(process.cwd());
const readText = (rel: string) => readFileSync(resolve(root, rel), "utf8");
const upcomingDate = (() => {
  const base = new Date(`${todayIso()}T00:00:00Z`);
  base.setUTCDate(base.getUTCDate() + 3);
  return base.toISOString().slice(0, 10);
})();

describe("pass 11 customer phone UX fixes", () => {
  beforeEach(() => {
    inertia.calls = [];
    inertia.forms = [];
    inertia.page.props.locale = "id";
    inertia.page.props.auth.user = null;
    Element.prototype.scrollIntoView = vi.fn();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it("uses request-sending copy instead of konfirmasi/confirm across guest gate, sticky CTA, and register handoff (F1)", async () => {
    expect(translations.id["auth.register.bookingTitle"].toLowerCase()).not.toContain(
      "konfirmasi",
    );
    expect(translations.en["auth.register.bookingTitle"].toLowerCase()).not.toContain(
      "confirm",
    );

    const idWrapper = mount(Booking, {
      props: {
        packages: [nezukoPackage, vipPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: { date: upcomingDate, time: "14:00", guests: 1, notes: null },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a11",
        accountState: "guest",
        availabilityEnabled: false,
      },
    });
    expect(
      idWrapper.get("[data-booking-guest-gate] h2").text().toLowerCase(),
    ).not.toContain("konfirmasi");
    expect(idWrapper.get("[data-booking-phone-submit]").text().trim()).toBe(
      "Lanjutkan",
    );
    idWrapper.unmount();

    inertia.page.props.locale = "en";
    const enWrapper = mount(Booking, {
      props: {
        packages: [nezukoPackage, vipPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: { date: upcomingDate, time: "14:00", guests: 1, notes: null },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a12",
        accountState: "guest",
        availabilityEnabled: false,
      },
    });
    expect(
      enWrapper.get("[data-booking-guest-gate] h2").text().toLowerCase(),
    ).not.toContain("confirm");
    expect(enWrapper.get("[data-booking-phone-submit]").text().trim()).toBe(
      "Continue",
    );
    enWrapper.unmount();
  });

  it("renders a compact Step 3 mobile recap strip when duration > 0 across verified, guest, and unverified states (F2)", () => {
    for (const accountState of ["verified", "guest", "unverified"] as const) {
      inertia.page.props.auth.user =
        accountState === "guest"
          ? null
          : {
              name: "Sari",
              email: "sari@example.test",
              phone: "081234567890",
              email_verified_at:
                accountState === "verified" ? "2026-12-01T00:00:00Z" : null,
            };

      const wrapper = mount(Booking, {
        props: {
          packages: [nezukoPackage],
          selection: {
            service: "nezuko",
            mode: "regular",
            duration: 60,
            extension: "",
          },
          draft: { date: upcomingDate, time: "14:00", guests: 1, notes: null },
          submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a13",
          accountState,
          availabilityEnabled: false,
        },
      });
      const recap = wrapper.get("[data-booking-step-recap]");
      expect(recap.text()).toContain("Nezuko");
      expect(recap.text()).toContain("1 terapis");
      expect(recap.text()).toContain("60 menit");
      expect(recap.text()).toContain("14:00 WIB");
      expect(recap.text()).toContain("Rp 199.000");
      wrapper.unmount();
    }

    const empty = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: null,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a14",
        accountState: "guest",
        availabilityEnabled: false,
      },
    });
    expect(empty.find("[data-booking-step-recap]").exists()).toBe(false);
    empty.unmount();
  });

  it("keeps #f-phone optional and shows calm role=status warning only when blank and customerEmailsEnabled is false (F5)", async () => {
    inertia.page.props.auth.user = {
      name: "Sari",
      email: "sari@example.test",
      phone: "",
      email_verified_at: "2026-12-01T00:00:00Z",
    };

    const emailsOff = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: { date: upcomingDate, time: "14:00", guests: 1, notes: null },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a15",
        accountState: "verified",
        availabilityEnabled: false,
        customerEmailsEnabled: false,
      },
    });

    const phoneInput = emailsOff.get("#f-phone");
    expect(phoneInput.attributes("required")).toBeUndefined();
    const warning = emailsOff.get("[data-booking-phone-warning]");
    expect(warning.attributes("role")).toBe("status");
    expect(warning.text()).toBe(translations.id["b.phoneEmptyWarning"]);
    expect(phoneInput.attributes("aria-describedby")).toContain(
      "f-phone-warning",
    );

    // Still allowed to reach review with blank phone (optional).
    await emailsOff.get("form").trigger("submit");
    await flushPromises();
    expect(emailsOff.find("[data-booking-confirm]").exists()).toBe(true);
    emailsOff.unmount();

    const typed = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a16",
        accountState: "verified",
        availabilityEnabled: false,
        customerEmailsEnabled: false,
      },
    });
    expect(typed.find("[data-booking-phone-warning]").exists()).toBe(true);
    await typed.get("#f-phone").setValue("081234567890");
    await flushPromises();
    expect(typed.find("[data-booking-phone-warning]").exists()).toBe(false);
    typed.unmount();

    const emailsOn = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a17",
        accountState: "verified",
        availabilityEnabled: false,
        customerEmailsEnabled: true,
      },
    });
    expect(emailsOn.find("[data-booking-phone-warning]").exists()).toBe(false);
    emailsOn.unmount();
  });

  it("references actual visible verification controls in b.unverifiedNotYet and drops dead unverifiedAction (F6)", () => {
    expect(translations.id["b.unverifiedNotYet"]).not.toContain(
      "buka halaman verifikasi",
    );
    expect(translations.id["b.unverifiedNotYet"]).toContain(
      translations.id["b.unverifiedResend"],
    );
    expect(translations.id["b.unverifiedNotYet"]).toContain(
      translations.id["auth.verify.wrongEmail"],
    );
    expect(translations.en["b.unverifiedNotYet"]).not.toContain(
      "open the verification page",
    );
    expect(translations.en["b.unverifiedNotYet"]).toContain(
      translations.en["b.unverifiedResend"],
    );
    expect(translations.en["b.unverifiedNotYet"]).toContain(
      translations.en["auth.verify.wrongEmail"],
    );
    expect(readText("resources/js/pages/Booking.vue")).not.toContain(
      "unverifiedAction",
    );
  });

  it("focuses p[data-reset-error] and shows a /forgot-password recovery link on invalid/expired reset token (F7)", async () => {
    const wrapper = mount(ResetPassword, {
      attachTo: document.body,
      props: { email: "sari@example.test", token: "expired-token" },
    });
    const form = inertia.forms.at(-1)!;
    await wrapper.get("#password").setValue("calmspa99");
    await wrapper.get("#password_confirmation").setValue("calmspa99");
    await wrapper.get("form").trigger("submit");

    const call = inertia.calls.at(-1);
    form.errors = { token: "Tautan atur ulang sudah kedaluwarsa." };
    call?.options?.onError?.(form.errors);
    await flushPromises();

    const alert = wrapper.get("[data-reset-error]");
    expect(alert.attributes("tabindex")).toBe("-1");
    expect(document.activeElement).toBe(alert.element);
    expect(alert.text()).toBe("Tautan atur ulang sudah kedaluwarsa.");
    const recovery = wrapper.get("[data-reset-request-link]");
    expect(recovery.attributes("href")).toBe("/forgot-password");
    expect(recovery.text()).toBe(translations.id["auth.reset.requestNewLink"]);
    wrapper.unmount();
  });

  it("sends change-email intent from Booking and expands/focuses #verify-new-email on VerifyEmail (F8)", async () => {
    inertia.page.props.auth.user = {
      name: "Sari",
      email: "typo@example.test",
      phone: "081234567890",
      email_verified_at: null,
    };

    const booking = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a18",
        accountState: "unverified",
        availabilityEnabled: false,
      },
    });
    await booking.get("[data-booking-handoff-verify]").trigger("click");
    expect(inertia.calls.at(-1)?.url).toBe("/booking/handoff");
    expect(inertia.calls.at(-1)?.data?.intent).toBe("change-email");
    booking.unmount();

    const verify = mount(VerifyEmail, {
      attachTo: document.body,
      props: { openEmailChange: true },
    });
    await flushPromises();
    expect(verify.find("[data-verify-change-form]").exists()).toBe(true);
    expect(document.activeElement).toBe(verify.get("#verify-new-email").element);
    verify.unmount();
  });

  it("shows Melanjutkan... only on the tapped guest handoff button (F10)", async () => {
    const wrapper = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: { date: upcomingDate, time: "14:00", guests: 1, notes: null },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a19",
        accountState: "guest",
        availabilityEnabled: false,
      },
    });

    const registerBtn = wrapper.get("[data-booking-handoff-register]");
    const loginBtn = wrapper.get("[data-booking-handoff-login]");

    await loginBtn.trigger("click");
    await flushPromises();
    expect(loginBtn.text().trim()).toBe("Melanjutkan...");
    expect(registerBtn.text().trim()).toBe("Buat akun & lanjutkan");
    expect(registerBtn.attributes("disabled")).toBeDefined();
    expect(loginBtn.attributes("disabled")).toBeDefined();

    inertia.calls.at(-1)?.options?.onFinish?.();
    await flushPromises();

    await registerBtn.trigger("click");
    await flushPromises();
    expect(registerBtn.text().trim()).toBe("Melanjutkan...");
    expect(loginBtn.text().trim()).toBe("Sudah punya akun? Masuk");
    wrapper.unmount();
  });

  it("reuses localized auth.verify.resendCooldown inside Booking unverified gate (F14)", async () => {
    vi.useFakeTimers();
    inertia.page.props.auth.user = {
      name: "Sari",
      email: "sari@example.test",
      phone: "081234567890",
      email_verified_at: null,
    };

    const wrapper = mount(Booking, {
      props: {
        packages: [nezukoPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a20",
        accountState: "unverified",
        availabilityEnabled: false,
      },
    });

    await wrapper.get("[data-booking-resend-inline]").trigger("click");
    inertia.calls.at(-1)?.options?.onSuccess?.();
    await flushPromises();

    expect(wrapper.get("[data-booking-resend-inline]").text().trim()).toBe(
      "Kirim ulang dalam 60 dtk",
    );
    expect(wrapper.get("[data-booking-resend-inline]").text()).not.toContain(
      "60s",
    );
    wrapper.unmount();
  });

  it("displays confirmed 1-line package comparison descriptors on /booking cards (F25)", () => {
    const idWrapper = mount(Booking, {
      props: {
        packages: [nezukoPackage, vipPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a21",
        accountState: "guest",
        availabilityEnabled: false,
      },
    });
    const descsId = idWrapper
      .findAll("[data-booking-package-desc]")
      .map((el) => el.text());
    expect(descsId).toEqual([
      `Nezuko ${translations.id["menu.comparison.standard"]}`,
      `Nezuko VIP ${translations.id["menu.comparison.vip"]}`,
    ]);
    idWrapper.unmount();

    inertia.page.props.locale = "en";
    const enWrapper = mount(Booking, {
      props: {
        packages: [nezukoPackage, vipPackage],
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a22",
        accountState: "guest",
        availabilityEnabled: false,
      },
    });
    const descsEn = enWrapper
      .findAll("[data-booking-package-desc]")
      .map((el) => el.text());
    expect(descsEn).toEqual([
      `Nezuko ${translations.en["menu.comparison.standard"]}`,
      `Nezuko VIP ${translations.en["menu.comparison.vip"]}`,
    ]);
    enWrapper.unmount();
  });

  it("omits hidden sr-only img downloads from PackageMenuCard (F26)", () => {
    for (const variant of ["full", "compact"] as const) {
      const card = mount(PackageMenuCard, {
        props: { servicePackage: nezukoPackage, variant },
      });
      expect(card.find("img").exists()).toBe(false);
      card.unmount();
    }
    expect(readText("resources/js/components/PackageMenuCard.vue")).not.toContain(
      "applyImageFallback",
    );
  });

  it("renders VerifyEmail changeForm transport error directly above its submit button and clears it properly (F35)", async () => {
    inertia.page.props.auth.user = {
      name: "Sari",
      email: "sari@example.test",
      phone: "081234567890",
      email_verified_at: null,
    };

    const wrapper = mount(VerifyEmail);
    await wrapper.get("[data-verify-change-email]").trigger("click");
    await wrapper.get("#verify-new-email").setValue("baru@example.test");
    await wrapper.get("#verify-password").setValue("calmspa99");
    await wrapper.get("[data-verify-change-form]").trigger("submit");

    expect(
      inertia.calls.at(-1)?.options?.onNetworkError?.(new Error("offline")),
    ).toBe(false);
    await flushPromises();

    const changeForm = wrapper.get("[data-verify-change-form]");
    const alert = changeForm.get("[data-verify-change-error]");
    const submitBtn = changeForm.get('button[type="submit"]');
    expect(alert.text()).toBe(translations.id["auth.verify.changeError"]);
    expect(alert.element.nextElementSibling).toBe(submitBtn.element);
    expect(wrapper.findAll('[role="alert"]')).toHaveLength(1);

    // Cleared on input (clearChangeError).
    await wrapper.get("#verify-new-email").trigger("input");
    await flushPromises();
    expect(wrapper.find("[data-verify-change-error]").exists()).toBe(false);

    // Trigger again and confirm closeChange + openChange clears it.
    await wrapper.get("[data-verify-change-form]").trigger("submit");
    inertia.calls.at(-1)?.options?.onNetworkError?.(new Error("offline"));
    await flushPromises();
    expect(wrapper.find("[data-verify-change-error]").exists()).toBe(true);

    await changeForm.get("button.verify-link").trigger("click");
    await flushPromises();
    await wrapper.get("[data-verify-change-email]").trigger("click");
    await flushPromises();
    expect(wrapper.find("[data-verify-change-error]").exists()).toBe(false);
    wrapper.unmount();
  });

  it("upgrades interactive control borders and :focus-visible outlines across customer stylesheets (F3, F4, F17)", () => {
    const legacyCss = readText("resources/css/legacy.css");
    const menuCss = readText("resources/css/menu.css");
    const homeVue = readText("resources/js/pages/Home.vue");
    const dtpVue = readText(
      "resources/js/components/booking/DateTimePicker.vue",
    );
    const bookingVue = readText("resources/js/pages/Booking.vue");

    expect(legacyCss).toMatch(/\.lang-toggle\s*\{[^}]*var\(--field-border\)/s);
    expect(legacyCss).toMatch(
      /\.header-account-link__pill\s*\{[^}]*var\(--field-border\)/s,
    );
    expect(legacyCss).toMatch(
      /\.site-header--overlay:not\(\.scrolled\)\s+\.nav\s+\.btn--ghost\s*\{[^}]*border-color:\s*var\(--field-border\)/s,
    );
    expect(legacyCss).not.toMatch(/\.field input:focus[^}]*outline:\s*none/s);
    expect(legacyCss).toMatch(
      /\.field input:focus-visible[^{]*\{[^}]*outline:\s*2px solid var\(--rose-strong\);[^}]*outline-offset:\s*2px;/s,
    );

    expect(menuCss).toMatch(
      /\.package-configurator\s*\{[^}]*--config-control-border:\s*var\(--field-border\)/s,
    );
    expect(menuCss).toMatch(
      /\.package-configurator__group button\s*\{[^}]*var\(--config-control-border\)/s,
    );
    expect(menuCss).toMatch(
      /\.booking-arrival__map-toggle\s*\{[^}]*var\(--field-border\)/s,
    );

    expect(homeVue).toMatch(
      /\.home-visit__map-toggle\s*\{[^}]*var\(--field-border\)/s,
    );

    expect(dtpVue).toMatch(
      /\.dtp--site\s*\{[^}]*--dtp-control-border:\s*var\(--field-border\)/s,
    );
    for (const selector of [
      "\\.dtp__nav",
      "\\.dtp__day--full",
      "\\.dtp__today",
      "\\.dtp__slot",
      "\\.dtp__band-tabs",
    ]) {
      expect(dtpVue).toMatch(
        new RegExp(`${selector}\\s*\\{[^}]*var\\(--dtp-control-border\\)`, "s"),
      );
    }

    expect(bookingVue).toMatch(
      /\.bk-form \.field \.bk-package\s*\{[^}]*var\(--field-border\)/s,
    );
    expect(bookingVue).not.toMatch(
      /\.bk-form \.field input:focus[^}]*outline:\s*none/s,
    );
    expect(bookingVue).toMatch(
      /\.bk-form \.field input:not\(\[type="radio"\]\):focus-visible[^{]*\{[^}]*outline:\s*2px solid var\(--rose-strong\);[^}]*outline-offset:\s*2px;/s,
    );
  });
});
