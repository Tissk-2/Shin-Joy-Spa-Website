<script setup lang="ts">
import { Link, router, usePage } from "@inertiajs/vue3";
import { Calendar } from "lucide-vue-next";
import { computed } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import { applyImageFallback } from "@/lib/media";
import { bookingUrl } from "@/lib/serviceSelection";
import type { AppPageProps, PackageData, PackageVariantData } from "@/types";

const props = withDefaults(
  defineProps<{
    servicePackage: PackageData;
    variant?: "full" | "compact";
  }>(),
  { variant: "full" },
);
const page = usePage<AppPageProps>();
const { tr } = useLanguage();
const isId = computed(() => (page.props.locale ?? "id") === "id");
const isCompact = computed(() => props.variant === "compact");

const name = computed(() =>
  isId.value ? props.servicePackage.nameId : props.servicePackage.nameEn,
);
const description = computed(() =>
  isId.value ? props.servicePackage.descId : props.servicePackage.descEn,
);
const benefit = computed(() => {
  const value = isId.value
    ? props.servicePackage.benefitId
    : props.servicePackage.benefitEn;
  return value?.trim() || null;
});
const isVip = computed(() => Boolean(props.servicePackage.isVip));
const detailUrl = computed(
  () => `/booking?service=${props.servicePackage.slug}`,
);
const durationRangeLabel = computed(() => {
  const durations = [
    ...new Set(
      props.servicePackage.variants
        .map((variant) => variant.duration)
        .filter((duration) => Number.isFinite(duration) && duration > 0),
    ),
  ].sort((left, right) => left - right);
  if (!durations.length) return null;
  const unit = isId.value ? "menit" : "min";
  const first = durations[0];
  const last = durations[durations.length - 1];
  return first === last ? `${first} ${unit}` : `${first}–${last} ${unit}`;
});

const startingPrice = computed(() => {
  const prices = props.servicePackage.variants
    .map((variant) => variant.price)
    .filter((price) => Number.isFinite(price) && price >= 0);
  return prices.length ? Math.min(...prices) : null;
});
const formattedStartingPrice = computed(() =>
  startingPrice.value === null
    ? tr("menu.unavailable")
    : `Rp ${new Intl.NumberFormat("id-ID").format(startingPrice.value)}`,
);

function sortVariants(variants: readonly PackageVariantData[]) {
  return [...variants].sort(
    (left, right) =>
      left.duration - right.duration || left.mode.localeCompare(right.mode),
  );
}

const regularVariants = computed(() =>
  sortVariants(
    props.servicePackage.variants.filter(
      (variant) => variant.mode === "regular",
    ),
  ),
);
const doubleTherapistVariants = computed(() =>
  sortVariants(
    props.servicePackage.variants.filter(
      (variant) => variant.mode === "double_therapist",
    ),
  ),
);
const primaryVariants = computed(() =>
  regularVariants.value.length
    ? regularVariants.value
    : sortVariants(props.servicePackage.variants),
);
const extensions = computed(() => {
  const availableModes = new Set(
    props.servicePackage.variants.map((variant) => variant.mode),
  );
  return [...props.servicePackage.extensions]
    .filter((extension) => availableModes.has(extension.mode))
    .sort(
      (left, right) =>
        left.duration - right.duration || left.mode.localeCompare(right.mode),
    );
});

function modeLabel(mode: string): string {
  if (mode === "double_therapist") return tr("menu.doubleTherapist");
  return tr("menu.regular");
}

function durationLabel(duration: number): string {
  return `${duration} ${isId.value ? "menit" : "min"}`;
}

function formatPriceFull(price: number): string {
  return `Rp ${new Intl.NumberFormat("id-ID").format(price)}`;
}

const pricingScopeLabel = computed(() => {
  const min = props.servicePackage.minGuests ?? 1;
  const max = props.servicePackage.maxGuests ?? 4;
  const perPerson = props.servicePackage.pricingBasis === "per_person";
  if (min === max) {
    return tr(
      perPerson ? "menu.pricesPerPersonExact" : "menu.pricesPerBookingExact",
      { count: min },
    );
  }
  return tr(perPerson ? "menu.pricesPerPerson" : "menu.pricesPerBooking", {
    min,
    max,
  });
});

