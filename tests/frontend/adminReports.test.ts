import { mount } from "@vue/test-utils";
import { nextTick } from "vue";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import Dashboard from "@/pages/admin/Dashboard.vue";
import type { AdminReportData, Locale } from "@/types";

const inertia = vi.hoisted(() => ({
  page: {
    url: "/admin",
    props: {
      auth: {
        user: {
          id: 1,
          name: "Owner",
          email: "owner@shinjoy.test",
          phone: "0812",
          email_verified_at: "2026-09-01",
        },
        canAccessAdmin: true,
        isOwner: true,
      },
      locale: "en" as Locale,
      flash: {} as { status?: string },
      errors: {},
      catalog: { packages: [] },
      adminNav: { pendingBookings: 1 },
    },
  },
  gets: [] as Array<{ url: string; data: unknown; only?: string[] }>,
}));

vi.mock("@inertiajs/vue3", async (importOriginal) => {
  const actual = await importOriginal<typeof import("@inertiajs/vue3")>();
  const { reactive, defineComponent, h } = await import("vue");
  inertia.page = reactive(inertia.page);
  vi.spyOn(actual.router, "get").mockImplementation((url, data, options) => {
    const opts = options as
      | {
          only?: string[];
          onStart?: () => void;
          onFinish?: () => void;
        }
      | undefined;
    inertia.gets.push({ url: String(url), data, only: opts?.only });
    opts?.onStart?.();
    opts?.onFinish?.();
  });
  vi.spyOn(actual.router, "post").mockImplementation((url, data) => {
    if (url === "/locale")
      inertia.page.props.locale = (data as { locale: Locale }).locale;
  });
  return {
    ...actual,
    Head: "span",
    usePage: () => inertia.page,
    Link: defineComponent({
      props: { href: String },
      setup:
        (props, { slots }) =>
        () =>
          h("a", { href: props.href }, slots.default?.()),
    }),
  };
});

function sampleReport(
  overrides: Partial<AdminReportData> = {},
): AdminReportData {
  return {
    period: "30d",
    range: { from: "2026-10-30", to: "2026-11-28" },
    previousRange: { from: "2026-09-30", to: "2026-10-29" },
    summary: {
      totalBookings: 12,
      completedCount: 6,
      confirmedCount: 2,
      pendingCount: 1,
      awaitingPaymentCount: 0,
      cancelledCount: 2,
      noShowCount: 1,
      expiredCount: 1,
      slotFullCount: 0,
      manualCancelledCount: 1,
      estimatedCompletedRevenueIdr: 1590000,
      confirmedPipelineIdr: 530000,
      completionRate: 67,
    },
    previousSummary: {
      totalBookings: 10,
      completedCount: 4,
      lostCount: 4,
      estimatedCompletedRevenueIdr: 1060000,
    },
    dailyTrend: [
      { date: "2026-11-26", total: 2, completed: 2, active: 0, lost: 0 },
      { date: "2026-11-27", total: 3, completed: 1, active: 1, lost: 1 },
      { date: "2026-11-28", total: 1, completed: 0, active: 1, lost: 0 },
    ],
    topPackages: [
      {
        slug: "nezuko",
        nameId: "Nezuko",
        nameEn: "Nezuko",
        isVip: false,
        treatmentMode: "regular",
        durationMinutes: 90,
        count: 5,
        estimatedValueIdr: 1325000,
      },
      {
        slug: "nezuko-vip",
        nameId: "Nezuko VIP",
        nameEn: "Nezuko VIP",
        isVip: true,
        treatmentMode: "regular",
        durationMinutes: 120,
        count: 4,
        estimatedValueIdr: 1440000,
      },
    ],
    peakHours: [
      { hour: "09:00", count: 1 },
      { hour: "10:00", count: 4 },
      { hour: "14:00", count: 2 },
    ],
    channels: [
      { key: "website", count: 9 },
      { key: "walk_in", count: 2 },
      { key: "phone", count: 1 },
      { key: "whatsapp", count: 0 },
    ],
    ...overrides,
  };
}

const mounted: ReturnType<typeof mount>[] = [];
function mountPage(report: AdminReportData = sampleReport()) {
  const wrapper = mount(Dashboard, {
    props: {
      queue: [],
      queueTotal: 0,
      today: [],
      pricingUnverified: null,
      roomSchedulingEnabled: false,
      canCreate: true,
      report,
    },
    attachTo: document.body,
  });
  mounted.push(wrapper);
  return wrapper;
}

beforeEach(() => {
  inertia.page.props.locale = "en";
  inertia.gets = [];
});

