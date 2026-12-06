import { mount, type VueWrapper } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";

import Show from "@/pages/bookings/Show.vue";
import type { BookingDetailData, Locale } from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/bookings/SJ-DETAIL",
    props: {
      auth: { user: null, canAccessAdmin: false },
      locale: "en" as Locale,
      flash: {},
      catalog: { packages: [] },
    },
  },
}));

vi.mock("@inertiajs/vue3", async () => {
  const { reactive } = await import("vue");
  const page = reactive(inertia.page);
  inertia.page = page;

  return {
    Head: "span",
    Link: "a",
    router: { post: vi.fn() },
    usePage: () => inertia.page,
  };
});

const detail: BookingDetailData = {
  reference: "SJ-DETAIL",
  status: "pending",
  package: {
    slug: "nezuko",
    nameId: "Nezuko Tenang",
    nameEn: "Calm Nezuko",
    isVip: false,
  },
  treatmentMode: "regular",
  appointment: {
    date: "2026-12-01",
    time: "09:00",
    timezone: "Asia/Jakarta",
  },
  guests: 2,
  totalDurationMinutes: 150,
  totalPriceIdr: 340000,
  customer: {
    name: "Nadia Lestari",
    email: "nadia@example.test",
    phone: "+62 812-3456-7890",
  },
  base: {
    choiceCode: "nezuko-regular-90",
    durationMinutes: 90,
    priceIdr: 265000,
  },
  extension: null,
  notes: null,
};

function setLocale(locale: Locale): void {
  inertia.page.props.locale = locale;
  document.documentElement.lang = locale;
}

async function switchLocale(
  wrapper: VueWrapper,
  locale: Locale,
): Promise<void> {
  setLocale(locale);
  await wrapper.vm.$nextTick();
  await nextTick();
}

