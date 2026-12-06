import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";

import DateTimePicker from "@/components/booking/DateTimePicker.vue";
import RoomAvailability from "@/components/booking/RoomAvailability.vue";
import { buildBookingIcs } from "@/lib/calendar";
import Booking from "@/pages/Booking.vue";
import Register from "@/pages/auth/Register.vue";
import Index from "@/pages/bookings/Index.vue";
import Show from "@/pages/bookings/Show.vue";
import type {
  BookingDetailData,
  BookingReviewExpectationData,
  Locale,
  PackageData,
} from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/booking",
    props: {
      auth: {
        user: null as null | {
          id: number;
          name: string;
          email: string;
          phone: string;
          email_verified_at: string | null;
        },
        canAccessAdmin: false,
      },
      locale: "en" as Locale,
      flash: {},
      catalog: { packages: [] },
    },
  },
  routerPosts: [] as Array<{ url: string; data: Record<string, unknown> }>,
  formPosts: [] as Array<{
    url: string;
    options?: Record<string, unknown>;
  }>,
  reloads: [] as Array<{
    only?: string[];
    onFinish?: () => void;
  }>,
}));

vi.mock("@inertiajs/vue3", async () => {
  const { reactive } = await import("vue");
  const page = reactive(inertia.page);
  inertia.page = page;

  return {
    Head: "span",
    Link: "a",
    router: {
      post: vi.fn(
        (
          url: string,
          data: Record<string, unknown>,
          options?: { onFinish?: () => void },
        ) => {
          inertia.routerPosts.push({ url, data });
          options?.onFinish?.();
        },
      ),
      reload: vi.fn((options?: { only?: string[]; onFinish?: () => void }) => {
        inertia.reloads.push(options ?? {});
        options?.onFinish?.();
      }),
    },
    usePage: () => inertia.page,
    useForm: (initial: Record<string, unknown>) => {
      const form = reactive({
        ...initial,
        errors: {} as Record<string, string>,
        processing: false,
        transform: (fn: (data: Record<string, unknown>) => unknown) => {
          void fn;
          return form;
        },
        post: vi.fn((url: string, options?: Record<string, unknown>) => {
          inertia.formPosts.push({ url, options });
        }),
        clearErrors: vi.fn(),
      });
      return form;
    },
  };
});

const packages: PackageData[] = [
  {
    slug: "nezuko",
    nameId: "Nezuko",
    nameEn: "Nezuko",
    isVip: false,
    descId: "Pijat lembut.",
    descEn: "Gentle massage.",
    longId: "",
    longEn: "",
    benefitId: null,
    benefitEn: null,
    image: "/img/nezuko.jpg",
    gallery: [],
    variants: [
      { code: "n60", mode: "regular", duration: 60, price: 199000 },
      { code: "n90", mode: "regular", duration: 90, price: 265000 },
    ],
    extensions: [],
    pricingBasis: "per_person",
    minGuests: 1,
    maxGuests: 3,
    pricingVerified: true,
  },
];

const baseDetail: BookingDetailData = {
  reference: "SJ-AB23CD45",
  status: "pending",
  package: {
    slug: "nezuko",
    nameId: "Nezuko Tenang",
    nameEn: "Calm Nezuko",
    isVip: false,
  },
  treatmentMode: "regular",
  appointment: {
    date: "2099-09-06",
    time: "14:30",
    timezone: "Asia/Jakarta",
  },
  guests: 1,
  totalDurationMinutes: 90,
  totalPriceIdr: 265000,
  customer: {
    name: "Nadia Lestari",
    email: "nadia@example.test",
    phone: "+62 812-3456-7890",
  },
  base: {
    choiceCode: "n90",
    durationMinutes: 90,
    priceIdr: 265000,
  },
  extension: null,
  notes: null,
  room: "Anggrek Suite",
  paymentPreference: "at_spa",
  pricingVerified: true,
};

