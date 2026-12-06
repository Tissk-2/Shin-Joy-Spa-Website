import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";

import MainLayout from "@/layouts/MainLayout.vue";
import Index from "@/pages/bookings/Index.vue";
import Show from "@/pages/bookings/Show.vue";
import Profile from "@/pages/Profile.vue";
import type { BookingDetailData, BookingSummaryData, Locale } from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/bookings",
    props: {
      auth: {
        user: {
          id: 7,
          name: "Nadia Lestari",
          email: "nadia@example.test",
          phone: "+62 812-3456-7890",
          email_verified_at: "2026-08-01",
        },
        canAccessAdmin: false,
      },
      locale: "en" as Locale,
      flash: {},
      catalog: { packages: [] },
    },
  },
  posts: [] as Array<{ url: string; data: Record<string, unknown> }>,
}));

vi.mock("@inertiajs/vue3", async () => {
  const { reactive } = await import("vue");
  const page = reactive(inertia.page);
  inertia.page = page;

  return {
    Head: "span",
    Link: "a",
    router: {
      post: vi.fn((url: string, data: Record<string, unknown>) => {
        inertia.posts.push({ url, data });
      }),
    },
    usePage: () => inertia.page,
    // The account page's forms; these tests only render it.
    useForm: (data: Record<string, unknown>) =>
      reactive({ ...data, errors: {}, processing: false }),
  };
});

const pending: BookingSummaryData = {
  reference: "SJ-01K4DR9M7JQ2ABCD3EFGHJKL10",
  status: "pending",
  package: {
    slug: "nezuko",
    nameId: "Nezuko Tenang",
    nameEn: "Calm Nezuko",
    isVip: false,
  },
  treatmentMode: "regular",
  appointment: {
    date: "2026-09-06",
    time: "09:00",
    timezone: "Asia/Jakarta",
  },
  guests: 2,
  totalDurationMinutes: 150,
  totalPriceIdr: 340000,
};

const confirmed: BookingSummaryData = {
  ...pending,
  reference: "SJ-01K4DR9M7JQ2ABCD3EFGHJKL11",
  status: "confirmed",
  package: {
    slug: "nezuko-vip",
    nameId: "Nezuko VIP",
    nameEn: "Nezuko VIP",
    isVip: true,
  },
  treatmentMode: "double_therapist",
  appointment: {
    date: "2026-10-07",
    time: "13:30",
    timezone: "Asia/Jakarta",
  },
  guests: 1,
  totalDurationMinutes: 90,
  totalPriceIdr: 450000,
};

const completed: BookingSummaryData = {
  ...pending,
  reference: "SJ-01K4DR9M7JQ2ABCD3EFGHJKL12",
  status: "completed",
  appointment: {
    date: "2026-08-21",
    time: "18:00",
    timezone: "Asia/Jakarta",
  },
  totalDurationMinutes: 60,
  totalPriceIdr: 199000,
};

const cancelled: BookingSummaryData = {
  ...confirmed,
  reference: "SJ-01K4DR9M7JQ2ABCD3EFGHJKL13",
  status: "cancelled",
  appointment: {
    date: "2026-08-19",
    time: "10:30",
    timezone: "Asia/Makassar",
  },
};

const withExtension: BookingDetailData = {
  ...confirmed,
  customer: {
    name: "Nadia Lestari",
    email: "nadia@example.test",
    phone: "+62 812-3456-7890",
  },
  base: {
    choiceCode: "nezuko-vip-double-60",
    durationMinutes: 60,
    priceIdr: 350000,
  },
  extension: {
    choiceCode: "nezuko-vip-double-extra-30",
    durationMinutes: 30,
    priceIdr: 100000,
  },
  notes: "Please prepare a quiet room.",
};