function variantBookingUrl(variant: PackageVariantData): string {
  return bookingUrl({
    service: props.servicePackage.slug,
    mode: variant.mode,
    duration: variant.duration,
    extension: "",
  });
}

function variantBookingLabel(variant: PackageVariantData): string {
  return `${tr("menu.cardCta")} ${name.value}, ${modeLabel(variant.mode)}, ${durationLabel(variant.duration)}, ${formatPriceFull(variant.price)}`;
}

function openVariantBooking(
  variant: PackageVariantData,
  event: MouseEvent,
): void {
  if (
    event.defaultPrevented ||
    event.button !== 0 ||
    event.metaKey ||
    event.ctrlKey ||
    event.shiftKey ||
    event.altKey
  ) {
    return;
  }
  if ((event.target as HTMLElement | null)?.closest("a")) {
    return;
  }
  router.visit(variantBookingUrl(variant));
}

function keepFocusedDisclosureVisible(event: FocusEvent): void {
  const summary = event.currentTarget;
  if (!(summary instanceof HTMLElement) || !summary.matches(":focus-visible")) {
    return;
  }

  const bounds = summary.getBoundingClientRect();
  if (bounds.top < 0 || bounds.bottom > window.innerHeight) {
    summary.scrollIntoView({
      block: "nearest",
      inline: "nearest",
      behavior: "instant",
    });
  }
}

function revealOpenedDisclosure(event: Event): void {
  const details = event.currentTarget;
  if (!(details instanceof HTMLDetailsElement) || !details.open) {
    return;
  }

  const reduced =
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const bounds = details.getBoundingClientRect();
  if (bounds.bottom > window.innerHeight) {
    details.scrollIntoView({
      block: "nearest",
      behavior: reduced ? "auto" : "smooth",
    });
  }
}
</script>