describe("buildBookingIcs", () => {
  it("converts Asia/Jakarta appointment times to UTC, escapes RFC 5545 text, and uses CRLF endings", () => {
    const ics = buildBookingIcs(
      {
        ...baseDetail,
        package: {
          ...baseDetail.package,
          nameId: "Nezuko, VIP; Tenang\\1",
        },
        room: "Ruang 2, Lantai\\2",
      },
      "id",
      "Jl. Terusan Batubara No. 12, Malang; Jawa Timur\nLantai 2",
      new Date("2099-09-01T00:00:00Z"),
    );

    expect(ics.endsWith("\r\n")).toBe(true);
    expect(ics.replaceAll("\r\n", "")).not.toContain("\n");
    expect(ics).toContain("BEGIN:VCALENDAR\r\n");
    expect(ics).toContain("UID:SJ-AB23CD45@shinjoyspa.web.id\r\n");
    expect(ics).toContain("DTSTAMP:20990901T000000Z\r\n");
    // 14:30 WIB (+07:00) -> 07:30 UTC; +90 min -> 09:00 UTC.
    expect(ics).toContain("DTSTART:20990906T073000Z\r\n");
    expect(ics).toContain("DTEND:20990906T090000Z\r\n");
    expect(ics).toContain(
      "SUMMARY:Shin Joy Spa — Nezuko\\, VIP\\; Tenang\\\\1\r\n",
    );
    expect(ics).toContain(
      "LOCATION:Jl. Terusan Batubara No. 12\\, Malang\\; Jawa Timur\\nLantai 2\r\n",
    );
    expect(ics).toContain(
      "DESCRIPTION:Kode reservasi: SJ-AB23CD45\\nDurasi: 90 menit\\nRuangan: Ruang 2\\, Lantai\\\\2\r\n",
    );
    expect(ics).toContain("END:VCALENDAR\r\n");
  });

  it("omits the room line when unassigned and localizes English output", () => {
    const ics = buildBookingIcs(
      { ...baseDetail, room: null },
      "en",
      "Malang",
      new Date("2099-09-01T00:00:00Z"),
    );

    expect(ics).toContain("SUMMARY:Shin Joy Spa — Calm Nezuko\r\n");
    expect(ics).toContain(
      "DESCRIPTION:Booking code: SJ-AB23CD45\\nDuration: 90 min\r\n",
    );
    expect(ics).not.toContain("Room:");
  });
});