const withoutExtension: BookingDetailData = {
  ...pending,
  customer: {
    name: "Ayu Prameswari",
    email: "ayu@example.test",
    phone: "+62 821-0000-1111",
  },
  base: {
    choiceCode: "nezuko-regular-150",
    durationMinutes: 150,
    priceIdr: 340000,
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

describe("customer booking index", () => {
  beforeEach(() => {
    inertia.page.url = "/bookings";
    setLocale("en");
    inertia.posts = [];
    document.body.innerHTML = "";
    Element.prototype.scrollIntoView = vi.fn();
  });

  it("renders localized appointment ledgers, links, statuses, and empty states without changing the stored day", async () => {
    const wrapper = mount(Index, {
      props: {
        upcoming: [pending, confirmed],
        past: [completed, cancelled],
      },
    });

    expect(wrapper.get("h1").text()).toBe("My Bookings");
    expect(wrapper.get('nav[aria-label="Breadcrumb"]')).toBeTruthy();
    expect(
      wrapper.get('a[href="/bookings/SJ-01K4DR9M7JQ2ABCD3EFGHJKL10"]'),
    ).toBeTruthy();
    // Each row leads with the day of the visit, weekday included.
    expect(wrapper.get(".booking-row__date").text()).toMatch(
      /^Sun,? 6 September 2026/,
    );
    expect(wrapper.text()).toContain("Upcoming bookings (2)");
    expect(wrapper.text()).toContain("Past bookings (2)");
    expect(wrapper.text()).toContain("Calm Nezuko");
    expect(wrapper.text()).toContain("Nezuko VIP");
    expect(wrapper.text()).toContain("VIP");
    expect(wrapper.text()).toContain("1 therapist");
    expect(wrapper.text()).toContain("Double therapist");
    expect(wrapper.text()).toContain("6 September 2026");
    expect(wrapper.text()).toContain("09:00 WIB");
    expect(wrapper.text()).toContain("19 August 2026");
    expect(wrapper.text()).toContain("10:30 Asia/Makassar");
    expect(wrapper.text()).toContain("2 guests");
    expect(wrapper.text()).toContain("150 min");
    expect(wrapper.text()).toContain("Rp 340.000");
    expect(
      wrapper.findAll(".booking-status").map((item) => item.text()),
    ).toEqual(["Pending", "Confirmed", "Completed", "Cancelled"]);

    await switchLocale(wrapper, "id");

    expect(wrapper.get("h1").text()).toBe("Reservasi Saya");
    expect(wrapper.text()).toContain("Reservasi mendatang (2)");
    expect(wrapper.text()).toContain("Riwayat reservasi (2)");
    expect(wrapper.text()).toContain("Nezuko Tenang");
    expect(wrapper.text()).toContain("1 terapis");
    expect(wrapper.text()).toContain("Dua terapis");
    expect(wrapper.text()).toContain("6 September 2026");
    expect(wrapper.text()).toContain("2 tamu");
    expect(wrapper.text()).toContain("150 menit");
    expect(
      wrapper.findAll(".booking-status").map((item) => item.text()),
    ).toEqual(["Menunggu", "Terkonfirmasi", "Selesai", "Dibatalkan"]);
  });

  it("shows one primary empty-state CTA when both lists are empty, and keeps group prompts when one list has bookings", async () => {
    const wrapper = mount(Index, {
      props: {
        upcoming: [],
        past: [],
      },
    });

    const emptyAll = wrapper.get("[data-bookings-empty-all]");
    const links = emptyAll.findAll('a[href="/booking"]');
    expect(links).toHaveLength(1);
    expect(links[0].classes()).toContain("btn--primary");
    expect(links[0].text()).toBe("Reserve a treatment");

    await switchLocale(wrapper, "id");
    expect(emptyAll.get('a[href="/booking"]').text()).toBe(
      "Reservasi perawatan",
    );

    const onlyPast = mount(Index, {
      props: { upcoming: [], past: [completed] },
    });
    expect(onlyPast.find("[data-bookings-empty-all]").exists()).toBe(false);
    expect(onlyPast.text()).toContain(
      "Belum ada reservasi mendatang. Pilih perawatan saat Anda siap.",
    );
    expect(
      onlyPast.get('.booking-empty a[href="/booking"]').classes(),
    ).toContain("btn--primary");
  });
});

describe("customer booking detail", () => {
  beforeEach(() => {
    inertia.page.url = "/bookings/SJ-01K4DR9M7JQ2ABCD3EFGHJKL11";
    setLocale("en");
    inertia.posts = [];
  });

  it("renders the full localized detail, customer snapshot, extension, totals, notes, and return actions", async () => {
    const wrapper = mount(Show, {
      props: { booking: withExtension },
    });

    // The visit leads: treatment as the title, then the day and time.
    expect(wrapper.get("h1").text()).toBe("Nezuko VIP");
    expect(wrapper.get(".booking-detail-title__when").text()).toBe(
      "Wednesday, 7 October 2026 · 13:30 WIB",
    );
    expect(wrapper.get("[data-booking-reference]").text()).toBe(
      "SJ-01K4DR9M7JQ2ABCD3EFGHJKL11",
    );
    expect(wrapper.text()).toContain("Confirmed");
    expect(wrapper.text()).toContain("Nezuko VIP");
    expect(wrapper.text()).toContain("VIP");
    expect(wrapper.text()).toContain("Double therapist");
    expect(wrapper.text()).toContain("7 October 2026");
    expect(wrapper.text()).toContain("13:30 WIB");
    expect(wrapper.text()).toContain("1 guest");
    expect(wrapper.text()).toContain("Base treatment");
    // Catalogue codes are internal and never shown to the guest.
    expect(wrapper.text()).not.toContain("nezuko-vip-double-60");
    expect(wrapper.text()).toContain("60 min · Rp 350.000");
    expect(wrapper.text()).toContain("Rp 350.000");
    expect(wrapper.text()).toContain("Extension");
    expect(wrapper.text()).not.toContain("nezuko-vip-double-extra-30");
    expect(wrapper.text()).toContain("30 min");
    expect(wrapper.text()).toContain("Rp 100.000");
    expect(wrapper.text()).toContain("90 min");
    expect(wrapper.text()).toContain("Rp 450.000");
    expect(wrapper.text()).toContain("Nadia Lestari");
    expect(wrapper.text()).toContain("nadia@example.test");
    expect(wrapper.text()).toContain("+62 812-3456-7890");
    expect(wrapper.text()).toContain("Please prepare a quiet room.");
    expect(wrapper.get('.booking-actions a[href="/bookings"]').text()).toBe(
      "Back to My Bookings",
    );
    // Booking again opens the form on the same treatment, extension included.
    const again = wrapper.get("[data-booking-again]");
    expect(again.text()).toBe("Book this treatment again");
    expect(again.attributes("href")).toBe(
      "/booking?service=nezuko-vip&mode=double_therapist&duration=60&extension=nezuko-vip-double-extra-30",
    );

    await switchLocale(wrapper, "id");

    expect(wrapper.text()).toContain("Terkonfirmasi");
    expect(wrapper.text()).toContain("Dua terapis");
    expect(wrapper.text()).toContain("7 Oktober 2026");
    expect(wrapper.text()).toContain("1 tamu");
    expect(wrapper.text()).toContain("Perawatan dasar");
    expect(wrapper.text()).toContain("Tambahan");
    expect(wrapper.text()).toContain("90 menit");
    expect(wrapper.get('.booking-actions a[href="/bookings"]').text()).toBe(
      "Kembali ke Reservasi Saya",
    );
    expect(wrapper.get("[data-booking-again]").text()).toBe(
      "Pesan perawatan ini lagi",
    );
  });

  it("copies the booking code and says so", async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, "clipboard", {
      configurable: true,
      value: { writeText },
    });
    const wrapper = mount(Show, { props: { booking: withExtension } });

    await wrapper.get("[data-booking-copy-reference]").trigger("click");
    await flushPromises();

    expect(writeText).toHaveBeenCalledWith("SJ-01K4DR9M7JQ2ABCD3EFGHJKL11");
    expect(wrapper.get("[data-booking-copy-reference]").text()).toBe("Copied");
    expect(wrapper.get('[role="status"]').text()).toBe("Copied");
  });

  it("states no extension explicitly and omits an empty notes section", () => {
    const wrapper = mount(Show, {
      props: { booking: withoutExtension },
    });

    expect(wrapper.text()).toContain("No extension selected");
    expect(wrapper.text()).not.toContain("No notes were added");
    expect(wrapper.find("[data-booking-again]").exists()).toBe(false);
    expect(wrapper.text()).toContain("Ayu Prameswari");
    expect(wrapper.text()).toContain("Rp 340.000");
    expect(wrapper.text()).not.toContain("undefined");
  });

  it("states that no WhatsApp number was provided when the phone snapshot is empty", () => {
    const wrapper = mount(Show, {
      props: {
        booking: {
          ...withoutExtension,
          customer: { ...withoutExtension.customer, phone: "" },
        },
      },
    });

    expect(wrapper.text()).toContain("No WhatsApp number was added");
    // The site footer always offers the spa's own number; the page adds none.
    expect(wrapper.find("main a[href^='tel:']").exists()).toBe(false);
  });

  it("downloads a PNG summary with the current pending status and no contact details", async () => {
    const privateNote = "Please keep this note private.";
    const booking = { ...withoutExtension, notes: privateNote };
    const drawnText: string[] = [];
    const context = {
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
    const contextSpy = vi
      .spyOn(HTMLCanvasElement.prototype, "getContext")
      .mockReturnValue(context);
    const blobSpy = vi
      .spyOn(HTMLCanvasElement.prototype, "toBlob")
      .mockImplementation((callback) => {
        callback(new Blob(["png"], { type: "image/png" }));
      });
    const clickSpy = vi
      .spyOn(HTMLAnchorElement.prototype, "click")
      .mockImplementation(() => {});
    const originalObjectUrl = URL.createObjectURL;
    const originalRevokeUrl = URL.revokeObjectURL;
    URL.createObjectURL = vi.fn(() => "blob:booking-card");
    URL.revokeObjectURL = vi.fn();

    try {
      const wrapper = mount(Show, { props: { booking } });
      const button = wrapper.get('button[data-testid="download-booking-card"]');
      expect(button.text()).toBe("Download booking card (PNG)");

      await button.trigger("click");
      await vi.waitFor(() => expect(clickSpy).toHaveBeenCalledTimes(1));

      const anchor = clickSpy.mock.instances[0] as HTMLAnchorElement;
      expect(anchor.download).toBe(
        `shin-joy-booking-${withoutExtension.reference}.png`,
      );
      expect(blobSpy).toHaveBeenCalledWith(expect.any(Function), "image/png");
      expect(contextSpy).toHaveBeenCalled();
      expect(drawnText.join("\n")).toContain("Awaiting confirmation");
      expect(drawnText.join("\n")).toContain(withoutExtension.reference);
      expect(drawnText.join("\n")).toContain("Calm Nezuko");
      expect(drawnText.join("\n")).not.toContain(
        withoutExtension.customer.name,
      );
      expect(drawnText.join("\n")).not.toContain(
        withoutExtension.customer.email,
      );
      expect(drawnText.join("\n")).not.toContain(
        withoutExtension.customer.phone,
      );
      expect(drawnText.join("\n")).not.toContain(privateNote);

      await wrapper.setProps({ booking: { ...booking, status: "confirmed" } });
      drawnText.length = 0;
      await button.trigger("click");
      await vi.waitFor(() => expect(clickSpy).toHaveBeenCalledTimes(2));
      expect(drawnText.join("\n")).toContain("Confirmed");
      expect(drawnText.join("\n")).not.toContain("Awaiting confirmation");

      await switchLocale(wrapper, "id");
      expect(button.text()).toBe("Unduh ringkasan (PNG)");
    } finally {
      contextSpy.mockRestore();
      blobSpy.mockRestore();
      clickSpy.mockRestore();
      URL.createObjectURL = originalObjectUrl;
      URL.revokeObjectURL = originalRevokeUrl;
    }
  });

  it("keeps the download available and explains an image creation failure", async () => {
    const contextSpy = vi
      .spyOn(HTMLCanvasElement.prototype, "getContext")
      .mockReturnValue(null);

    try {
      const wrapper = mount(Show, { props: { booking: withoutExtension } });
      const button = wrapper.get('button[data-testid="download-booking-card"]');

      await button.trigger("click");
      await vi.waitFor(() =>
        expect(wrapper.get('[role="alert"]').text()).toBe(
          "Could not create the booking image. Please try again.",
        ),
      );
      expect(button.attributes("disabled")).toBeUndefined();

      await switchLocale(wrapper, "id");
      expect(wrapper.get('[role="alert"]').text()).toBe(
        "Gambar reservasi gagal dibuat. Silakan coba lagi.",
      );
    } finally {
      contextSpy.mockRestore();
    }
  });
});

describe("customer booking navigation and profile handoff", () => {
  beforeEach(() => {
    inertia.page.url = "/bookings/SJ-01K4DR9M7JQ2ABCD3EFGHJKL11";
    setLocale("en");
    inertia.posts = [];
    Element.prototype.scrollIntoView = vi.fn();
  });

  it("adds My Bookings before My account in the authenticated account menu, marks booking routes current, and closes on navigation", async () => {
    const wrapper = mount(MainLayout, {
      slots: { default: "<p>content</p>" },
    });

    await wrapper.get(".account-toggle").trigger("click");

    const accountLinks = wrapper.findAll("#account-menu a");
    // One account page: the starter-kit settings link is gone.
    expect(accountLinks.map((link) => link.text())).toEqual([
      "My Bookings",
      "My account",
    ]);
    expect(accountLinks[0].attributes("href")).toBe("/bookings");
    expect(accountLinks[0].attributes("aria-current")).toBe("page");
    expect(accountLinks[1].attributes("href")).toBe("/profile");

    accountLinks[0].element.addEventListener("click", (event) =>
      event.preventDefault(),
    );
    await accountLinks[0].trigger("click");
    await wrapper.vm.$nextTick();

    expect(wrapper.find("#account-menu").exists()).toBe(false);

    await switchLocale(wrapper, "id");
    await wrapper.get(".account-toggle").trigger("click");
    expect(
      wrapper.findAll("#account-menu a").map((link) => link.text()),
    ).toEqual(["Reservasi Saya", "Akun Saya"]);
  });

  it("renders signed-in account links flat inside the mobile drawer along with FAQ and a header bookings shortcut", async () => {
    const originalMatchMedia = window.matchMedia;
    window.matchMedia = vi.fn().mockImplementation((query: string) => ({
      matches: query === "(max-width: 1100px)",
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));

    try {
      const wrapper = mount(MainLayout, {
        slots: { default: "<p>content</p>" },
      });
      await wrapper.vm.$nextTick();

      expect(
        wrapper.get("[data-header-account-link]").attributes("href"),
      ).toBe("/bookings");
      expect(wrapper.get("[data-header-account-link]").text()).toBe("Bookings");
      expect(wrapper.find(".account-toggle").exists()).toBe(false);
      expect(
        wrapper
          .findAll("[data-mobile-account-nav] a")
          .map((link) => link.attributes("href")),
      ).toEqual(["/bookings", "/profile"]);
      expect(
        wrapper.find("[data-mobile-account-nav] button").text(),
      ).toBe("Log out");
      expect(wrapper.find('.nav-list a[href="/#faq"]').exists()).toBe(true);
      wrapper.unmount();

      // Hidden on /booking so signed-in guests do not accidentally abandon an active booking.
      inertia.page.url = "/booking";
      const bookingWrapper = mount(MainLayout, {
        slots: { default: "<p>content</p>" },
      });
      await bookingWrapper.vm.$nextTick();
      expect(bookingWrapper.find("[data-header-account-link]").exists()).toBe(
        false,
      );
      bookingWrapper.unmount();
    } finally {
      window.matchMedia = originalMatchMedia;
    }
  });

  it("keeps the account page on account settings and points booking history to My Bookings", async () => {
    inertia.page.url = "/profile";
    const wrapper = mount(Profile);

    expect(wrapper.get("h1").text()).toBe("My Account");
    expect(wrapper.text()).toContain(
      "Change your account name, email, WhatsApp number and password.",
    );
    expect(wrapper.text()).toContain("Booking history");
    expect(wrapper.get('a[href="/bookings"]').text()).toBe("View My Bookings");
    expect(wrapper.find("#upcoming-history-title").exists()).toBe(false);
    expect(wrapper.find("#past-history-title").exists()).toBe(false);
    expect(wrapper.text()).not.toContain("No upcoming reservations yet.");

    await switchLocale(wrapper, "id");

    expect(wrapper.text()).toContain(
      "Ubah nama, email, nomor WhatsApp, dan kata sandi akun Anda.",
    );
    expect(wrapper.get('a[href="/bookings"]').text()).toBe(
      "Lihat Reservasi Saya",
    );
  });
});
