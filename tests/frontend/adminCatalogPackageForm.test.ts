import { mount, type VueWrapper } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";

import PackageChoiceRows from "@/components/admin/catalog/PackageChoiceRows.vue";
import CatalogImageInput from "@/components/admin/catalog/CatalogImageInput.vue";
import PackageForm from "@/pages/admin/catalog/packages/Form.vue";

type Options = {
  onError: (errors: Record<string, string>) => void;
  onFinish: () => void;
};
const inertia = vi.hoisted(() => ({
  page: { props: { locale: "en" } },
  requests: [] as Array<{ url: string; data: FormData; options: Options }>,
}));
vi.mock("@inertiajs/vue3", async () => {
  const { reactive } = await import("vue");
  inertia.page = reactive(inertia.page);
  return {
    Link: "a",
    usePage: () => inertia.page,
    router: {
      post: (url: string, data: FormData, options: Options) =>
        inertia.requests.push({ url, data, options }),
      delete: vi.fn(),
    },
  };
});

const categories = [
  {
    id: 5,
    slug: "body-care",
    nameId: "Tubuh",
    nameEn: "Body",
    status: "published",
  },
] as const;
const draftPackage = {
  version: null,
  categoryId: null,
  slug: "",
  nameId: "",
  nameEn: "",
  descId: null,
  descEn: null,
  benefitId: null,
  benefitEn: null,
  isVip: false,
  displayOrder: 0,
  pricingBasis: null,
  minGuests: null,
  maxGuests: null,
  pricingVerified: false,
  pricingVerifiedBy: null,
  cover: null,
  variants: [],
  extensions: [],
  status: "draft",
  isPublished: false,
  can: {
    update: false,
    publish: false,
    archive: false,
    restore: false,
    delete: false,
    attestPricing: false,
  },
} as const;
let wrappers: VueWrapper[] = [];
function mountForm(packageItem = draftPackage) {
  const wrapper = mount(PackageForm, {
    attachTo: document.body,
    props: { categories, package: packageItem },
    global: {
      stubs: { AdminLayout: { template: "<section><slot /></section>" } },
    },
  });
  wrappers.push(wrapper);
  return wrapper;
}
beforeEach(() => {
  inertia.requests = [];
  inertia.page.props.locale = "en";
  let count = 0;
  vi.stubGlobal(
    "URL",
    Object.assign(URL, {
      createObjectURL: vi.fn(() => `blob:preview-${++count}`),
      revokeObjectURL: vi.fn(),
    }),
  );
});
afterEach(() => {
  wrappers.forEach((wrapper) => wrapper.unmount());
  wrappers = [];
  document.body.innerHTML = "";
  vi.unstubAllGlobals();
});