describe("Booking page guest & mobile UX", () => {
  beforeEach(() => {
    inertia.routerPosts = [];
    inertia.formPosts = [];
    inertia.page.props.locale = "en";
    inertia.page.props.auth.user = null;
    Element.prototype.scrollIntoView = vi.fn();
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(new Date("2099-09-01T00:00:00Z"));
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("lets guests choose a schedule and hand off to register or login without PII fields", async () => {
    const wrapper = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 90,
          extension: "",
        },
        submissionKey: "",
        accountState: "guest",
      },
    });

    expect(wrapper.find("#f-name").exists()).toBe(false);
    expect(wrapper.find("[data-booking-guest-gate]").exists()).toBe(true);
    expect(wrapper.find("input[type='date']").exists()).toBe(false);

    await wrapper.get('[data-date="2099-09-06"]').trigger("click");
    await wrapper.get('#f-time input[value="14:00"]').setValue(true);
    await wrapper.get("#f-guests").setValue("2");

    await wrapper.get("[data-booking-handoff-register]").trigger("click");
    expect(inertia.routerPosts).toHaveLength(1);
    expect(inertia.routerPosts[0]).toEqual({
      url: "/booking/handoff",
      data: {
        intent: "register",
        service: "nezuko",
        mode: "regular",
        duration: 90,
        extension: "",
        date: "2099-09-06",
        time: "14:00",
        guests: 2,
      },
    });
    expect(inertia.routerPosts[0].data).not.toHaveProperty("notes");
    expect(inertia.routerPosts[0].data).not.toHaveProperty("name");

    await wrapper.get("[data-booking-handoff-login]").trigger("click");
    expect(inertia.routerPosts[1]?.data.intent).toBe("login");
    wrapper.unmount();
  });

  it("shows the unverified gate for signed-in unverified accounts", () => {
    inertia.page.props.auth.user = {
      id: 9,
      name: "Unverified",
      email: "unverified@example.test",
      phone: "",
      email_verified_at: null,
    };
    const wrapper = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "",
        accountState: "unverified",
      },
    });

    expect(wrapper.find("[data-booking-unverified-gate]").exists()).toBe(true);
    expect(wrapper.get("[data-booking-unverified-email]").text()).toContain(
      "unverified@example.test",
    );
    expect(wrapper.find("[data-booking-guest-gate]").exists()).toBe(false);
    expect(wrapper.find("#f-name").exists()).toBe(false);
    wrapper.unmount();
  });

  it("preserves duration/extension across Step 1 switches and scrolls unverified users to Step 3 from the sticky bar", async () => {
    const richPackages: PackageData[] = [
      {
        ...packages[0],
        variants: [
          { code: "n60", mode: "regular", duration: 60, price: 199000 },
          { code: "n90", mode: "regular", duration: 90, price: 265000 },
          { code: "nd60", mode: "double_therapist", duration: 60, price: 320000 },
        ],
        extensions: [
          {
            code: "nezuko-regular-extra-60",
            mode: "regular",
            duration: 60,
            price: 120000,
          },
        ],
      },
    ];
    inertia.page.props.auth.user = {
      id: 9,
      name: "Unverified",
      email: "unverified@example.test",
      phone: "",
      email_verified_at: null,
    };
    const wrapper = mount(Booking, {
      props: {
        packages: richPackages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "nezuko-regular-extra-60",
        },
        submissionKey: "",
        accountState: "unverified",
      },
    });
    const gateScroll = vi.fn();
    wrapper.get("[data-booking-unverified-gate]").element.scrollIntoView =
      gateScroll;

    // Switching duration within regular preserves the compatible extension.
    await wrapper
      .get('.package-configurator button[data-duration="90"]')
      .trigger("click");
    expect(
      (
        wrapper.get(
          '.package-configurator input[value="nezuko-regular-extra-60"]',
        ).element as HTMLInputElement
      ).checked,
    ).toBe(true);

    // Switching to double_therapist auto-selects its valid 60m duration so sticky bar stays live.
    await wrapper
      .get('.package-configurator button[data-mode="double_therapist"]')
      .trigger("click");
    expect(wrapper.find("[data-booking-phone-total]").exists()).toBe(true);
    expect(
      wrapper
        .get('.package-configurator button[data-duration="60"]')
        .attributes("aria-checked"),
    ).toBe("true");

    // Pick schedule -> sticky bar scrolls unverified users to Step 3 instead of posting away.
    await wrapper.get('[data-date="2099-09-06"]').trigger("click");
    await wrapper.get('#f-time input[value="14:00"]').setValue(true);
    const stickyCta = wrapper.get("[data-booking-phone-submit]");
    expect(stickyCta.attributes("type")).toBe("button");
    await stickyCta.trigger("click");
    expect(inertia.routerPosts).toHaveLength(0);
    expect(gateScroll).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  it("explains when a schedule time restored after auth has filled up", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => ({
        ok: true,
        status: 200,
        json: async () => ({
          generated_at: "2099-09-05T12:00:00Z",
          slots: [
            {
              start_at: "2099-09-06T07:00:00Z", // 14:00 WIB (full)
              available_rooms: 0,
              total_rooms: 2,
              has_waiting_requests: false,
            },
            {
              start_at: "2099-09-06T08:00:00Z", // 15:00 WIB (open)
              available_rooms: 1,
              total_rooms: 2,
              has_waiting_requests: false,
            },
          ],
        }),
      })),
    );
    inertia.page.props.auth.user = {
      id: 7,
      name: "Nadia",
      email: "nadia@example.test",
      phone: "",
      email_verified_at: "2099-09-01",
    };

    const wrapper = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: {
          date: "2099-09-06",
          time: "14:00",
          guests: 1,
          notes: null,
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a10",
        accountState: "verified",
        availabilityEnabled: true,
      },
    });

    await flushPromises();
    const notice = wrapper.get("[data-availability-restored-lost]");
    expect(notice.text()).toContain("14:00 WIB filled up");
    wrapper.unmount();
  });

  it("groups times into Morning/Afternoon/Evening, omits empty groups, and keeps admin defaults intact", () => {
    const grouped = mount(DateTimePicker, {
      props: {
        date: "2099-09-06",
        time: "",
        times: ["10:30", "11:30", "18:30"],
        dateId: "c-date",
        timeId: "c-time",
        dateLabel: "Date",
        timeLabel: "Time",
        showDateInput: false,
        groupTimes: true,
      },
    });
    expect(grouped.find("input[type='date']").exists()).toBe(false);
    expect(grouped.find("#c-date").element.tagName).toBe("DIV");
    expect(
      grouped
        .findAll("[data-picker-group]")
        .map((node) => node.attributes("data-picker-group")),
    ).toEqual(["morning", "evening"]);

    const adminDefault = mount(DateTimePicker, {
      props: {
        date: "2099-09-06",
        time: "",
        times: ["09:00", "14:00", "16:30"],
        dateId: "staff-date",
        timeId: "staff-time",
        dateLabel: "Date",
        timeLabel: "Time",
      },
    });
    expect(adminDefault.find("input#staff-date[type='date']").exists()).toBe(
      true,
    );
    expect(adminDefault.find("[data-picker-time-groups]").exists()).toBe(false);

    const adminAvailability = mount(RoomAvailability, {
      props: {
        language: "en",
        status: "incomplete",
        slots: [],
        selectedTime: "",
        generatedAt: null,
      },
    });
    expect(
      adminAvailability.find("[data-room-availability-compact]").exists(),
    ).toBe(false);
  });
});

