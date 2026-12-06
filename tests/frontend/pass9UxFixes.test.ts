import { mount } from "@vue/test-utils";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { reactive } from "vue";

import AuthLayout from "@/layouts/AuthLayout.vue";
import Home from "@/pages/Home.vue";
import {
  classifyHttpFailure,
  onUnexpectedVisitFailure,
} from "@/lib/inertiaMutationError";
import type { Locale } from "@/types";

const state = vi.hoisted(() => ({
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
  state.page = makeReactive(state.page);
  return {
    Head: "span",
    Link: "a",
    router: { post: vi.fn(), reload: vi.fn(), get: vi.fn() },
    usePage: () => state.page,
    useForm: (data: Record<string, unknown>) =>
      makeReactive({ ...data, processing: false, errors: {} }),
  };
});

describe("inertiaMutationError helper (F1)", () => {
  it("classifies 429, 419/401, and 5xx statuses cleanly", () => {
    expect(classifyHttpFailure({ status: 429 })).toBe("rateLimit");
    expect(classifyHttpFailure({ status: 419 })).toBe("sessionExpired");
    expect(classifyHttpFailure({ status: 401 })).toBe("sessionExpired");
    expect(classifyHttpFailure({ status: 500 })).toBe("server");
    expect(classifyHttpFailure({ status: 503 })).toBe("server");
  });

  it("returns false from onHttpException and onNetworkError to suppress raw modals", () => {
    const seen: string[] = [];
    const callbacks = onUnexpectedVisitFailure((kind) => seen.push(kind));

    expect(
      callbacks.onHttpException({ status: 429 } as Parameters<
        typeof callbacks.onHttpException
      >[0]),
    ).toBe(false);
    expect(callbacks.onNetworkError(new Error("offline"))).toBe(false);
    expect(seen).toEqual(["rateLimit", "network"]);
  });
});

describe("tour video Pause control without hover/focus auto-pause (F2)", () => {
  beforeEach(() => {
    state.page.props.locale = "id";
    document.documentElement.lang = "id";
  });

  it("keeps Pause state intact across pointerenter and focusin until clicked", async () => {
    const pauseSpy = vi
      .spyOn(HTMLMediaElement.prototype, "pause")
      .mockImplementation(() => {});
    const playSpy = vi
      .spyOn(HTMLMediaElement.prototype, "play")
      .mockResolvedValue();

    try {
      const wrapper = mount(Home, { props: { categories: [] } });
      const video = wrapper.get("video.home-about__video");
      const frame = wrapper.get(".home-about__frame");
      const toggle = wrapper.get("[data-tour-toggle]");

      await video.trigger("play");
      expect(toggle.attributes("aria-pressed")).toBe("true");
      expect(toggle.attributes("aria-label")).toBe("Jeda video suasana");

      await frame.trigger("pointerenter");
      await frame.trigger("focusin");
      expect(pauseSpy).not.toHaveBeenCalled();
      expect(toggle.attributes("aria-pressed")).toBe("true");

      await toggle.trigger("click");
      expect(pauseSpy).toHaveBeenCalledTimes(1);
      expect(toggle.attributes("aria-pressed")).toBe("false");
      expect(toggle.attributes("aria-label")).toBe("Putar video suasana");

      // Contact primary CTA names Admin 1 explicitly and inline links carry newTab in aria-label (F6).
      expect(wrapper.get("#contact .home-visit__actions .btn--primary").text()).toContain(
        "WhatsApp Admin 1",
      );
      expect(
        wrapper.findAll("#contact .fact-phones__wa").map((a) => a.attributes("aria-label")),
      ).toEqual([
        "WhatsApp Admin 1 (membuka tab baru)",
        "WhatsApp Admin 2 (membuka tab baru)",
      ]);

      wrapper.unmount();
    } finally {
      pauseSpy.mockRestore();
      playSpy.mockRestore();
    }
  });
});

describe("AuthLayout <html lang> sync (F23)", () => {
  it("updates document.documentElement.lang when locale changes inside AuthLayout", async () => {
    const target = reactive(state.page.props);
    target.locale = "id";
    const wrapper = mount(AuthLayout, { slots: { default: "<p>Auth</p>" } });
    expect(document.documentElement.lang).toBe("id");

    target.locale = "en";
    await wrapper.vm.$nextTick();
    expect(document.documentElement.lang).toBe("en");
    wrapper.unmount();
  });
});