describe("customer booking presentation", () => {
  beforeEach(() => {
    setLocale("en");
    document.body.innerHTML = "";
    // The fixture visit is 1 December 2026, 09:00 WIB: keep it in the future.
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(new Date("2026-11-20T00:00:00Z"));
  });
  afterEach(() => vi.useRealTimers());

  // Flow review F3: a visit that had already happened still said "pay at the spa"
  // and offered to change or cancel it until staff marked it done.
  it("drops paying at the spa and the change panel once the visit has started.", () => {
    vi.setSystemTime(new Date("2026-12-01T02:00:01Z")); // 09:00:01 WIB
    const wrapper = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "confirmed",
          paymentPreference: "at_spa",
        },
      },
    });

    expect(wrapper.find("[data-booking-pay-at-spa]").exists()).toBe(false);
    expect(wrapper.find("[data-booking-changes]").exists()).toBe(false);
    expect(wrapper.get("[data-booking-again]").exists()).toBe(true);
  });

  it("explains a pending request and how to change or cancel it.", () => {
    const wrapper = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "pending",
          room: null,
          paymentPreference: "at_spa",
        },
      },
    });

    const note = wrapper.get("[data-booking-status-note]").text();
    expect(note).toContain("Awaiting staff approval");
    expect(note).toContain("doesn't hold a room yet");
    // Review fix: with scheduling off, approval reserves no room, so the note must not promise one.
    expect(note).not.toContain("reserved");
    expect(wrapper.find("[data-booking-room]").exists()).toBe(false);

    const changes = wrapper.get("[data-booking-changes]").text();
    expect(changes).toContain("can't be changed online");

    const contact = wrapper.get("a[data-booking-contact]");
    const contactHref = contact.attributes("href") ?? "";
    expect(contactHref).toMatch(/^https:\/\/wa\.me\//);
    expect(decodeURIComponent(contactHref)).toContain("SJ-DETAIL");
    expect(decodeURIComponent(contactHref)).toContain("Calm Nezuko");
    expect(contact.attributes("rel")).toBe("noopener noreferrer");
    expect(contact.text()).toContain("(opens in a new tab)");
    // Review fix: one booking cannot be moved; another time is a new booking.
    expect(changes).toContain(
      "make a new booking and ask the spa to cancel this one",
    );

    expect(wrapper.find('[data-test="reschedule"]').exists()).toBe(false);
    expect(wrapper.find("[data-booking-check-now]").exists()).toBe(true);
    expect(wrapper.find("[data-booking-again]").exists()).toBe(false);
    expect(wrapper.findAll(".booking-detail button")).toHaveLength(2);
  });

  it("shows the reserved room, the fixed price and pay at the spa.", async () => {
    const wrapper = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "confirmed",
          room: "Anggrek couple suite",
          paymentPreference: "at_spa",
          pricingVerified: true,
        },
      },
    });

    const room = wrapper.get("[data-booking-room]").text();
    expect(room).toContain("Room");
    expect(room).toContain("Anggrek couple suite");
    expect(wrapper.get("[data-booking-price-fixed]").text()).toContain(
      "fixed when you sent the request",
    );
    expect(wrapper.get("[data-booking-pay-at-spa]").text()).toContain(
      "Pay at the spa",
    );
    expect(wrapper.get("[data-booking-status-note]").text()).toContain(
      "Approved by staff",
    );

    await switchLocale(wrapper, "id");

    expect(wrapper.get("[data-booking-room]").text()).toContain("Ruangan");
    expect(wrapper.get("[data-booking-pay-at-spa]").text()).toContain(
      "Bayar di spa",
    );
    expect(wrapper.get("[data-booking-status-note]").text()).toContain(
      "Disetujui staf",
    );
  });

  // Flow review F5 and F9: say why a booking was cancelled, in staff's words or as an expiry.
  it("shows the spa's reason for a cancellation and calls an unanswered request expired.", () => {
    const declined = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "cancelled",
          cancellationReason: "Our therapist is ill. <b>Sorry</b>",
          expired: false,
        },
      },
    });
    const reason = declined.get("[data-booking-cancel-reason]");
    expect(reason.text()).toContain("Reason from the spa");
    expect(reason.text()).toContain("Our therapist is ill. <b>Sorry</b>");
    expect(reason.find("b").exists()).toBe(false);
    expect(declined.get("[data-booking-status-note]").text()).toContain(
      "This booking was cancelled.",
    );

    const expired = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "cancelled",
          cancellationReason: null,
          expired: true,
        },
      },
    });
    expect(expired.get("[data-booking-status-note]").text()).toContain(
      "Staff could not confirm this request before its time",
    );
    expect(expired.find("[data-booking-cancel-reason]").exists()).toBe(false);

    const slotFull = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "cancelled",
          cancellationReason: null,
          expired: false,
          slotFull: true,
        },
      },
    });
    expect(slotFull.get("[data-booking-status-note]").text()).toContain(
      "all rooms for the chosen time are now full",
    );
    expect(slotFull.find("[data-booking-cancel-reason]").exists()).toBe(false);
  });

  it("points a cancelled booking to a new booking without change options.", () => {
    const wrapper = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "cancelled",
          room: null,
          paymentPreference: "at_spa",
          pricingVerified: true,
        },
      },
    });

    expect(wrapper.get("[data-booking-status-note]").text()).toContain(
      "make a new booking",
    );
    expect(wrapper.find("[data-booking-changes]").exists()).toBe(false);
    // Review fix: a cancelled booking has nothing left to pay at the spa.
    expect(wrapper.find("[data-booking-pay-at-spa]").exists()).toBe(false);
    // A cancelled booking can still be booked again, without an extension here.
    expect(wrapper.get("[data-booking-again]").attributes("href")).toBe(
      "/booking?service=nezuko&mode=regular&duration=90",
    );
  });

  it("keeps older bookings without the new fields readable.", () => {
    const wrapper = mount(Show, {
      props: { booking: { ...detail, status: "completed" } },
    });

    expect(wrapper.find("[data-booking-status-note]").exists()).toBe(false);
    expect(wrapper.find("[data-booking-room]").exists()).toBe(false);
    expect(wrapper.find("[data-booking-pay-at-spa]").exists()).toBe(false);
    expect(wrapper.find("[data-booking-changes]").exists()).toBe(false);
    // Review fix: older rows have no verified pricing, so the total is an estimate.
    expect(wrapper.find("[data-booking-price-fixed]").exists()).toBe(false);
    expect(wrapper.find("[data-booking-price-estimate]").exists()).toBe(true);
  });

  // Review fix: unverified pricing never multiplied by guests, as the booking form warned.
  it("calls an unverified group total an estimate, not a fixed price.", async () => {
    const wrapper = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "pending",
          guests: 3,
          paymentPreference: "at_spa",
          pricingVerified: false,
        },
      },
    });

    expect(wrapper.find("[data-booking-price-fixed]").exists()).toBe(false);
    expect(wrapper.get("[data-booking-price-estimate]").text()).toContain(
      "staff confirm the total for all guests",
    );

    await switchLocale(wrapper, "id");
    expect(wrapper.get("[data-booking-price-estimate]").text()).toContain(
      "staf akan mengonfirmasi total untuk semua tamu",
    );
  });

  it("hides the online payment panel on pay-at-spa bookings with unrecorded payment state", () => {
    const payAtSpa = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "pending",
          paymentPreference: "at_spa",
          payment: {
            state: "at_spa_unrecorded",
            deadline: null,
            snapToken: null,
            checkout_url: null,
            providerOrderId: null,
            paymentChannel: null,
            paidAt: null,
            lastErrorMessage: null,
            refunds: [],
          },
        },
      },
    });
    expect(payAtSpa.find("[data-booking-payment]").exists()).toBe(false);

    const online = mount(Show, {
      props: {
        booking: {
          ...detail,
          status: "awaiting_payment",
          paymentPreference: "online",
          payment: {
            state: "awaiting_customer",
            deadline: "2026-11-20T01:00:00Z",
            snapToken: "tok",
            checkout_url: null,
            providerOrderId: "SJ-DETAIL-1",
            paymentChannel: null,
            paidAt: null,
            lastErrorMessage: null,
            refunds: [],
          },
        },
      },
    });
    expect(online.find("[data-booking-payment]").exists()).toBe(true);
  });
});