describe("admin package form", () => {
  it("uses package-specific bilingual identity and slug labels", async () => {
    const wrapper = mountForm();
    expect(wrapper.get('label[for="catalog-package-nameId"]').text()).toBe(
      "Indonesian package name",
    );
    expect(wrapper.get('label[for="catalog-package-nameEn"]').text()).toBe(
      "English package name",
    );
    expect(wrapper.get('label[for="catalog-package-slug"]').text()).toBe(
      "Package slug",
    );

    inertia.page.props.locale = "id";
    await nextTick();
    expect(wrapper.get('label[for="catalog-package-nameId"]').text()).toBe(
      "Nama paket dalam Bahasa Indonesia",
    );
    expect(wrapper.get('label[for="catalog-package-nameEn"]').text()).toBe(
      "Nama paket dalam Bahasa Inggris",
    );
    expect(wrapper.get('label[for="catalog-package-slug"]').text()).toBe(
      "Slug paket",
    );
  });

  it("submits only the approved update multipart contract and exact empty collection sentinels", async () => {
    const wrapper = mountForm({
      ...draftPackage,
      version: 0,
      categoryId: 5,
      slug: "warm-stone",
      nameId: "Batu Hangat",
      nameEn: "Warm Stone",
      isPublished: false,
    });
    await wrapper.get('[name="categoryId"]').setValue("5");
    await wrapper.get('[name="slug"]').setValue(" warm-stone ");
    await wrapper.get('[name="nameId"]').setValue(" Batu Hangat ");
    await wrapper.get('[name="nameEn"]').setValue(" Warm Stone ");
    await wrapper.get('[name="isVip"]').setValue(true);
    await wrapper.get('[name="displayOrder"]').setValue("2");
    await wrapper.get("form").trigger("submit");

    const request = inertia.requests[0];
    expect(request.url).toBe("/admin/catalog/packages/warm-stone");
    expect(Object.fromEntries(request.data.entries())).toEqual({
      _method: "patch",
      version: "0",
      categoryId: "5",
      slug: "warm-stone",
      nameId: "Batu Hangat",
      nameEn: "Warm Stone",
      descId: "",
      descEn: "",
      benefitId: "",
      benefitEn: "",
      isVip: "1",
      displayOrder: "2",
      pricingBasis: "",
      minGuests: "",
      maxGuests: "",
      removeCover: "0",
      variants: "[]",
      extensions: "[]",
    });
  });

  it("keeps published server identifiers immutable and posts the original update route and version", async () => {
    const wrapper = mountForm({
      ...draftPackage,
      version: 3,
      slug: "published-package",
      categoryId: 5,
      nameId: "Paket",
      nameEn: "Package",
      isPublished: true,
      variants: [
        {
          id: 7,
          code: "locked-code",
          mode: "regular",
          durationMinutes: 60,
          priceIdr: 120000,
          isActive: true,
          displayOrder: 0,
          isPublished: true,
        },
      ],
    });
    // Staff review 2026-11-26: fixed identifiers are not shown, but still posted.
    expect(wrapper.find('[name="slug"]').exists()).toBe(false);
    expect(wrapper.find('[name="variants.0.code"]').exists()).toBe(false);
    await wrapper.get("form").trigger("submit");
    const request = inertia.requests[0];
    expect(request.url).toBe("/admin/catalog/packages/published-package");
    expect(request.data.get("_method")).toBe("patch");
    expect(request.data.get("version")).toBe("3");
    expect(request.data.get("variants[0][id]")).toBe("7");
    expect(request.data.get("variants[0][code]")).toBe("locked-code");
    expect(request.data.get("slug")).toBe("published-package");
  });

  it("uses package lifecycle endpoints with the current version", async () => {
    const wrapper = mountForm({
      ...draftPackage,
      version: 9,
      slug: "draft-package",
      nameId: "Paket",
      nameEn: "Package",
      can: { ...draftPackage.can, publish: true },
    });
    await wrapper
      .get('[data-catalog-action="draft-package-publish"]')
      .trigger("click");
    const confirm = document.querySelector<HTMLButtonElement>(
      "[data-lifecycle-confirm]",
    )!;
    confirm.click();
    // One request: confirming inside the save bar must not also save the package.
    expect(inertia.requests).toHaveLength(1);
    expect(inertia.requests[0]).toMatchObject({
      url: "/admin/catalog/packages/draft-package/publish",
      data: { version: 9 },
    });
  });

  it("posts owner attestation with the current version and pricing coverage", async () => {
    const wrapper = mountForm({
      ...draftPackage,
      version: 4,
      slug: "priced-package",
      nameId: "Paket",
      nameEn: "Package",
      can: { ...draftPackage.can, attestPricing: true },
    });

    await wrapper.get('[name="pricingBasis"]').setValue("per_person");
    await wrapper.get('[name="minGuests"]').setValue("1");
    await wrapper.get('[name="maxGuests"]').setValue("4");
    await wrapper.get("[data-pricing-attest]").trigger("click");

    const request = inertia.requests[0];
    expect(request.url).toBe("/admin/catalog/packages/priced-package/pricing");
    expect(request.data).toEqual({
      version: 4,
      pricingBasis: "per_person",
      minGuests: 1,
      maxGuests: 4,
    });
  });

  it("shows attestation only to authorized owners and exposes the verifier", () => {
    const verifiedPackage = {
      ...draftPackage,
      version: 2,
      slug: "priced-package",
      nameId: "Paket",
      nameEn: "Package",
      pricingBasis: "per_booking" as const,
      minGuests: 2,
      maxGuests: 4,
      pricingVerified: true,
      pricingVerifiedBy: {
        id: 3,
        name: "Owner",
        email: "owner@example.test",
      },
    };

    const admin = mountForm(verifiedPackage);
    expect(admin.find("[data-pricing-attest]").exists()).toBe(false);
    expect(admin.text()).toContain("Verified");
    expect(admin.text()).toContain("owner@example.test");

    const owner = mountForm({
      ...verifiedPackage,
      can: { ...draftPackage.can, attestPricing: true },
    });
    expect(owner.find("[data-pricing-attest]").exists()).toBe(true);
  });

  it.each(["variant", "extension", "metadata", "cover"])(
    "requires saving unsaved %s edits before attesting stored prices",
    async (edit) => {
      const row = {
        id: 7,
        code: "base",
        mode: "regular",
        durationMinutes: 60,
        priceIdr: 100000,
        isActive: true,
        displayOrder: 0,
        isPublished: true,
      };
      const wrapper = mountForm({
        ...draftPackage,
        version: 1,
        slug: "priced-package",
        nameId: "Paket",
        nameEn: "Package",
        variants: [row],
        extensions: [{ ...row, id: 8, code: "extra", durationMinutes: 30 }],
        can: { ...draftPackage.can, attestPricing: true },
      });
      if (edit === "variant" || edit === "extension") {
        await wrapper.get(`[name="${edit}s.0.priceIdr"]`).setValue("200000");
      } else if (edit === "metadata") {
        await wrapper.get('[name="nameEn"]').setValue("Changed package");
      } else {
        wrapper
          .getComponent(CatalogImageInput)
          .vm.$emit("change", new File(["x"], "cover.png"));
      }
      await nextTick();
      const button = wrapper.get<HTMLButtonElement>("[data-pricing-attest]");
      expect(button.element.disabled).toBe(true);
      expect(wrapper.text()).toContain(
        "Save your other changes, then reopen this package before verifying pricing.",
      );
      inertia.page.props.locale = "id";
      await nextTick();
      expect(wrapper.text()).toContain(
        "Simpan perubahan lainnya, lalu buka kembali paket ini sebelum memverifikasi harga.",
      );
      button.element.removeAttribute("disabled");
      await button.trigger("click");
      expect(inertia.requests).toHaveLength(0);
    },
  );

  it("maps attestation validation errors to the pricing section", async () => {
    const wrapper = mountForm({
      ...draftPackage,
      version: 1,
      slug: "priced-package",
      nameId: "Paket",
      nameEn: "Package",
      can: { ...draftPackage.can, attestPricing: true },
    });

    await wrapper.get("[data-pricing-attest]").trigger("click");
    inertia.requests[0].options.onError({
      maxGuests: "Guests must be between 1 and 4.",
    });
    inertia.requests[0].options.onFinish();
    await nextTick();

    expect(wrapper.text()).toContain("Guests must be between 1 and 4.");
  });

  it("emits immutable choice arrays and maps exact nested errors to their field", async () => {
    const wrapper = mount(PackageChoiceRows, {
      props: {
        kind: "variants",
        rows: [],
        errors: { "variants.0.code": "Taken" },
      },
    });
    await wrapper.get("[data-choice-add]").trigger("click");
    const first = wrapper.emitted(
      "update:rows",
    )?.[0]?.[0] as readonly unknown[];
    await wrapper.setProps({ rows: first });
    await wrapper.get('[name="variants.0.code"]').setValue(" new-code ");
    const second = wrapper.emitted("update:rows")?.[1]?.[0] as readonly {
      code: string;
    }[];
    expect(second).not.toBe(first);
    expect(second[0]).not.toBe((first as readonly object[])[0]);
    expect(second[0].code).toBe(" new-code ");
    expect(
      wrapper.get('[name="variants.0.code"]').attributes("aria-invalid"),
    ).toBe("true");
  });

  it("keeps nested identifier and active-state errors visible and associated", () => {
    const wrapper = mount(PackageChoiceRows, {
      props: {
        kind: "extensions",
        rows: [
          {
            clientKey: "existing-extension",
            id: 8,
            code: "extra",
            mode: "regular",
            durationMinutes: "30",
            priceIdr: "50000",
            isActive: true,
            displayOrder: "0",
            isPublished: false,
          },
        ],
        errors: {
          "extensions.0.id": "This option does not belong to this package.",
          "extensions.0.isActive": "This option cannot be active.",
        },
      },
    });
    expect(wrapper.text()).toContain("This option does not belong");
    const row = wrapper.get('[data-choice-row="extensions.0"]');
    expect(row.attributes("aria-invalid")).toBe("true");
    expect(row.attributes("aria-describedby")).toContain(
      "extensions.0.id-error",
    );
    const active = wrapper.get<HTMLInputElement>(
      '[name="extensions.0.isActive"]',
    );
    expect(active.attributes("aria-invalid")).toBe("true");
    expect(active.attributes("aria-describedby")).toContain(
      "extensions.0.isActive-error",
    );
    expect(wrapper.get("#extensions\\.0\\.isActive-error").text()).toContain(
      "This option cannot be active",
    );
  });

  it("keeps variant identifier and active-state errors visible and associated", () => {
    const wrapper = mount(PackageChoiceRows, {
      props: {
        kind: "variants",
        rows: [
          {
            clientKey: "existing-variant",
            id: 6,
            code: "base",
            mode: "regular",
            durationMinutes: "60",
            priceIdr: "120000",
            isActive: false,
            displayOrder: "0",
            isPublished: false,
          },
        ],
        errors: {
          "variants.0.id": "This option does not belong to this package.",
          "variants.0.isActive": "This option cannot be active.",
        },
      },
    });
    expect(wrapper.get("#variants\\.0\\.id-error").text()).toContain(
      "This option does not belong",
    );
    expect(
      wrapper.get('[name="variants.0.isActive"]').attributes("aria-invalid"),
    ).toBe("true");
  });

  it("keeps stale nested errors visible and locks repeat submission while processing", async () => {
    const wrapper = mountForm();
    await wrapper.get("form").trigger("submit");
    await wrapper.get("form").trigger("submit");
    expect(inertia.requests).toHaveLength(1);
    inertia.requests[0].options.onError({
      version: "Stale version",
      "variants.0.code": "Taken",
    });
    inertia.requests[0].options.onFinish();
    await nextTick();
    expect(wrapper.text()).toContain("Stale version");
    expect(wrapper.text()).toContain("Taken");
  });

  // Catches the save button scrolling out of reach, dead section links and prices read as bare numbers.
  it("keeps save alone in the sticky bar, links every section and shows rupiah prices", () => {
    const wrapper = mountForm({
      ...draftPackage,
      variants: [
        {
          id: 7,
          code: "base",
          mode: "regular",
          durationMinutes: 60,
          priceIdr: 1250000,
          isActive: true,
          displayOrder: 0,
          isPublished: false,
        },
      ],
      can: { ...draftPackage.can, update: true, publish: true },
    });
    const bar = wrapper.get(".catalog-savebar");
    expect(bar.find('button[type="submit"]').exists()).toBe(true);
    // Archive and the other lifecycle actions stay out of the sticky save bar.
    expect(bar.find("[data-catalog-action]").exists()).toBe(false);
    expect(
      wrapper.get(".catalog-lifecycle").find("[data-catalog-action]").exists(),
    ).toBe(true);
    const targets = wrapper
      .findAll(".admin-jump a")
      .map((link) => link.attributes("href"));
    expect(targets).toEqual([
      "#package-details",
      "#package-photos",
      "#package-pricing",
      "#package-variants",
      "#package-extensions",
    ]);
    for (const target of targets)
      expect(wrapper.find(target!).exists()).toBe(true);
    expect(
      wrapper.findAll("[data-price-hint]").map((hint) => hint.text()),
    ).toEqual(["Rp 1.250.000"]);
  });

  // Staff review 2026-11-26: the price check read like a form state, not a task.
  it("names the price check's state and what it means for guests", () => {
    const owner = { ...draftPackage.can, attestPricing: true };
    const unverified = mountForm({ ...draftPackage, can: owner });
    expect(unverified.get("[data-pricing-state]").text()).toBe("Not verified");
    expect(unverified.get("[data-pricing-effect]").text()).toContain(
      "1 person only",
    );
    expect(
      unverified.get<HTMLSelectElement>('[name="pricingBasis"]').element
        .options[0].text,
    ).toBe("Choose a pricing basis");
    expect(unverified.get("[data-pricing-attest]").classes()).toContain(
      "catalog-control--primary",
    );

    const verified = mountForm({
      ...draftPackage,
      pricingBasis: "per_person" as const,
      minGuests: 1,
      maxGuests: 2,
      pricingVerified: true,
      pricingVerifiedBy: { id: 3, name: "Owner", email: "owner@example.test" },
      can: owner,
    });
    expect(verified.get("[data-pricing-state]").text()).toBe("Verified");
    expect(verified.find("[data-pricing-effect]").exists()).toBe(false);
    expect(verified.get("[data-pricing-attest]").classes()).not.toContain(
      "catalog-control--primary",
    );
  });

  // Staff review 2026-11-26: options were reordered by typing numbers, and fixed codes filled a column.
  it("moves options with buttons, renumbers them and shows a code only on new options", async () => {
    const option = (
      clientKey: string,
      isPublished: boolean,
      order: string,
    ) => ({
      clientKey,
      ...(isPublished ? { id: clientKey.length } : {}),
      code: `${clientKey}-code`,
      mode: "regular" as const,
      durationMinutes: "60",
      priceIdr: "100000",
      isActive: true,
      displayOrder: order,
      isPublished,
    });
    const wrapper = mount(PackageChoiceRows, {
      props: {
        kind: "variants",
        rows: [
          option("a", true, "5"),
          option("bb", true, "7"),
          option("c", false, "9"),
        ],
      },
    });
    const up = wrapper.findAll("[data-choice-up]");
    const down = wrapper.findAll("[data-choice-down]");
    expect(up[0].attributes("disabled")).toBeDefined();
    expect(down[2].attributes("disabled")).toBeDefined();
    expect(up[0].attributes("aria-label")).toBe("Move up");
    await down[0].trigger("click");
    const moved = wrapper.emitted("update:rows")?.[0]?.[0] as readonly {
      clientKey: string;
      displayOrder: string;
    }[];
    expect(moved.map((row) => [row.clientKey, row.displayOrder])).toEqual([
      ["bb", "0"],
      ["a", "1"],
      ["c", "2"],
    ]);
    expect(wrapper.find('[name="variants.0.code"]').exists()).toBe(false);
    expect(wrapper.find('[name="variants.0.displayOrder"]').exists()).toBe(
      false,
    );
    expect(
      wrapper.get<HTMLInputElement>('[name="variants.2.code"]').element.value,
    ).toBe("c-code");
    expect(wrapper.get('[data-choice-row="variants.2"]').text()).toContain(
      "It cannot change once published.",
    );
  });

  it("warns non-owners before saving pricing changes or new active variants, and flags pending bookings", async () => {
    const verifiedPublished = {
      ...draftPackage,
      version: 5,
      categoryId: 5,
      slug: "signature-massage",
      nameId: "Pijat",
      nameEn: "Massage",
      pricingBasis: "per_person" as const,
      minGuests: 1,
      maxGuests: 3,
      pricingVerified: true,
      status: "published" as const,
      isPublished: true,
      pendingBookingsCount: 2,
      variants: [
        {
          id: 11,
          code: "base-60",
          mode: "regular" as const,
          durationMinutes: 60,
          priceIdr: 180000,
          isActive: true,
          displayOrder: 0,
          isPublished: true,
        },
      ],
      can: { ...draftPackage.can, update: true, attestPricing: false },
    };

    const staff = mountForm(verifiedPublished);
    expect(staff.get("[data-pending-bookings-warning]").text()).toContain("2");
    expect(staff.find("[data-non-owner-pricing-warning]").exists()).toBe(false);
    expect(staff.find("[data-unmapped-variant-warning]").exists()).toBe(false);

    // Changing a variant price warns staff that Owner verification will be cleared.
    await staff.get('[name="variants.0.priceIdr"]').setValue("200000");
    await nextTick();
    expect(staff.get("[data-non-owner-pricing-warning]").text()).toContain(
      "limit this package to 1 guest",
    );

    // Adding a new active variant on a published package warns that rooms must be mapped by Owner.
    await staff.get("#package-variants [data-choice-add]").trigger("click");
    await nextTick();
    expect(staff.get("[data-unmapped-variant-warning]").text()).toContain(
      "no compatible rooms until the owner assigns them",
    );

    // Owners do not see the non-owner warnings.
    const owner = mountForm({
      ...verifiedPublished,
      can: { ...verifiedPublished.can, attestPricing: true },
    });
    await owner.get('[name="variants.0.priceIdr"]').setValue("200000");
    await owner.get("#package-variants [data-choice-add]").trigger("click");
    await nextTick();
    expect(owner.find("[data-non-owner-pricing-warning]").exists()).toBe(false);
    expect(owner.find("[data-unmapped-variant-warning]").exists()).toBe(false);
    expect(owner.find("[data-pending-bookings-warning]").exists()).toBe(true);
  });
});
