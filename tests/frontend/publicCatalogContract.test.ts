import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";

import Services from "@/pages/Services.vue";
import PackageMenuCard from "@/components/PackageMenuCard.vue";
import faq from "@/data/faq";
import translations from "@/data/translations";
import type { PackageData } from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/services",
    props: {
      auth: { user: null, canAccessAdmin: false },
      locale: "en",
      flash: {},
      catalog: { packages: [] },
    },
  },
}));

vi.mock("@inertiajs/vue3", () => ({
  Head: "span",
  Link: "a",
  router: { post: vi.fn() },
  usePage: () => inertia.page,
}));

const packageFixture: PackageData = {
  slug: "balinese-60",
  nameId: "Pijat Bali",
  nameEn: "Balinese Massage",
  descId: "Pijat rileks.",
  descEn: "Relaxing massage.",
  longId: "Pijat rileks.",
  longEn: "Relaxing massage.",
  benefitId: null,
  benefitEn: null,
  image: "/img/massage.jpg",
  gallery: [],
  isVip: false,
  variants: [
    {
      code: "balinese-60-regular-60",
      mode: "regular",
      duration: 60,
      price: 199000,
    },
  ],
  extensions: [],
};

describe("public grouped catalog page", () => {
  beforeEach(() => {
    inertia.page.props.locale = "en";
    Element.prototype.scrollIntoView = vi.fn();
  });

  it("keeps browsing cards free of inline booking controls with quick-book duration rows and one primary CTA", () => {
    const wrapper = mount(PackageMenuCard, {
      props: { servicePackage: packageFixture },
    });

    expect(wrapper.findAll("a")).toHaveLength(2);
    expect(
      wrapper.get('[data-quick-book="balinese-60-regular-60"]').attributes("href"),
    ).toBe("/booking?service=balinese-60&mode=regular&duration=60");
    expect(
      wrapper.get(".package-menu-card__booking-link").attributes("href"),
    ).toBe("/booking?service=balinese-60");
    expect(wrapper.find('[role="radiogroup"]').exists()).toBe(false);
    expect(wrapper.find("button").exists()).toBe(false);
    expect(wrapper.get("[data-starting-price]").text()).toContain("199.000");
    expect(wrapper.get("table").text()).toContain("60 min");
    expect(wrapper.get("table").text()).toContain("Rp 199.000");
    expect(wrapper.findAll("details")).toHaveLength(0);
  });

  it("renders category headings and a real package card for each grouped package", () => {
    const wrapper = mount(Services, {
      props: {
        categories: [
          {
            slug: "massage",
            nameId: "Pijat",
            nameEn: "Massage",
            image: "/img/massage.jpg",
            packages: [packageFixture],
          },
          {
            slug: "body-care",
            nameId: "Perawatan Tubuh",
            nameEn: "Body Care",
            image: "/img/body.jpg",
            packages: [{ ...packageFixture, slug: "body-scrub" }],
          },
        ],
      },
    });

    expect(wrapper.get("h1").text()).toBe("All treatments");
    expect(wrapper.get("h1").classes()).not.toContain("sr-only");
    expect(wrapper.findAll("main h2").map((heading) => heading.text())).toEqual(
      ["Massage", "Body Care"],
    );
    expect(wrapper.findAll(".package-menu-card")).toHaveLength(2);
    expect(wrapper.get('a[href="/booking?service=balinese-60"]')).toBeTruthy();
    expect(wrapper.get('a[href="/booking?service=body-scrub"]')).toBeTruthy();
    expect(wrapper.findAll("address")).toHaveLength(1);
    expect(
      wrapper
        .findAll('[role="note"]')
        .filter((note) => /hot[- ]water/i.test(note.text())),
    ).toHaveLength(1);
  });

  it("uses the documented hot-water policy wording in both catalog locales", () => {
    const entry = faq.find(
      (item) => item.qEn === "What is the policy if hot water is disrupted?",
    );

    expect(translations.id["menu.hotWaterPolicy"]).toBe(entry?.aId);
    expect(translations.en["menu.hotWaterPolicy"]).toBe(entry?.aEn);
  });

  // This release has no rescheduling: staff cancel, and another time is a new booking.
  it("answers cancellation with a new booking and never promises a reschedule", () => {
    const entry = faq.find(
      (item) => item.qEn === "What if I need to cancel or reschedule?",
    );

    expect(entry?.aEn).toContain(
      "make a new booking and ask us to cancel the old one",
    );
    expect(entry?.aId).toContain(
      "buat reservasi baru dan minta kami membatalkan reservasi lama",
    );
    for (const item of faq) {
      expect(`${item.aEn} ${item.aId}`).not.toMatch(
        /reschedule|jadwal(kan)? ulang/i,
      );
    }
  });

  it("tells guests coming with a friend or partner about group limits and separate bookings", () => {
    const entry = faq.find(
      (item) => item.qEn === "Can I come with a friend or partner?",
    );

    expect(entry?.aId).toContain("1 orang");
    expect(entry?.aId).toContain("reservasi terpisah");
    expect(entry?.aEn).toContain("single-guest");
    expect(entry?.aEn).toContain("separate booking");
  });
});
