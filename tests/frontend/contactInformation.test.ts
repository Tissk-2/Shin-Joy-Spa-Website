import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";

import Home from "@/pages/Home.vue";
import Services from "@/pages/Services.vue";
import Booking from "@/pages/Booking.vue";
import Show from "@/pages/bookings/Show.vue";
import {
  normalizeContactPhone,
  resolveContactInformation,
} from "@/lib/contactInformation";
import type { BookingDetailData, Locale } from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/",
    props: {
      auth: { user: null, canAccessAdmin: false },
      locale: "id" as Locale,
      flash: {},
      catalog: { packages: [] },
    },
  },
}));

vi.mock("@inertiajs/vue3", async () => {
  const { reactive: makeReactive } = await import("vue");
  const page = makeReactive(inertia.page);
  inertia.page = page;

  return {
    Head: "span",
    Link: "a",
    router: { post: vi.fn() },
    usePage: () => inertia.page,
    useForm: (data: Record<string, unknown>) =>
      makeReactive({ ...data, processing: false, errors: {} }),
  };
});

const booking: BookingDetailData = {
  reference: "SJ-01K4DR9M7JQ2ABCD3EFGHJKL10",
  status: "pending",
  package: {
    slug: "nezuko",
    nameId: "Nezuko",
    nameEn: "Nezuko",
    isVip: false,
  },
  treatmentMode: "regular",
  appointment: { date: "2099-09-11", time: "10:30", timezone: "Asia/Jakarta" },
  guests: 1,
  totalDurationMinutes: 60,
  totalPriceIdr: 199000,
  customer: { name: "Ayu Lestari", email: "ayu@example.test", phone: "" },
  base: {
    choiceCode: "nezuko-regular-60",
    durationMinutes: 60,
    priceIdr: 199000,
  },
  extension: null,
  notes: null,
};

function setLocale(locale: Locale): void {
  inertia.page.props.locale = locale;
  document.documentElement.lang = locale;
}

function createCanvasContext(drawnText: string[]): CanvasRenderingContext2D {
  return {
    fillText: vi.fn((value: string) => drawnText.push(value)),
    measureText: vi.fn((value: string) => ({ width: value.length * 20 })),
    fillRect: vi.fn(),
    beginPath: vi.fn(),
    roundRect: vi.fn(),
    fill: vi.fn(),
    stroke: vi.fn(),
    moveTo: vi.fn(),
    lineTo: vi.fn(),
  } as unknown as CanvasRenderingContext2D;
}