afterEach(() => {
  for (const wrapper of mounted.splice(0)) wrapper.unmount();
  document.body.innerHTML = "";
  vi.clearAllMocks();
});

describe("admin Reports section inside /admin", () => {
  it("renders honest KPI metrics, trend bars, top treatments, peak hours, outcomes, and channels", async () => {
    const wrapper = mountPage();
    expect(wrapper.get("h1").text()).toBe("Today");
    expect(wrapper.find("[data-overview-tabs]").exists()).toBe(false);
    expect(wrapper.get("[data-report-section] h2").text()).toBe("Reports");
    expect(wrapper.find(".admin-report-bar").exists()).toBe(true);
    // One page, not two parts: the report sections continue the Today columns,
    // the time-based ones under the requests and the breakdowns under the visits.
    const main = wrapper.get(".admin-today__main");
    const side = wrapper.get(".admin-today__side");
    for (const hook of [
      "[data-queue]",
      "[data-report-trend]",
      "[data-report-packages]",
      "[data-report-hours]",
    ])
      expect(main.find(hook).exists()).toBe(true);
    for (const hook of [
      "[data-agenda]",
      "[data-report-outcomes]",
      "[data-report-channels]",
    ])
      expect(side.find(hook).exists()).toBe(true);
    expect(wrapper.findAll("[data-report-section]")).toHaveLength(1);
    expect(wrapper.get("[data-kpi='total']").text()).toContain("12");
    // The band shows this period's numbers without comparison chips.
    expect(wrapper.find("[data-kpi-delta]").exists()).toBe(false);
    expect(wrapper.get("[data-kpi='value']").text()).toContain("Rp 1.590.000");
    expect(wrapper.get("[data-kpi='value']").text()).toContain("Rp 530.000");
    expect(wrapper.get("[data-report-peak-day]").text()).toContain(
      "Busiest day:",
    );
    expect(wrapper.get("[data-report-peak-hour]").text()).toContain(
      "Busiest hour: 10:00 WIB",
    );
    expect(wrapper.find("[data-trend-drilldown]").exists()).toBe(false);
    expect(wrapper.findAll(".admin-trend__col")).toHaveLength(3);
    // One bar colour; only the busiest day stands out.
    expect(wrapper.findAll(".admin-trend__col.is-peak")).toHaveLength(1);
    expect(wrapper.find(".admin-report-legend").exists()).toBe(false);

    // Clicking a bar pins the day and reveals a drilldown link to filtered Bookings.
    await wrapper.findAll(".admin-trend__col")[1].trigger("click");
    const drilldown = wrapper.get("[data-trend-drilldown]");
    expect(drilldown.attributes("href")).toBe(
      "/admin/bookings?scope=all&dateFrom=2026-11-27&dateTo=2026-11-27",
    );

    // Clicking the same bar again unpins it.
    await wrapper.findAll(".admin-trend__col")[1].trigger("click");
    expect(wrapper.find("[data-trend-drilldown]").exists()).toBe(false);

    // Hovering a bar shows its detail, and leaving clears it when nothing is pinned.
    await wrapper.findAll(".admin-trend__col")[0].trigger("mouseenter");
    expect(wrapper.get(".admin-trend-readout").text()).toContain("26");
    await wrapper.findAll(".admin-trend__col")[0].trigger("mouseleave");
    expect(wrapper.find(".admin-chart-tooltip").exists()).toBe(false);

    expect(wrapper.get("[data-report-packages]").text()).toContain(
      "Nezuko VIP",
    );
    expect(wrapper.get("[data-report-packages]").text()).toContain(
      "5 bookings",
    );
    expect(wrapper.get("[data-report-hours]").text()).toContain("10");
    expect(wrapper.get("[data-report-outcomes]").text()).toContain(
      "Expired (past appointment start)",
    );
    expect(wrapper.get("[data-report-channels]").text()).toContain(
      "Counted across all bookings in this period.",
    );
    expect(wrapper.get("[data-report-channels]").text()).toContain(
      "Online website",
    );
    expect(wrapper.get("[data-report-channels]").text()).toContain("75%");
    // Outcomes read as two figures, not a ring.
    expect(wrapper.find("[data-completion-ring]").exists()).toBe(false);
    expect(wrapper.get("[data-kpi='completed'] strong").text()).toBe("6");
    expect(wrapper.get("[data-kpi='completed']").text()).toContain(
      "67% of decided bookings",
    );
  });

  it("elevates confirmed pipeline when nothing is completed yet and scales bars to an even ceiling", () => {
    const wrapper = mountPage(
      sampleReport({
        summary: {
          ...sampleReport().summary,
          totalBookings: 11,
          completedCount: 0,
          confirmedCount: 6,
          pendingCount: 0,
          cancelledCount: 5,
          noShowCount: 0,
          estimatedCompletedRevenueIdr: 0,
          confirmedPipelineIdr: 1786000,
          completionRate: 0,
        },
        previousSummary: {
          totalBookings: 0,
          completedCount: 0,
          lostCount: 0,
          estimatedCompletedRevenueIdr: 0,
        },
        dailyTrend: [
          { date: "2026-11-18", total: 5, completed: 0, active: 2, lost: 3 },
          { date: "2026-11-19", total: 3, completed: 0, active: 3, lost: 0 },
        ],
      }),
    );

    // Value card elevates confirmed pipeline instead of shouting Rp 0.
    expect(wrapper.get("[data-kpi='value']").text()).toContain("Rp 1.786.000");
    expect(wrapper.get("[data-kpi='completed']").text()).toContain(
      "No completed visits in this period yet.",
    );
    expect(wrapper.find("[data-kpi-delta]").exists()).toBe(false);
    // Peak 5 scales against 6, so a 3 fills exactly half the chart.
    expect(
      wrapper
        .findAll(".admin-trend__stack")
        .map((bar) => (bar.element as HTMLElement).style.height),
    ).toEqual(["83.3%", "50%"]);
  });

  it("switches report period through Inertia and localizes cleanly into Indonesian", async () => {
    const wrapper = mountPage();
    await wrapper.get("[data-period='7d']").trigger("click");
    expect(inertia.gets).toEqual([
      { url: "/admin", data: { period: "7d" }, only: ["report"] },
    ]);

    // Clicking the already active period does not re-fetch.
    await wrapper.get("[data-period='30d']").trigger("click");
    expect(inertia.gets).toHaveLength(1);

    await wrapper.get("button[data-admin-locale='id']").trigger("click");
    await nextTick();
    expect(wrapper.get("[data-report-section] h2").text()).toBe("Laporan");
    expect(wrapper.get("[data-report-estimate-note]").text()).toContain(
      "Pembayaran dilakukan di spa",
    );
  });

  it("handles an empty period cleanly without NaN percentages or broken charts", () => {
    const wrapper = mountPage(
      sampleReport({
        summary: {
          totalBookings: 0,
          completedCount: 0,
          confirmedCount: 0,
          pendingCount: 0,
          awaitingPaymentCount: 0,
          cancelledCount: 0,
          noShowCount: 0,
          expiredCount: 0,
          slotFullCount: 0,
          manualCancelledCount: 0,
          estimatedCompletedRevenueIdr: 0,
          confirmedPipelineIdr: 0,
          completionRate: null,
        },
        dailyTrend: [
          { date: "2026-11-28", total: 0, completed: 0, active: 0, lost: 0 },
        ],
        topPackages: [],
        peakHours: [{ hour: "09:00", count: 0 }],
        channels: [
          { key: "website", count: 0 },
          { key: "walk_in", count: 0 },
          { key: "phone", count: 0 },
          { key: "whatsapp", count: 0 },
        ],
      }),
    );

    expect(wrapper.text()).not.toContain("NaN");
    expect(wrapper.get("[data-kpi='completed']").text()).toContain(
      "No decided bookings yet",
    );
    expect(wrapper.get("[data-report-trend]").text()).toContain(
      "No bookings in this period yet.",
    );
    expect(wrapper.get("[data-report-packages]").text()).toContain(
      "No active or completed bookings in this period.",
    );
    expect(wrapper.get("[data-report-hours]").text()).toContain(
      "No start-time data in this period.",
    );
    expect(wrapper.find("[data-completion-ring]").exists()).toBe(false);
  });

  it("shows the completed count even when a tiny positive completion rate rounds to 0%", async () => {
    const wrapper = mountPage(
      sampleReport({
        summary: {
          ...sampleReport().summary,
          totalBookings: 201,
          completedCount: 1,
          confirmedCount: 0,
          pendingCount: 0,
          cancelledCount: 200,
          manualCancelledCount: 200,
          estimatedCompletedRevenueIdr: 265000,
          confirmedPipelineIdr: 0,
          completionRate: 0,
        },
      }),
    );

    expect(wrapper.get("[data-kpi='completed'] strong").text()).toBe("1");
    expect(wrapper.get("[data-kpi='completed']").text()).not.toContain(
      "No completed visits",
    );

    await wrapper.get("button[data-admin-locale='id']").trigger("click");
    await nextTick();
    expect(wrapper.get("[data-kpi='completed']").text()).toContain(
      "0% dari reservasi yang diputuskan",
    );
  });
});
