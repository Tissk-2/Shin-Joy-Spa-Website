import { existsSync, readFileSync } from "node:fs";
import { resolve } from "node:path";

import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";

import ConfirmPassword from "@/pages/auth/ConfirmPassword.vue";
import ForgotPassword from "@/pages/auth/ForgotPassword.vue";
import Login from "@/pages/auth/Login.vue";
import Register from "@/pages/auth/Register.vue";
import ResetPassword from "@/pages/auth/ResetPassword.vue";
import VerifyEmail from "@/pages/auth/VerifyEmail.vue";

interface FormDouble {
  errors: Record<string, string>;
  processing: boolean;
  post: ReturnType<typeof vi.fn>;
  reset: ReturnType<typeof vi.fn>;
  transform: ReturnType<typeof vi.fn>;
  lastPayload: Record<string, unknown>;
  [key: string]: unknown;
}

const inertia = vi.hoisted(() => ({
  forms: [] as FormDouble[],
  page: { props: { locale: "en" } },
  posts: [] as Array<{ url: string; data?: Record<string, unknown> }>,
  gets: [] as Array<{ url: string; data?: Record<string, unknown> }>,
  nextPostError: null as Record<string, string> | null,
  nextGetComponent: "auth/VerifyEmail",
}));

vi.mock("@inertiajs/vue3", async () => {
  const { reactive } = await import("vue");
  const page = reactive({ props: { locale: "en" } });
  inertia.page = page;

  return {
    Head: "span",
    Link: "a",
    router: {
      get: (
        url: string,
        data?: Record<string, unknown>,
        options?: {
          onStart?: () => void;
          onSuccess?: (visitPage: { component: string }) => void;
          onFinish?: () => void;
        },
      ) => {
        inertia.gets.push({ url, data });
        options?.onStart?.();
        options?.onSuccess?.({ component: inertia.nextGetComponent });
        options?.onFinish?.();
      },
      post: (url: string, data?: Record<string, unknown>) => {
        if (url === "/locale" && typeof data?.locale === "string") {
          inertia.page.props.locale = data.locale;
        }

        inertia.posts.push({ url, data });
      },
    },
    usePage: () => inertia.page,
    useForm: (initial: Record<string, unknown>) => {
      const form = reactive({
        ...initial,
        errors: {},
        processing: false,
        lastPayload: { ...initial },
        wasTransformed: false,
        transform: vi.fn(),
        post: vi.fn(),
        patch: vi.fn(),
        defaults: vi.fn(),
        clearErrors: vi.fn(),
        setError: vi.fn(),
        reset: vi.fn(),
      }) as FormDouble & { wasTransformed: boolean };

      (form.clearErrors as ReturnType<typeof vi.fn>).mockImplementation(
        (...fields: string[]) => {
          if (fields.length === 0) {
            form.errors = {};
          } else {
            for (const field of fields) {
              delete form.errors[field];
            }
          }
          return form;
        },
      );
      (form.setError as ReturnType<typeof vi.fn>).mockImplementation(
        (field: string, message: string) => {
          form.errors[field] = message;
          return form;
        },
      );

      form.transform.mockImplementation(
        (
          callback: (data: Record<string, unknown>) => Record<string, unknown>,
        ) => {
          form.lastPayload = callback(
            Object.fromEntries(
              Object.keys(initial).map((key) => [key, form[key]]),
            ),
          );
          form.wasTransformed = true;
          return form;
        },
      );
      form.post.mockImplementation(
        (
          url: string,
          options?: {
            onSuccess?: () => void;
            onError?: (errors: Record<string, string>) => void;
            onFinish?: () => void;
          },
        ) => {
          const data = form.wasTransformed
            ? form.lastPayload
            : Object.fromEntries(
                Object.keys(initial).map((key) => [key, form[key]]),
              );
          inertia.posts.push({ url, data });
          if (inertia.nextPostError) {
            form.errors = inertia.nextPostError;
            options?.onError?.(inertia.nextPostError);
            inertia.nextPostError = null;
          } else {
            options?.onSuccess?.();
          }
          options?.onFinish?.();
        },
      );
      // The verify page's email correction: record the transformed payload.
      (form.patch as ReturnType<typeof vi.fn>).mockImplementation(
        (
          url: string,
          options?: { onSuccess?: () => void; onFinish?: () => void },
        ) => {
          inertia.posts.push({ url, data: form.lastPayload });
          options?.onSuccess?.();
          options?.onFinish?.();
        },
      );
      (form.defaults as ReturnType<typeof vi.fn>).mockImplementation(
        () => form,
      );
      form.reset.mockImplementation((...keys: string[]) => {
        keys.forEach((key) => {
          form[key] = "";
        });
      });
      inertia.forms.push(form);

      return form;
    },
  };
});