describe("Booking detail pending states, 60s polling, and confirmed arrival lead", () => {
  beforeEach(() => {
    inertia.reloads = [];
    inertia.page.props.locale = "en";
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2099-09-01T03:00:00Z"));
    Object.defineProperty(document, "visibilityState", {
      configurable: true,
      get: () => "visible",
    });
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("renders calm pending banner, 3-step strip, and truthful review expectation variants", () => {
    const inHours: BookingReviewExpectationData = {
      targetMinutes: 45,
      hoursLabel: "09:00–21:00 WIB",
      withinHours: true,
      nextOpenLabel: null,
      customerEmailsEnabled: true,
    };
    const justSent = mount(Show, {
      props: {
        booking: baseDetail,
        justSubmitted: true,
        reviewExpectation: inHours,
      },
    });
    expect(justSent.get("[data-booking-pending-banner] h2").text()).toBe(
      "Request sent",
    );
    expect(justSent.findAll("[data-booking-steps] li")).toHaveLength(3);
    expect(justSent.get("[data-booking-expectation]").text()).toContain("45");
    expect(justSent.get("[data-booking-expectation]").text()).toContain(
      "09:00–21:00 WIB",
    );
    expect(justSent.get("[data-booking-channel-note]").text()).toMatch(
      /WhatsApp.*email/i,
    );
    expect(justSent.find("[data-booking-again]").exists()).toBe(false);
    justSent.unmount();

    const outOfHours = mount(Show, {
      props: {
        booking: {
          ...baseDetail,
          customer: { ...baseDetail.customer, phone: "" },
        },
        justSubmitted: false,
        reviewExpectation: {
          targetMinutes: 60,
          hoursLabel: null,
          withinHours: false,
          nextOpenLabel: "Wednesday at 09:00 WIB",
          customerEmailsEnabled: false,
        },
      },
    });
    expect(outOfHours.get("[data-booking-pending-banner] h2").text()).toBe(
      "Waiting for staff confirmation",
    );
    expect(outOfHours.get("[data-booking-expectation]").text()).toContain(
      "Wednesday at 09:00 WIB",
    );
    expect(outOfHours.get("[data-booking-channel-note]").text()).not.toMatch(
      /email/i,
    );
    outOfHours.unmount();
  });

  it("polls every 60s only while pending and visible, and stops on status change or unmount", async () => {
    let visibility: DocumentVisibilityState = "visible";
    Object.defineProperty(document, "visibilityState", {
      configurable: true,
      get: () => visibility,
    });

    const wrapper = mount(Show, { props: { booking: baseDetail } });

    vi.advanceTimersByTime(59_999);
    expect(inertia.reloads).toHaveLength(0);

    vi.advanceTimersByTime(1);
    expect(inertia.reloads).toHaveLength(1);
    expect(inertia.reloads[0].only).toEqual(["booking", "reviewExpectation"]);

    visibility = "hidden";
    vi.advanceTimersByTime(120_000);
    expect(inertia.reloads).toHaveLength(1);

    visibility = "visible";
    document.dispatchEvent(new Event("visibilitychange"));
    expect(inertia.reloads).toHaveLength(2);

    await wrapper.setProps({
      booking: { ...baseDetail, status: "confirmed" },
    });
    await nextTick();
    vi.advanceTimersByTime(120_000);
    expect(inertia.reloads).toHaveLength(2);

    wrapper.unmount();
  });

  it("shows arrival lead with directions, calendar download, lazy map, and state-aware book-again CTA", async () => {
    let triggerIntersect: (() => void) | null = null;
    class FakeObserver {
      callback: IntersectionObserverCallback;
      constructor(cb: IntersectionObserverCallback) {
        this.callback = cb;
      }
      observe() {
        triggerIntersect = () =>
          this.callback(
            [{ isIntersecting: true } as IntersectionObserverEntry],
            this as unknown as IntersectionObserver,
          );
      }
      disconnect = vi.fn();
    }
    vi.stubGlobal("IntersectionObserver", FakeObserver);

    const createObjectUrl = vi
      .spyOn(URL, "createObjectURL")
      .mockReturnValue("blob:ics-test");
    const revokeObjectUrl = vi
      .spyOn(URL, "revokeObjectURL")
      .mockImplementation(() => {});
    const clickSpy = vi
      .spyOn(HTMLAnchorElement.prototype, "click")
      .mockImplementation(() => {});

    const upcomingConfirmed = mount(Show, {
      props: {
        booking: { ...baseDetail, status: "confirmed" },
      },
    });
    expect(upcomingConfirmed.find("[data-booking-arrival]").exists()).toBe(
      true,
    );
    expect(
      upcomingConfirmed.get("[data-booking-directions]").attributes("href"),
    ).toContain("google.com/maps");
    expect(
      upcomingConfirmed.find("[data-booking-arrival] iframe").exists(),
    ).toBe(false);
    triggerIntersect?.();
    await nextTick();
    expect(
      upcomingConfirmed.find("[data-booking-arrival] iframe").exists(),
    ).toBe(true);

    await upcomingConfirmed.get("[data-booking-calendar]").trigger("click");
    expect(createObjectUrl).toHaveBeenCalledTimes(1);
    expect(clickSpy).toHaveBeenCalledTimes(1);
    expect(upcomingConfirmed.find("[data-booking-again]").exists()).toBe(false);
    upcomingConfirmed.unmount();

    for (const status of ["completed", "cancelled", "no_show"] as const) {
      const finished = mount(Show, {
        props: { booking: { ...baseDetail, status } },
      });
      expect(finished.find("[data-booking-again]").exists()).toBe(true);
      expect(finished.find("[data-booking-arrival]").exists()).toBe(false);
      finished.unmount();
    }

    const awaitingPayment = mount(Show, {
      props: { booking: { ...baseDetail, status: "awaiting_payment" } },
    });
    expect(awaitingPayment.find("[data-booking-again]").exists()).toBe(false);
    awaitingPayment.unmount();

    clickSpy.mockRestore();
    createObjectUrl.mockRestore();
    revokeObjectUrl.mockRestore();
  });

  it("submits with preserveScroll: 'errors', hides sticky bar at guest gate, and links single-guest contact", async () => {
    let triggerGate: ((visible: boolean) => void) | null = null;
    class GateObserver {
      callback: IntersectionObserverCallback;
      constructor(cb: IntersectionObserverCallback) {
        this.callback = cb;
      }
      observe() {
        triggerGate = (visible) =>
          this.callback(
            [{ isIntersecting: visible } as IntersectionObserverEntry],
            this as unknown as IntersectionObserver,
          );
      }
      disconnect = vi.fn();
    }
    vi.stubGlobal("IntersectionObserver", GateObserver);

    const singleGuestPkg: PackageData[] = [
      { ...packages[0], minGuests: 1, maxGuests: 1 },
    ];
    inertia.page.props.auth.user = null;
    const guestWrapper = mount(Booking, {
      props: {
        packages: singleGuestPkg,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "",
        accountState: "guest",
      },
    });
    expect(guestWrapper.get(".estimate-scope").text()).toContain("for 1 guest");
    expect(guestWrapper.get(".estimate-scope").text()).not.toContain(
      "multiplies",
    );
    expect(
      guestWrapper.get("[data-booking-single-guest] a").attributes("href"),
    ).toMatch(/^https:\/\/wa\.me\/|^tel:/);

    expect(
      guestWrapper
        .get("[data-booking-phone-total]")
        .classes("bk-phone-total--hidden"),
    ).toBe(false);
    triggerGate?.(true);
    await nextTick();
    expect(
      guestWrapper
        .get("[data-booking-phone-total]")
        .classes("bk-phone-total--hidden"),
    ).toBe(true);
    guestWrapper.unmount();

    inertia.formPosts = [];
    inertia.page.props.auth.user = {
      id: 7,
      name: "Nadia",
      email: "nadia@example.test",
      phone: "+6281234567890",
      email_verified_at: "2099-09-01",
    };
    const verifiedWrapper = mount(Booking, {
      props: {
        packages: singleGuestPkg,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a10",
        accountState: "verified",
      },
    });
    await verifiedWrapper.get('[data-date="2099-09-06"]').trigger("click");
    await verifiedWrapper.get('#f-time input[value="14:00"]').setValue(true);
    await verifiedWrapper.get("form").trigger("submit");
    await verifiedWrapper.get("[data-booking-confirm]").trigger("click");
    expect(inertia.formPosts.at(-1)?.options?.preserveScroll).toBe("errors");
    verifiedWrapper.unmount();
  });

  it("places cancelled rebook CTA in the top banner, merges single-service total, avoids duplicate VIP pill, and skips mobile register autofocus", () => {
    const cancelled = mount(Show, {
      props: { booking: { ...baseDetail, status: "cancelled" } },
    });
    expect(
      cancelled
        .find("[data-booking-cancelled-banner] [data-booking-again]")
        .exists(),
    ).toBe(true);
    expect(cancelled.findAll("[data-booking-again]")).toHaveLength(1);
    expect(cancelled.find(".booking-treatment-breakdown").exists()).toBe(false);
    expect(cancelled.find(".booking-total-panel--merged").exists()).toBe(true);
    cancelled.unmount();

    const list = mount(Index, {
      props: {
        upcoming: [
          {
            reference: "SJ-VIP1",
            status: "pending",
            package: {
              slug: "nezuko-vip",
              nameId: "Nezuko VIP",
              nameEn: "Nezuko VIP",
              isVip: true,
            },
            treatmentMode: "regular",
            appointment: baseDetail.appointment,
            guests: 1,
            totalDurationMinutes: 60,
            totalPriceIdr: 299000,
          },
        ],
        past: [],
      },
    });
    expect(list.find(".booking-vip").exists()).toBe(false);
    expect(list.find(".booking-row__chevron").exists()).toBe(true);
    list.unmount();

    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query === "(pointer: fine)",
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));
    const reg = mount(Register, {
      attachTo: document.body,
      props: {
        bookingContext: {
          slug: "nezuko",
          nameId: "Nezuko",
          nameEn: "Nezuko",
          hasBookingIntent: true,
          returnUrl: "/booking?service=nezuko",
        },
      },
    });
    expect(document.activeElement?.id).not.toBe("name");
    expect(reg.get("a.auth-back").attributes("href")).toBe(
      "/booking?service=nezuko",
    );
    reg.unmount();
  });

  it("scrolls guests to Step 3 from the sticky bar, keeps verified inline submit visible while yielding the sticky bar, and docks mobile waiting warnings under the chosen band", async () => {
    let triggerVisible: ((visible: boolean) => void) | undefined;
    class YieldObserver {
      callback: IntersectionObserverCallback;
      constructor(cb: IntersectionObserverCallback) {
        this.callback = cb;
      }
      observe() {
        triggerVisible = (visible) =>
          this.callback(
            [{ isIntersecting: visible } as IntersectionObserverEntry],
            this as unknown as IntersectionObserver,
          );
      }
      disconnect = vi.fn();
    }
    vi.stubGlobal("IntersectionObserver", YieldObserver);
    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query === "(max-width: 719px)",
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));
    vi.stubGlobal(
      "fetch",
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input);
        if (url.includes("/booking/availability/month?")) {
          return {
            ok: true,
            status: 200,
            json: async () => ({
              generated_at: "2099-09-05T12:00:00Z",
              month: "2099-09",
              full_dates: [],
            }),
          };
        }
        return {
          ok: true,
          status: 200,
          json: async () => ({
            generated_at: "2099-09-05T12:00:00Z",
            slots: [
              {
                start_at: "2099-09-06T07:00:00Z", // 14:00 WIB (afternoon, last room + waiting)
                available_rooms: 1,
                total_rooms: 2,
                has_waiting_requests: true,
              },
              {
                start_at: "2099-09-06T09:00:00Z", // 16:00 WIB (evening)
                available_rooms: 2,
                total_rooms: 2,
                has_waiting_requests: false,
              },
            ],
          }),
        };
      }),
    );

    inertia.routerPosts = [];
    inertia.page.props.auth.user = null;
    const guestWrapper = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "",
        availabilityEnabled: true,
        accountState: "guest",
      },
    });
    const gateScrollIntoView = vi.fn();
    guestWrapper.get("[data-booking-guest-gate]").element.scrollIntoView =
      gateScrollIntoView;

    await guestWrapper.get('[data-date="2099-09-06"]').trigger("click");
    await flushPromises();
    await guestWrapper.get('#f-time input[value="14:00"]').setValue(true);
    await nextTick();

    // Waiting warning docks inside the midday band (14:00) with strictly one availability region.
    expect(guestWrapper.findAll("[data-room-availability]")).toHaveLength(1);
    const docked = guestWrapper.get(
      '[data-picker-group="midday"] [data-picker-group-status] [data-room-availability]',
    );
    expect(docked.get("[data-availability-waiting]").text()).toContain(
      "Only 1 room is left for 14:00 WIB",
    );

    // Guest sticky CTA scrolls to Step 3 (register + login) instead of forcing /register.
    const stickyCta = guestWrapper.get("[data-booking-phone-submit]");
    expect(stickyCta.attributes("type")).toBe("button");
    await stickyCta.trigger("click");
    expect(inertia.routerPosts).toHaveLength(0);
    expect(gateScrollIntoView).toHaveBeenCalledTimes(1);
    guestWrapper.unmount();

    // Verified customer keeps inline submit visible (no hide class) and yields sticky bar when submit is in view.
    inertia.page.props.auth.user = {
      id: 7,
      name: "Nadia",
      email: "nadia@example.test",
      phone: "+6281234567890",
      email_verified_at: "2099-09-01",
    };
    const verifiedWrapper = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a10",
        accountState: "verified",
      },
    });
    expect(
      verifiedWrapper.get("form button.bk-submit").classes(),
    ).not.toContain("bk-submit--has-phone-bar");
    expect(
      verifiedWrapper
        .get("[data-booking-phone-total]")
        .classes("bk-phone-total--hidden"),
    ).toBe(false);
    triggerVisible?.(true);
    await nextTick();
    expect(
      verifiedWrapper
        .get("[data-booking-phone-total]")
        .classes("bk-phone-total--hidden"),
    ).toBe(true);
    verifiedWrapper.unmount();
  });

  it("handles browser back from Review without losing form notes, renders 3 Review groups, and hands off partial guest drafts from the drawer", async () => {
    inertia.routerPosts = [];
    inertia.page.props.auth.user = {
      id: 7,
      name: "Nadia",
      email: "nadia@example.test",
      phone: "+6281234567890",
      email_verified_at: "2099-09-01",
    };

    const wrapper = mount(Booking, {
      attachTo: document.body,
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: {
          date: "2099-09-06",
          time: "14:00",
          guests: 1,
        },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a10",
        accountState: "verified",
      },
    });

    await wrapper.get("#f-notes").setValue("Prefer warm oil");
    await wrapper.get("form").trigger("submit");
    await nextTick();

    // Review renders 3 grouped sections and pushes #review onto history.
    expect(wrapper.find("[data-booking-confirm]").exists()).toBe(true);
    expect(wrapper.findAll(".booking-recap__group")).toHaveLength(3);
    expect(window.location.hash).toBe("#review");

    // Browser back (popstate) exits Review cleanly and preserves typed notes.
    const popEvent = new PopStateEvent("popstate", { state: null });
    window.dispatchEvent(popEvent);
    await nextTick();

    expect(wrapper.find("[data-booking-confirm]").exists()).toBe(false);
    expect((wrapper.get("#f-notes").element as HTMLTextAreaElement).value).toBe(
      "Prefer warm oil",
    );
    wrapper.unmount();

    // Partial guest draft (service + date, no time picked yet) still hands off from the drawer.
    inertia.page.props.auth.user = null;
    const guestWrapper = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: {
          date: "2099-09-06",
          time: null,
          guests: 1,
        },
        submissionKey: "",
        accountState: "guest",
      },
    });
    const handoffEvent = new CustomEvent("shinjoy:booking-handoff", {
      cancelable: true,
      detail: { intent: "login" },
    });
    window.dispatchEvent(handoffEvent);
    expect(handoffEvent.defaultPrevented).toBe(true);
    expect(inertia.routerPosts).toHaveLength(1);
    expect(inertia.routerPosts[0].url).toBe("/booking/handoff");
    expect(inertia.routerPosts[0].data).toMatchObject({
      intent: "login",
      service: "nezuko",
      date: "2099-09-06",
      time: "",
    });
    guestWrapper.unmount();
  });

  it("supports per-group Review edit jumps, omits outer review live region, validates 8-15 digit phone formatting, allows unverified handoff without a time, and provides a new-booking link on Show", async () => {
    const { isValidPhoneNumber } = await import("@/lib/phone");
    expect(isValidPhoneNumber("(0812) 3456.7890")).toBe(true);
    expect(isValidPhoneNumber("+62 812-3456-7890")).toBe(true);
    expect(isValidPhoneNumber("1234567")).toBe(false);
    expect(isValidPhoneNumber("+62812345678901234")).toBe(false);

    inertia.routerPosts = [];
    inertia.page.props.auth.user = {
      id: 7,
      name: "Nadia",
      email: "nadia@example.test",
      phone: "+6281234567890",
      email_verified_at: "2099-09-01",
    };
    const verified = mount(Booking, {
      attachTo: document.body,
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        draft: { date: "2099-09-06", time: "14:00", guests: 1 },
        submissionKey: "018f2f7c-9d0a-7b1b-9a45-3c1f9d0b5a11",
        accountState: "verified",
      },
    });
    await verified.get("form").trigger("submit");
    await nextTick();
    expect(verified.get("section.form-success").attributes("role")).toBeUndefined();
    expect(verified.find("[data-booking-edit-treatment]").exists()).toBe(true);
    expect(verified.find("[data-booking-edit-schedule]").exists()).toBe(true);
    expect(verified.find("[data-booking-edit-guest]").exists()).toBe(true);
    await verified.get("[data-booking-edit-treatment]").trigger("click");
    await nextTick();
    expect(verified.find("[data-booking-confirm]").exists()).toBe(false);
    expect(
      document.activeElement?.hasAttribute("data-booking-service-group"),
    ).toBe(true);
    verified.unmount();

    inertia.page.props.auth.user = {
      id: 9,
      name: "Unverified",
      email: "unverified@example.test",
      phone: "",
      email_verified_at: null,
    };
    const unverified = mount(Booking, {
      props: {
        packages,
        selection: {
          service: "nezuko",
          mode: "regular",
          duration: 60,
          extension: "",
        },
        submissionKey: "",
        accountState: "unverified",
      },
    });
    expect(unverified.find("[data-booking-resend-inline]").exists()).toBe(true);
    await unverified.get("[data-booking-handoff-verify]").trigger("click");
    expect(inertia.routerPosts[0]?.url).toBe("/booking/handoff");
    unverified.unmount();

    const pendingShow = mount(Show, {
      props: { booking: { ...baseDetail, status: "pending" } },
    });
    expect(pendingShow.find("[data-booking-again]").exists()).toBe(false);
    expect(pendingShow.get("[data-booking-new-request]").attributes("href")).toContain(
      "/booking?",
    );
    pendingShow.unmount();
  });
});
