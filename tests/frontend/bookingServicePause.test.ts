import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import AdminLayout from "@/layouts/admin/AdminLayout.vue";
import Booking from "@/pages/Booking.vue";
import type { AdminBookingServiceStatusData, Locale } from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/admin",
    props: {
      auth: {
        user: {
          id: 1,
          name: "Rani Kusuma",
          email: "rani@shinjoy.test",
          phone: "+62 812-0000-0000",
          email_verified_at: "2026-09-01T00:00:00Z",
        },
        canAccessAdmin: true,
        isOwner: false,
      },
      locale: "id" as Locale,
      flash: {},
      catalog: { packages: [] },
      adminNav: { pendingBookings: 0 },
      adminBookingService: null as AdminBookingServiceStatusData | null,
    },
  },
  patches: [] as Array<{
    url: string;
    data: Record<string, unknown>;
    options: Record<string, unknown>;
  }>,
}));

vi.mock("@inertiajs/vue3", async () => {
  const { reactive } = await import("vue");
  const page = reactive(inertia.page);
  inertia.page = page;

  return {
    Head: "span",
    Link: {
      props: ["href"],
      template: '<a :href="href"><slot /></a>',
    },
    router: {
      get: vi.fn(),
      post: vi.fn(),
      patch: vi.fn(
        (
          url: string,
          data: Record<string, unknown>,
          options: Record<string, unknown> = {},
        ) => {
          inertia.patches.push({ url, data, options });
          (options.onSuccess as (() => void) | undefined)?.();
          (options.onFinish as (() => void) | undefined)?.();
        },
      ),
      on: vi.fn(() => () => {}),
    },
    useForm: vi.fn((initial: Record<string, unknown>) =>
      reactive({
        ...initial,
        errors: {},
        hasErrors: false,
        processing: false,
        transform: vi.fn().mockReturnThis(),
        post: vi.fn(),
        patch: vi.fn(),
        clearErrors: vi.fn(),
      }),
    ),
    usePage: () => inertia.page,
  };
});

describe("online booking pause UI", () => {
  beforeEach(() => {
    inertia.patches.length = 0;
    inertia.page.props.locale = "id";
    inertia.page.props.adminBookingService = null;
  });

  afterEach(() => {
    document.body.innerHTML = "";
  });

  it("shows the temporarily closed state with optional note on /booking and hides the booking form", () => {
    inertia.page.url = "/booking";
    const wrapper = mount(Booking, {
      props: {
        packages: [],
        selection: { service: "", mode: "", duration: null, extension: "" },
        submissionKey: "00000000-0000-4000-8000-000000000001",
        accountState: "verified",
        bookingService: {
          isPaused: true,
          reason: "Libur Hari Raya, buka kembali 15 April.",
          pausedAt: "2026-09-06T02:00:00Z",
        },
      },
      global: {
        stubs: {
          MainLayout: { template: "<div><slot /></div>" },
        },
      },
    });

    expect(wrapper.find("[data-booking-closed]").exists()).toBe(true);
    expect(wrapper.find("[data-booking-closed-reason]").text()).toContain(
      "Libur Hari Raya, buka kembali 15 April.",
    );
    expect(wrapper.find("form.bk-form").exists()).toBe(false);
    expect(wrapper.find('a[href="/services"]').exists()).toBe(true);
    expect(wrapper.find('a[href="/bookings"]').exists()).toBe(true);
    expect(wrapper.find('a[href*="wa.me"]').exists()).toBe(true);
  });

  it("shows the global pause banner in AdminLayout and lets authorized staff reopen booking", async () => {
    inertia.page.url = "/admin/bookings";
    inertia.page.props.adminBookingService = {
      isPaused: true,
      reason: "Libur karyawan.",
      pausedAt: "2026-09-06T02:00:00Z",
      updatedByName: "Rani Kusuma",
      canToggle: true,
    };

    const wrapper = mount(AdminLayout, {
      props: { title: "Reservasi" },
      attachTo: document.body,
    });

    expect(wrapper.find("[data-booking-service-banner]").exists()).toBe(true);
    expect(wrapper.find("[data-booking-service-banner-note]").text()).toContain(
      "Libur karyawan.",
    );

    await wrapper.find("[data-resume-booking-service]").trigger("click");
    await nextTick();

    const submit = document.body.querySelector<HTMLButtonElement>(
      "[data-submit-booking-service]",
    );
    expect(submit).not.toBeNull();
    submit?.click();
    await nextTick();

    expect(inertia.patches).toHaveLength(1);
    expect(inertia.patches[0]?.url).toBe("/admin/booking-service-status");
    expect(inertia.patches[0]?.data).toEqual({
      is_paused: false,
      reason: null,
    });

    wrapper.unmount();
  });
});