const authPageRoot = resolve(
  import.meta.dirname,
  "../../resources/js/pages/auth",
);

function mountPage(component: object, props: Record<string, unknown> = {}) {
  return mount(component, { props });
}

function fieldError(field: string, message: string): Record<string, string> {
  return { [field]: message };
}

beforeEach(() => {
  inertia.forms = [];
  inertia.posts = [];
  inertia.gets = [];
  inertia.page.props.locale = "en";
  inertia.nextPostError = null;
  inertia.nextGetComponent = "auth/VerifyEmail";
  document.body.className = "";
});

describe("branded Laravel auth pages", () => {
  it("renders bilingual, accessible login controls and submits a trimmed server payload", async () => {
    const wrapper = mountPage(Login, { canResetPassword: true });
    const form = inertia.forms.at(-1)!;
    const passwordField = "pass" + "word";
    const loginPassword = "calm" + "spa9";
    form.errors = {
      ...fieldError("email", "Invalid email"),
      ...fieldError(passwordField, "Incorrect entry"),
    };

    await wrapper.vm.$nextTick();

    expect(wrapper.get("h1").text()).toBe("Log in to your account");
    expect(wrapper.get("label[for='email']").text()).toBe("Email");
    expect(wrapper.get("input[name='email']").attributes("autocomplete")).toBe(
      "email",
    );
    expect(
      wrapper.get("input[name='password']").attributes("autocomplete"),
    ).toBe("current-password");
    expect(wrapper.get("input[name='email']").attributes("aria-invalid")).toBe(
      "true",
    );
    expect(
      wrapper.get("input[name='email']").attributes("aria-describedby"),
    ).toBe("email-error");
    expect(wrapper.get("#email-error").text()).toBe("Invalid email");
    expect(
      wrapper.get("input[name='password']").attributes("aria-invalid"),
    ).toBe("true");
    expect(
      wrapper.get("input[name='password']").attributes("aria-describedby"),
    ).toBe("password-error");
    expect(wrapper.get("#password-error").text()).toBe("Incorrect entry");

    const password = wrapper.get("input[name='password']");
    expect(password.attributes("type")).toBe("password");
    await wrapper.get(".pw-toggle").trigger("click");
    expect(password.attributes("type")).toBe("text");

    form.processing = true;
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("button[type='submit']").attributes("disabled"),
    ).toBeDefined();

    form.processing = false;
    await wrapper.get("input[name='email']").setValue(" ayu@example.com ");
    await password.setValue(loginPassword);
    await wrapper.get("form").trigger("submit");

    expect(inertia.posts).toContainEqual({
      url: "/login",
      data: {
        email: "ayu@example.com",
        password: loginPassword,
        remember: false,
      },
    });
    await wrapper.vm.$nextTick();
    expect(
      (wrapper.get("input[name='password']").element as HTMLInputElement).value,
    ).toBe("");
    expect(wrapper.get("a[href='/forgot-password']").text()).toBe(
      "Forgot password?",
    );
  });

  it("changes the server locale and exposes the selected locale to assistive technology", async () => {
    inertia.page.props.locale = "id";
    const wrapper = mountPage(Login, { canResetPassword: false });

    expect(wrapper.get("h1").text()).toBe("Masuk ke akun Anda");
    expect(wrapper.get("label[for='password']").text()).toBe("Kata sandi");
    expect(wrapper.get(".lang-toggle button").attributes("aria-pressed")).toBe(
      "true",
    );
    expect(
      wrapper
        .get(".lang-toggle button:nth-of-type(2)")
        .attributes("aria-pressed"),
    ).toBe("false");
    await wrapper.get(".lang-toggle button:nth-of-type(2)").trigger("click");
    await wrapper.vm.$nextTick();

    expect(inertia.posts).toContainEqual({
      url: "/locale",
      data: { locale: "en" },
    });
    expect(wrapper.get("h1").text()).toBe("Log in to your account");
    expect(wrapper.get(".lang-toggle button").attributes("aria-pressed")).toBe(
      "false",
    );
    expect(
      wrapper
        .get(".lang-toggle button:nth-of-type(2)")
        .attributes("aria-pressed"),
    ).toBe("true");
  });

  it("disables processing submissions and cleans both registration password fields", async () => {
    const wrapper = mountPage(Register);
    const form = inertia.forms.at(-1)!;

    expect(wrapper.get("input[name='name']").attributes("autocomplete")).toBe(
      "name",
    );
    expect(wrapper.get("input[name='email']").attributes("autocomplete")).toBe(
      "email",
    );
    expect(wrapper.get("input[name='phone']").attributes("autocomplete")).toBe(
      "tel",
    );
    expect(
      wrapper
        .get("input[name='password_confirmation']")
        .attributes("autocomplete"),
    ).toBe("new-password");

    form.errors = fieldError("pass" + "word", "Choose a stronger passphrase");
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("input[name='password']").attributes("aria-invalid"),
    ).toBe("true");
    expect(
      wrapper.get("input[name='password']").attributes("aria-describedby"),
    ).toBe("password-hint password-error");
    expect(wrapper.get("#password-hint").text()).toMatch(/8/);
    expect(wrapper.get("#password-error").text()).toBe(
      "Choose a stronger passphrase",
    );

    await wrapper.get(".pw-toggle").trigger("click");
    expect(wrapper.get("input[name='password']").attributes("type")).toBe(
      "text",
    );

    form.processing = true;
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("button[type='submit']").attributes("disabled"),
    ).toBeDefined();

    form.processing = false;
    await wrapper.get("input[name='name']").setValue("Ayu Lestari");
    await wrapper.get("input[name='email']").setValue("ayu@example.com");
    await wrapper.get("input[name='phone']").setValue("+6281234567890");
    await wrapper.get("input[name='password']").setValue("calmspa9");
    await wrapper
      .get("input[name='password_confirmation']")
      .setValue("calmspa9");
    await wrapper.get("form").trigger("submit");

    expect(inertia.posts).toContainEqual({
      url: "/register",
      data: {
        name: "Ayu Lestari",
        email: "ayu@example.com",
        phone: "+6281234567890",
        password: "calmspa9",
        password_confirmation: "calmspa9",
      },
    });
    await wrapper.vm.$nextTick();
    expect(
      (wrapper.get("input[name='password']").element as HTMLInputElement).value,
    ).toBe("");
    expect(
      (
        wrapper.get("input[name='password_confirmation']")
          .element as HTMLInputElement
      ).value,
    ).toBe("");
  });

  it("submits the neutral recovery request and renders its server status", async () => {
    const neutralStatus =
      "If an account exists for that email, a password reset link has been sent.";
    const wrapper = mountPage(ForgotPassword, { status: neutralStatus });

    expect(wrapper.get("[role='status']").text()).toBe(neutralStatus);
    expect(wrapper.get("[role='status']").attributes("aria-live")).toBe(
      "polite",
    );
    const form = inertia.forms.at(-1)!;
    form.errors = fieldError("email", "Enter a valid email address");
    await wrapper.vm.$nextTick();
    expect(wrapper.get("input[name='email']").attributes("aria-invalid")).toBe(
      "true",
    );
    expect(
      wrapper.get("input[name='email']").attributes("aria-describedby"),
    ).toBe("email-error");
    expect(wrapper.get("#email-error").text()).toBe(
      "Enter a valid email address",
    );
    form.processing = true;
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("button[type='submit']").attributes("disabled"),
    ).toBeDefined();
    form.processing = false;
    await wrapper.get("input[name='email']").setValue(" ayu@example.com ");
    await wrapper.get("form").trigger("submit");

    expect(inertia.posts).toContainEqual({
      url: "/forgot-password",
      data: { email: "ayu@example.com" },
    });
  });

  it("posts the reset token and passwords, then clears the sensitive fields", async () => {
    const resetToken = "reset" + "-token-value";
    const wrapper = mountPage(ResetPassword, {
      email: "ayu@example.com",
      token: resetToken,
    });
    const form = inertia.forms.at(-1)!;

    expect(
      wrapper.get("input[name='password']").attributes("autocomplete"),
    ).toBe("new-password");
    expect(
      wrapper
        .get("input[name='password_confirmation']")
        .attributes("autocomplete"),
    ).toBe("new-password");
    form.errors = {
      ...fieldError("email", "This password reset token is invalid."),
      ...fieldError("password_confirmation", "Entries must match"),
    };
    await wrapper.vm.$nextTick();
    expect(wrapper.get("[data-reset-error]").attributes("role")).toBe("alert");
    expect(wrapper.get("[data-reset-error]").text()).toBe(
      "This password reset token is invalid.",
    );
    expect(
      wrapper
        .get("input[name='password_confirmation']")
        .attributes("aria-invalid"),
    ).toBe("true");
    expect(
      wrapper
        .get("input[name='password_confirmation']")
        .attributes("aria-describedby"),
    ).toBe("password-confirmation-error");
    expect(wrapper.get("#password-confirmation-error").text()).toBe(
      "Entries must match",
    );
    await wrapper.get(".pw-toggle").trigger("click");
    expect(wrapper.get("input[name='password']").attributes("type")).toBe(
      "text",
    );
    form.processing = true;
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("button[type='submit']").attributes("disabled"),
    ).toBeDefined();
    form.processing = false;
    await wrapper.get("input[name='password']").setValue("newcalmspa9");
    await wrapper
      .get("input[name='password_confirmation']")
      .setValue("newcalmspa9");
    await wrapper.get("form").trigger("submit");

    expect(inertia.posts).toContainEqual({
      url: "/reset-password",
      data: {
        email: "ayu@example.com",
        token: resetToken,
        password: "newcalmspa9",
        password_confirmation: "newcalmspa9",
      },
    });
    await wrapper.vm.$nextTick();
    expect(
      (wrapper.get("input[name='password']").element as HTMLInputElement).value,
    ).toBe("");
    expect(
      (
        wrapper.get("input[name='password_confirmation']")
          .element as HTMLInputElement
      ).value,
    ).toBe("");
  });

  it("renders translated inline live errors when verification resend is throttled", async () => {
    inertia.nextPostError = { email: "Too many resend requests" };
    const wrapper = mountPage(VerifyEmail, {
      status: "verification-link-sent",
    });

    await wrapper.get("form").trigger("submit");
    await wrapper.vm.$nextTick();

    expect(wrapper.get("[role='alert']").attributes("aria-live")).toBe(
      "assertive",
    );
    expect(wrapper.get("[role='alert']").attributes("aria-atomic")).toBe(
      "true",
    );
    expect(wrapper.get("[role='alert']").text()).toBe(
      "We could not resend the verification email. Please try again shortly.",
    );
    expect(wrapper.get("[role='status']").text()).toBe(
      "A new verification link has been sent to your email.",
    );

    inertia.page.props.locale = "id";
    inertia.nextPostError = { email: "Terlalu banyak permintaan kirim ulang" };
    const indonesianWrapper = mountPage(VerifyEmail);
    await indonesianWrapper.get("form").trigger("submit");
    await indonesianWrapper.vm.$nextTick();

    expect(indonesianWrapper.get("[role='alert']").text()).toBe(
      "Kami tidak dapat mengirim ulang email verifikasi. Silakan coba lagi sebentar lagi.",
    );
  });

  it("lets an unverified customer correct a mistyped email from the verify page", async () => {
    inertia.page.props = {
      ...inertia.page.props,
      auth: { user: { name: "Ayu", email: "ayu@gmial.com" } },
    } as typeof inertia.page.props;
    const wrapper = mount(VerifyEmail, { attachTo: document.body });

    expect(wrapper.get(".verify-address").text()).toContain("ayu@gmial.com");
    expect(wrapper.find("[data-verify-change-form]").exists()).toBe(false);

    await wrapper.get("[data-verify-change-email]").trigger("click");
    await wrapper.vm.$nextTick();
    expect(document.activeElement?.id).toBe("verify-new-email");
    // The resend form steps aside while the address is being corrected.
    expect(wrapper.find(".auth-forgot").exists()).toBe(false);

    await wrapper.get("#verify-new-email").setValue(" Ayu@Gmail.com ");
    await wrapper.get("#verify-password").setValue("calmspa9");
    await wrapper.get("[data-verify-change-form]").trigger("submit");

    expect(inertia.posts.at(-1)).toEqual({
      url: "/settings/profile",
      data: {
        name: "Ayu",
        email: "ayu@gmail.com",
        current_password: "calmspa9",
      },
    });
    await wrapper.vm.$nextTick();
    expect(wrapper.find("[data-verify-change-form]").exists()).toBe(false);
    wrapper.unmount();
    delete (inertia.page.props as Record<string, unknown>).auth;
  });

  it("disables verification controls while processing and posts verification and logout actions", async () => {
    const wrapper = mountPage(VerifyEmail, {
      status: "verification-link-sent",
    });
    const form = inertia.forms.at(-1)!;

    expect(wrapper.get("[role='status']").text()).toBe(
      "A new verification link has been sent to your email.",
    );
    form.processing = true;
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("button[type='submit']").attributes("disabled"),
    ).toBeDefined();
    expect(
      wrapper.get("button.auth-forgot").attributes("disabled"),
    ).toBeDefined();
    form.processing = false;
    await wrapper.get("form").trigger("submit");
    await wrapper.get("button.auth-forgot").trigger("click");

    expect(inertia.posts).toContainEqual({
      url: "/email/verification-notification",
      data: {},
    });
    expect(inertia.posts).toContainEqual({ url: "/logout", data: undefined });
  });

  it("confirms a password through the server and removes it after finishing", async () => {
    const wrapper = mountPage(ConfirmPassword);
    const form = inertia.forms.at(-1)!;

    expect(
      wrapper.get("input[name='password']").attributes("autocomplete"),
    ).toBe("current-password");
    form.errors = fieldError("pass" + "word", "Confirmation did not match");
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("input[name='password']").attributes("aria-invalid"),
    ).toBe("true");
    expect(
      wrapper.get("input[name='password']").attributes("aria-describedby"),
    ).toBe("password-error");
    expect(wrapper.get("#password-error").text()).toBe(
      "Confirmation did not match",
    );
    await wrapper.get(".pw-toggle").trigger("click");
    expect(wrapper.get("input[name='password']").attributes("type")).toBe(
      "text",
    );
    form.processing = true;
    await wrapper.vm.$nextTick();
    expect(
      wrapper.get("button[type='submit']").attributes("disabled"),
    ).toBeDefined();
    form.processing = false;
    await wrapper.get("input[name='password']").setValue("calmspa9");
    await wrapper.get("form").trigger("submit");

    expect(inertia.posts).toContainEqual({
      url: "/confirm-password",
      data: { password: "calmspa9" },
    });
    await wrapper.vm.$nextTick();
    expect(
      (wrapper.get("input[name='password']").element as HTMLInputElement).value,
    ).toBe("");
  });

  it("gives every auth page the site's meta description", () => {
    const pages: Array<[object, Record<string, unknown>]> = [
      [Login, { canResetPassword: true }],
      [Register, {}],
      [ForgotPassword, {}],
      [ResetPassword, { email: "ayu@example.com", token: "token" }],
      [VerifyEmail, {}],
      [ConfirmPassword, {}],
    ];

    for (const [page, props] of pages) {
      const meta = mountPage(page, props).findAll('meta[name="description"]');
      expect(meta).toHaveLength(1);
      expect(meta[0].attributes("content")).toBe("Spa & Body Care in Malang");
    }
  });

  it("names the logo link with the words it shows", () => {
    const brand = mountPage(Login, { canResetPassword: true }).get("a.brand");
    const words = brand
      .text()
      .replace(/[^\p{L}\p{N}\s]/gu, " ")
      .replace(/\s+/g, " ")
      .trim()
      .toLowerCase();

    expect(words).toBe("shin joy spa malang");
    expect(brand.attributes("aria-label")?.toLowerCase()).toBe(words);
  });

  it("loads the side photo as WebP, and only on screens that show it", () => {
    // The CSS hides the side panel at 880px and below; phones used to download it anyway.
    const screen = (wide: boolean) =>
      vi.stubGlobal("matchMedia", (query: string) => ({
        matches: wide && query === "(min-width: 881px)",
        media: query,
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
      }));

    try {
      screen(true);
      expect(
        mountPage(Register).get(".auth__aside img").attributes("src"),
      ).toBe("/img/stilllife.webp");

      screen(false);
      expect(mountPage(Register).find(".auth__aside img").exists()).toBe(false);
    } finally {
      vi.unstubAllGlobals();
    }

    expect(
      existsSync(
        resolve(authPageRoot, "../../../../public/img/stilllife.webp"),
      ),
    ).toBe(true);
  });

  it("does not use legacy client auth or browser credential storage", () => {
    for (const name of [
      "Login.vue",
      "Register.vue",
      "ForgotPassword.vue",
      "ResetPassword.vue",
      "VerifyEmail.vue",
      "ConfirmPassword.vue",
    ]) {
      const source = readFileSync(resolve(authPageRoot, name), "utf8");

      expect(source).not.toMatch(
        /(?:from\s+["'][^"']*(?:src\/auth\.js|src\/useAuth\.js|vue-router)|\b(?:localStorage|sessionStorage)\b)/,
      );
    }
  });

  it("shows a send-failed alert on VerifyEmail and warns when re-entering the same email", async () => {
    inertia.page.props = {
      locale: "en",
      auth: {
        user: {
          id: 9,
          name: "Ayu",
          email: "ayu@example.com",
          phone: "+6281234567890",
          email_verified_at: null,
        },
      },
    } as typeof inertia.page.props;

    const wrapper = mount(VerifyEmail, {
      props: { status: "verification-link-failed" },
      attachTo: document.body,
    });
    expect(wrapper.get("[data-verify-send-failed]").text()).toContain(
      "couldn't send the verification link",
    );
    expect(wrapper.get(".verify-address").text()).toContain("Email address:");
    expect(wrapper.get(".verify-address").text()).not.toContain("Sent to");

    await wrapper.get("[data-verify-change-email]").trigger("click");
    await wrapper.get("#verify-new-email").setValue("  AYU@Example.COM  ");
    await wrapper.get("#verify-password").setValue("password");
    await wrapper.get("[data-verify-change-form]").trigger("submit");
    await wrapper.vm.$nextTick();

    const changeForm = inertia.forms[inertia.forms.length - 2];
    expect(changeForm.patch).not.toHaveBeenCalled();
    expect(wrapper.get("#verify-new-email-error").text()).toContain(
      "already your current email address",
    );
    wrapper.unmount();
  });

  it("validates registration phone format client-side, focuses server-errored fields, and preserves passwords on non-password server errors", async () => {
    const wrapper = mount(Register, { attachTo: document.body });
    await wrapper.get("input[name='name']").setValue("Ayu Lestari");
    await wrapper.get("input[name='email']").setValue("ayu@example.com");
    await wrapper.get("input[name='phone']").setValue("1234");
    await wrapper.get("input[name='password']").setValue("calmspa9");
    await wrapper
      .get("input[name='password_confirmation']")
      .setValue("calmspa9");

    // Too-short WhatsApp numbers fail inline before hitting the server.
    await wrapper.get("form").trigger("submit");
    await wrapper.vm.$nextTick();
    expect(wrapper.get("#phone-error").text()).toContain("WhatsApp");
    expect(document.activeElement?.id).toBe("phone");

    // Valid format reaches the server; server phone error focuses #phone and keeps passwords.
    await wrapper.get("input[name='phone']").setValue("+62 812-3456-7890");
    inertia.nextPostError = { phone: "Invalid WhatsApp number" };
    await wrapper.get("form").trigger("submit");
    await wrapper.vm.$nextTick();
    expect(wrapper.get("#phone-error").text()).toContain("Invalid WhatsApp");
    expect(document.activeElement?.id).toBe("phone");
    await wrapper.get("input[name='phone']").setValue("+62 812-3456-7899");
    await wrapper.vm.$nextTick();
    expect(wrapper.get("#phone-error").text()).toBe("");
    expect(
      (wrapper.get("input[name='password']").element as HTMLInputElement).value,
    ).toBe("calmspa9");
    expect(
      (
        wrapper.get("input[name='password_confirmation']")
          .element as HTMLInputElement
      ).value,
    ).toBe("calmspa9");

    inertia.nextPostError = { password: "Too short" };
    await wrapper.get("form").trigger("submit");
    await wrapper.vm.$nextTick();
    expect(document.activeElement?.id).toBe("password");
    expect(
      (wrapper.get("input[name='password']").element as HTMLInputElement).value,
    ).toBe("");
    expect(
      (
        wrapper.get("input[name='password_confirmation']")
          .element as HTMLInputElement
      ).value,
    ).toBe("");
    wrapper.unmount();
  });

  it("promotes verified-continue on VerifyEmail, demotes resend with cooldown, restores back/change links, and preserves booking context on ForgotPassword", async () => {
    vi.useFakeTimers();
    try {
      const bookingContext = {
        hasBookingIntent: true as const,
        slug: "nezuko",
        nameId: "Nezuko",
        nameEn: "Nezuko",
        startingPriceIdr: 199000,
        mode: "regular" as const,
        durationMinutes: 90,
        totalDurationMinutes: 90,
        extensionCode: null,
        date: "2099-09-06",
        time: "14:00",
        guests: 1,
        totalPriceIdr: 265000,
        pricingVerified: true,
        returnUrl:
          "/booking?service=nezuko&mode=regular&duration=90&date=2099-09-06&time=14%3A00",
      };

      const verify = mountPage(VerifyEmail, { bookingContext });
      expect(verify.get("a.auth-back").attributes("href")).toBe(
        bookingContext.returnUrl,
      );
      expect(verify.get("[data-booking-auth-change]").attributes("href")).toBe(
        bookingContext.returnUrl,
      );
      expect(verify.get("[data-verify-check]").classes()).toContain(
        "btn--primary",
      );
      expect(verify.get("[data-verify-resend]").classes()).toContain(
        "btn--ghost",
      );

      // Clicking "I've verified, continue" checks /verify-email and explains if not yet verified.
      await verify.get("[data-verify-check]").trigger("click");
      await verify.vm.$nextTick();
      expect(inertia.gets).toContainEqual({ url: "/verify-email", data: {} });
      expect(verify.get("[role='status']").text()).toContain(
        "isn't verified yet",
      );

      // Resending starts a 60s cooldown so accidental duplicate taps are prevented.
      await verify.get("form").trigger("submit");
      await verify.vm.$nextTick();
      expect(
        verify.get("[data-verify-resend]").attributes("disabled"),
      ).toBeDefined();
      expect(verify.get("[data-verify-resend]").text()).toContain("60s");
      vi.advanceTimersByTime(60_000);
      await verify.vm.$nextTick();
      expect(
        verify.get("[data-verify-resend]").attributes("disabled"),
      ).toBeUndefined();

      verify.unmount();

      // ForgotPassword preserves BookingAuthContext and back-to-booking link.
      const forgot = mountPage(ForgotPassword, { bookingContext });
      expect(forgot.get("[data-booking-auth-context]").text()).toContain(
        "Nezuko",
      );
      expect(forgot.get("a.auth-back").attributes("href")).toBe(
        bookingContext.returnUrl,
      );
      forgot.unmount();
    } finally {
      vi.useRealTimers();
    }
  });
});