<template>
  <article
    class="package-menu-card"
    :class="[
      isVip ? 'package-menu-card--vip' : 'package-menu-card--regular',
      isCompact ? 'package-menu-card--compact' : '',
    ]"
    :aria-label="name"
    data-package-card
    :data-package-variant="variant"
  >
    <img
      v-if="servicePackage.image"
      :src="servicePackage.image"
      alt=""
      aria-hidden="true"
      class="sr-only"
      loading="lazy"
      decoding="async"
      @error="applyImageFallback"
    />
    <p
      v-if="!isCompact"
      class="package-menu-card__starting-price sr-only"
      data-starting-price
    >
      <template v-if="startingPrice !== null">{{
        `${tr("menu.from")} `
      }}</template>
      <span class="price-amount">{{ formattedStartingPrice }}</span>
    </p>

    <template v-if="isCompact">
      <header class="package-menu-card__header">
        <h3>{{ name }}</h3>
        <p class="package-menu-card__description">{{ description }}</p>
      </header>

      <div class="package-menu-card__compact-foot">
        <div class="package-menu-card__compact-meta">
          <p
            class="package-menu-card__starting-price package-menu-card__starting-price--visible"
            data-starting-price
          >
            <template v-if="startingPrice !== null">{{
              `${tr("menu.from")} `
            }}</template>
            <span class="price-amount">{{ formattedStartingPrice }}</span>
          </p>
          <p class="package-menu-card__durations">
            <template v-if="durationRangeLabel"
              >{{ durationRangeLabel }} · </template
            ><span class="package-menu-card__type">{{
              isVip ? tr("menu.packageVip") : tr("menu.packageRegular")
            }}</span>
          </p>
        </div>

        <Link
          class="package-menu-card__booking-link package-menu-card__booking-link--compact"
          :href="detailUrl"
          :aria-label="`${tr('menu.pickTime')}: ${name}`"
        >
          <Calendar aria-hidden="true" />
          {{ tr("menu.pickTime") }}
        </Link>
      </div>
    </template>

    <template v-else>
      <header class="package-menu-card__header">
        <p class="package-menu-card__type">
          {{ isVip ? tr("menu.packageVip") : tr("menu.packageRegular") }}
        </p>
        <h3>{{ name }}</h3>
        <p class="package-menu-card__description">{{ description }}</p>
        <p v-if="benefit" class="package-menu-card__benefit">{{ benefit }}</p>
        <p
          v-if="servicePackage.pricingVerified"
          class="package-menu-card__booking-note"
          data-pricing-scope
        >
          {{ pricingScopeLabel }}
        </p>
      </header>

      <table
        v-if="primaryVariants.length"
        class="package-menu-card__comparison"
        :aria-label="`${tr('menu.duration')} & ${tr('menu.price')}, ${name}`"
      >
        <thead>
          <tr>
            <th v-if="!regularVariants.length" scope="col">
              {{ tr("menu.mode") }}
            </th>
            <th scope="col">{{ tr("menu.duration") }}</th>
            <th scope="col">{{ tr("menu.price") }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="variant in primaryVariants"
            :key="variant.code"
            class="package-menu-card__row"
            @click="openVariantBooking(variant, $event)"
          >
            <td v-if="!regularVariants.length">
              {{ modeLabel(variant.mode) }}
            </td>
            <th scope="row">
              <Link
                class="package-menu-card__row-link"
                :href="variantBookingUrl(variant)"
                :data-quick-book="variant.code"
                :aria-label="variantBookingLabel(variant)"
              >
                {{ durationLabel(variant.duration) }}
              </Link>
            </th>
            <td class="package-menu-card__row-price">
              {{ formatPriceFull(variant.price) }}
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="package-menu-card__unavailable">
        {{ tr("menu.unavailable") }}
      </p>

      <details
        v-if="regularVariants.length && doubleTherapistVariants.length"
        class="package-menu-card__optional"
        @toggle="revealOpenedDisclosure"
      >
        <summary @focus="keepFocusedDisclosureVisible">
          {{ tr("menu.doubleTherapist") }}
        </summary>
        <p class="package-menu-card__mode-hint" data-double-therapist-hint>
          {{ tr("menu.doubleTherapistHint") }}
        </p>
        <table class="package-menu-card__comparison">
          <thead>
            <tr>
              <th scope="col">{{ tr("menu.duration") }}</th>
              <th scope="col">{{ tr("menu.price") }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="variant in doubleTherapistVariants"
              :key="variant.code"
              class="package-menu-card__row"
              @click="openVariantBooking(variant, $event)"
            >
              <th scope="row">
                <Link
                  class="package-menu-card__row-link"
                  :href="variantBookingUrl(variant)"
                  :data-quick-book="variant.code"
                  :aria-label="variantBookingLabel(variant)"
                >
                  {{ durationLabel(variant.duration) }}
                </Link>
              </th>
              <td class="package-menu-card__row-price">
                {{ formatPriceFull(variant.price) }}
              </td>
            </tr>
          </tbody>
        </table>
      </details>

      <details
        v-if="extensions.length"
        class="package-menu-card__optional"
        @toggle="revealOpenedDisclosure"
      >
        <summary @focus="keepFocusedDisclosureVisible">
          {{ tr("menu.extension") }}
        </summary>
        <table class="package-menu-card__comparison">
          <thead>
            <tr>
              <th scope="col">{{ tr("menu.mode") }}</th>
              <th scope="col">{{ tr("menu.extension") }}</th>
              <th scope="col">{{ tr("menu.extensionPrice") }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="extension in extensions" :key="extension.code">
              <td>{{ modeLabel(extension.mode) }}</td>
              <th scope="row">{{ durationLabel(extension.duration) }}</th>
              <td>{{ formatPriceFull(extension.price) }}</td>
            </tr>
          </tbody>
        </table>
      </details>

      <div class="package-menu-card__action">
        <Link
          class="package-menu-card__booking-link"
          :href="detailUrl"
          :aria-label="`${tr('menu.cardCta')}: ${name}`"
        >
          <Calendar aria-hidden="true" />
          {{ `${tr("menu.cardCta")} ${name}` }}
        </Link>
      </div>
    </template>
  </article>
</template>