describe("public contact information", () => {
  beforeEach(() => {
    inertia.page.url = "/";
    inertia.page.props.auth.user = null;
    inertia.page.props.catalog.packages = [];
    setLocale("id");
    document.body.innerHTML = "";
  });

  it.each([
    {
      label: "rejects bare country code followed by a domestic prefix zero",
      input: "62 0812-3456-7890",
      expected: null,
    },
    {
      label: "rejects plus country code followed by a domestic prefix zero",
      input: "+62 0812-3456-7890",
      expected: null,
    },
    {
      label: "rejects 00 country code followed by a domestic prefix zero",
      input: "0062 0812-3456-7890",
      expected: null,
    },
    {
      label: "normalizes Indonesian national format",
      input: "0812-3456-7890",
      expected: "6281234567890",
    },
    {
      label: "keeps Indonesian country-code format",
      input: "62812-3456-7890",
      expected: "6281234567890",
    },
    {
      label: "keeps plus-prefixed Indonesian country-code format",
      input: "+62 812-3456-7890",
      expected: "6281234567890",
    },
    {
      label: "keeps 00-prefixed Indonesian country-code format",
      input: "0062 812-3456-7890",
      expected: "6281234567890",
    },
    {
      label: "preserves valid internal zeros",
      input: "+62 812-3000-4050",
      expected: "6281230004050",
    },
    {
      label: "keeps plus-prefixed international numbers",
      input: "+1 202-555-0100",
      expected: "12025550100",
    },
    {
      label: "keeps 00-prefixed international numbers",
      input: "0044 20 7946 0958",
      expected: "442079460958",
    },
    {
      label: "rejects plus-prefixed domestic format",
      input: "+0812-3456-7890",
      expected: null,
    },
  ])("$label", ({ input, expected }) => {
    expect(normalizeContactPhone(input)).toBe(expected);
  });

  it("lets visitors call or message the spa and book from the homepage", () => {
    const wrapper = mount(Home, { props: { categories: [] } });

    expect(
      wrapper.findAll("#contact a").map((link) => link.attributes("href")),
    ).toEqual([
      "tel:+6287777892888",
      "https://wa.me/6287777892888",
      "tel:+628113331232",
      "https://wa.me/628113331232",
      "https://wa.me/6287777892888",
      "https://www.google.com/maps?q=Shin+Joy+Spa%2C+Jalan+Terusan+Batubara+No.+12%2C+Lantai+2%2C+Malang",
    ]);
    expect(wrapper.get(".cta-band a").attributes("href")).toBe("/booking");
  });

  it("defers the Google map iframe until scrolled into view", async () => {
    const observers = new Map<
      Element,
      {
        callback: IntersectionObserverCallback;
        disconnect: ReturnType<typeof vi.fn>;
      }
    >();
    vi.stubGlobal(
      "IntersectionObserver",
      class {
        private callback: IntersectionObserverCallback;
        disconnect = vi.fn();
        unobserve = vi.fn();
        constructor(callback: IntersectionObserverCallback) {
          this.callback = callback;
        }
        observe = (target: Element) => {
          observers.set(target, {
            callback: this.callback,
            disconnect: this.disconnect,
          });
        };
      },
    );

    try {
      const wrapper = mount(Home, { props: { categories: [] } });
      const mapTarget = wrapper.get("#contact .home-visit__map").element;
      const mapObserver = observers.get(mapTarget);
      expect(mapObserver).toBeDefined();
      expect(wrapper.find("#contact iframe").exists()).toBe(false);

      mapObserver!.callback(
        [
          {
            target: mapTarget,
            isIntersecting: false,
          } as unknown as IntersectionObserverEntry,
        ],
        {} as IntersectionObserver,
      );
      await wrapper.vm.$nextTick();
      expect(wrapper.find("#contact iframe").exists()).toBe(false);

      mapObserver!.callback(
        [
          {
            target: mapTarget,
            isIntersecting: true,
          } as unknown as IntersectionObserverEntry,
        ],
        {} as IntersectionObserver,
      );
      await wrapper.vm.$nextTick();

      expect(mapObserver!.disconnect).toHaveBeenCalled();
      expect(wrapper.get("#contact iframe").attributes("src")).toContain(
        "google.com/maps",
      );
      wrapper.unmount();
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it("uses the built-in address and phone consistently on the homepage, catalog footer, global footer, and map destinations", async () => {
    const address = "Jalan Terusan Batubara No. 12, Lantai 2";
    const phone = "+62 877-7789-2888";
    const secondaryPhone = "+62 811-3331-232";
    const wrapper = mount(Home, { props: { categories: [] } });
    await wrapper.vm.$nextTick();

    expect(wrapper.get("#contact").text()).toContain(address);
    expect(wrapper.get("#contact").text()).toContain(phone);
    expect(wrapper.get("#contact").text()).toContain(secondaryPhone);
    expect(wrapper.find(".catalog-menu-footer").exists()).toBe(false);
    expect(wrapper.get(".footer-contact").text()).toContain(address);
    expect(wrapper.get(".footer-contact").text()).toContain(
      "WhatsApp (Admin 1)",
    );
    expect(wrapper.get(".footer-contact").text()).toContain(
      "WhatsApp (Admin 2)",
    );
    expect(wrapper.get(".footer-contact").text()).not.toContain(phone);
    expect(wrapper.get(".footer-contact").text()).not.toContain(secondaryPhone);

    const servicesWrapper = mount(Services, { props: { categories: [] } });
    expect(servicesWrapper.get(".catalog-menu-footer").text()).toContain(
      address,
    );
    servicesWrapper.unmount();

    const embed = new URL(wrapper.get("#contact iframe").attributes("src")!);
    const directions = new URL(
      wrapper.get('#contact a[href*="google.com/maps"]').attributes("href")!,
    );
    const qualifiedQuery = `Shin Joy Spa, ${address}, Malang`;
    expect(embed.searchParams.get("q")).toBe(qualifiedQuery);
    expect(directions.searchParams.get("q")).toBe(qualifiedQuery);
    wrapper.unmount();
  });

  it("collapses the embedded map behind a compact toggle on phone viewports until opened", async () => {
    const originalMatchMedia = window.matchMedia;
    window.matchMedia = vi.fn().mockImplementation((query: string) => ({
      matches: query === "(max-width: 859px)",
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));

    try {
      const wrapper = mount(Home, { props: { categories: [] } });
      await wrapper.vm.$nextTick();

      const toggle = wrapper.get("[data-home-map-toggle]");
      expect(toggle.attributes("aria-expanded")).toBe("false");
      expect(wrapper.find("#contact iframe").exists()).toBe(false);

      await toggle.trigger("click");
      expect(toggle.attributes("aria-expanded")).toBe("true");
      expect(wrapper.get("#contact iframe").attributes("src")).toContain(
        "Shin+Joy+Spa",
      );
      wrapper.unmount();
    } finally {
      window.matchMedia = originalMatchMedia;
    }
  });

  it("resolves localized hours for both Indonesian and English", () => {
    expect(resolveContactInformation("id").hours).toBe(
      "Setiap hari · 10:30 – 22:00 WIB",
    );
    expect(resolveContactInformation("en").hours).toBe(
      "Every day · 10:30 – 22:00 WIB",
    );
  });

  it("uses the spa's own WhatsApp link on the booking page", () => {
    const wrapper = mount(Booking, {
      props: {
        packages: [],
        selection: { service: "", mode: null, duration: null, extension: null },
        submissionKey: "00000000-0000-4000-8000-000000000001",
      },
    });
    // The built-in number is the spa's own WhatsApp line.
    expect(wrapper.get(".summary-card__help a").attributes("href")).toBe(
      "https://wa.me/6287777892888",
    );
    wrapper.unmount();
  });

  it("uses the built-in address in the downloaded booking card without appending a hardcoded city", async () => {
    const address = "Jalan Terusan Batubara No. 12, Lantai 2";
    setLocale("en");
    const drawnText: string[] = [];
    const contextSpy = vi
      .spyOn(HTMLCanvasElement.prototype, "getContext")
      .mockReturnValue(createCanvasContext(drawnText));
    const blobSpy = vi
      .spyOn(HTMLCanvasElement.prototype, "toBlob")
      .mockImplementation((callback) => {
        callback(new Blob(["png"], { type: "image/png" }));
      });
    const clickSpy = vi
      .spyOn(HTMLAnchorElement.prototype, "click")
      .mockImplementation(() => {});
    const originalCreateObjectUrl = URL.createObjectURL;
    const originalRevokeObjectUrl = URL.revokeObjectURL;
    URL.createObjectURL = vi.fn(() => "blob:booking-card");
    URL.revokeObjectURL = vi.fn();

    try {
      const wrapper = mount(Show, { props: { booking } });
      await wrapper
        .get('button[data-testid="download-booking-card"]')
        .trigger("click");
      await vi.waitFor(() => expect(clickSpy).toHaveBeenCalledTimes(1));

      expect(drawnText).toContain(address);
      expect(drawnText).not.toContain(`${address}, Malang`);
      wrapper.unmount();
    } finally {
      contextSpy.mockRestore();
      blobSpy.mockRestore();
      clickSpy.mockRestore();
      URL.createObjectURL = originalCreateObjectUrl;
      URL.revokeObjectURL = originalRevokeObjectUrl;
    }
  });
});
