<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { ChevronDown, ChevronUp, MapPin, Pause, Play } from "lucide-vue-next";
import { computed, nextTick, onMounted, onUnmounted, ref } from "vue";
import PackageMenuCard from "@/components/PackageMenuCard.vue";
import { useContactInformation } from "@/composables/useContactInformation";
import { useLanguage } from "@/composables/useLanguage";
import faqs from "@/data/faq";
import MainLayout from "@/layouts/MainLayout.vue";
import type { PublicCatalogCategoryData } from "@/types";

const props = defineProps<{
  categories: readonly PublicCatalogCategoryData[];
}>();
const { language, tr } = useLanguage();
const contactInformation = useContactInformation();

const visibleCategories = computed(() =>
  props.categories.filter((category) => category.packages.length > 0),
);
const title = computed(() => tr("meta.tagline"));

const mapContainer = ref<HTMLElement | null>(null);
const mapLoaded = ref(false);
const mapFrameReady = ref(false);
const compactMap = ref(false);
const mapExpanded = ref(false);
let mapObserver: IntersectionObserver | null = null;
let mapMediaQuery: MediaQueryList | null = null;

const showMapFrame = computed(() => !compactMap.value || mapExpanded.value);

function setupMapObserver(): void {
  if (compactMap.value || mapLoaded.value) return;
  const container = mapContainer.value;
  if (!container) return;
  if (typeof IntersectionObserver === "undefined") {
    mapLoaded.value = true;
    return;
  }
  mapObserver?.disconnect();
  mapObserver = new IntersectionObserver(
    (entries) => {
      if (!entries.some((entry) => entry.isIntersecting)) return;
      mapLoaded.value = true;
      mapObserver?.disconnect();
      mapObserver = null;
    },
    { rootMargin: "250px 0px" },
  );
  mapObserver.observe(container);
}

function handleMapViewportChange(event: MediaQueryListEvent): void {
  compactMap.value = event.matches;
  if (!event.matches) {
    setupMapObserver();
  }
}

function toggleCompactMap(): void {
  mapExpanded.value = !mapExpanded.value;
  if (mapExpanded.value) {
    mapLoaded.value = true;
  }
}

// Keep the tour clip off the initial load and respect reduced motion.
const tourVideo = ref<HTMLVideoElement | null>(null);
const tourActivated = ref(false);
const tourPlaying = ref(false);
const tourPausedByUser = ref(false);
const tourSuspended = ref(false);
let tourObserver: IntersectionObserver | null = null;

function prefersReducedMotion(): boolean {
  return (
    typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(prefers-reduced-motion: reduce)").matches
  );
}

function startTourPlayback(): void {
  const el = tourVideo.value;
  if (!el) return;
  if (!tourActivated.value) {
    tourActivated.value = true;
    nextTick(() => {
      const target = tourVideo.value;
      if (!target) return;
      target.load();
      void target.play()?.catch(() => {
        tourPlaying.value = false;
      });
    });
    return;
  }
  void el.play()?.catch(() => {
    tourPlaying.value = false;
  });
}

function toggleTourVideo(): void {
  const el = tourVideo.value;
  if (!el) return;
  tourSuspended.value = false;
  if (tourPlaying.value) {
    tourPausedByUser.value = true;
    el.pause();
    tourPlaying.value = false;
    return;
  }
  tourPausedByUser.value = false;
  startTourPlayback();
}

function suspendTourLoop(): void {
  const el = tourVideo.value;
  if (!el || !tourPlaying.value || tourPausedByUser.value) return;
  tourSuspended.value = true;
  el.pause();
}

function shouldSaveData(): boolean {
  if (typeof navigator === "undefined") return false;
  const conn = (
    navigator as Navigator & {
      connection?: { saveData?: boolean; effectiveType?: string };
    }
  ).connection;
  if (!conn) return false;
  return (
    conn.saveData === true ||
    conn.effectiveType === "slow-2g" ||
    conn.effectiveType === "2g" ||
    conn.effectiveType === "3g"
  );
}

function resumeTourLoop(): void {
  if (
    !tourSuspended.value ||
    tourPausedByUser.value ||
    prefersReducedMotion() ||
    shouldSaveData()
  )
    return;
  tourSuspended.value = false;
  startTourPlayback();
}

function setupTourObserver(): void {
  const el = tourVideo.value;
  if (!el || typeof IntersectionObserver === "undefined") return;
  tourObserver = new IntersectionObserver(
    (entries) => {
      const visible = entries.some((entry) => entry.isIntersecting);
      if (visible) {
        if (
          !tourPausedByUser.value &&
          !prefersReducedMotion() &&
          !shouldSaveData()
        ) {
          startTourPlayback();
        }
      } else if (tourPlaying.value) {
        el.pause();
      }
    },
    { rootMargin: "200px 0px" },
  );
  tourObserver.observe(el);
}

onMounted(() => {
  if (typeof window !== "undefined" && typeof window.matchMedia === "function") {
    mapMediaQuery = window.matchMedia("(max-width: 859px)");
    compactMap.value = mapMediaQuery.matches;
    mapMediaQuery.addEventListener?.("change", handleMapViewportChange);
  }
  setupMapObserver();
  setupTourObserver();
});

onUnmounted(() => {
  mapMediaQuery?.removeEventListener?.("change", handleMapViewportChange);
  mapMediaQuery = null;
  mapObserver?.disconnect();
  mapObserver = null;
  tourObserver?.disconnect();
  tourObserver = null;
});
</script>

<style scoped>
/* Hallmark · checked: 2026-12-05 · genre: editorial (inferred) · copy: verbatim
 * floor: 0 FAIL · fixed: 15 (6a, 7a, 18, 26b, 39b, 48, 49, 50, 54, 63, 75, 81, F15, F16, F19) · structural: 6 printed (44c, 58, 59, 77, 78, 79)
 * finish-review: subagent · 5 findings · 5 resolved · gap: 6 structural notes deferred to full redesign
 * built: the project · redesign: polish · v2.0.0 */
.hero-title {
  font-family: var(--font-display);
  font-weight: 400;
  font-size: clamp(1.85rem, 3.2vw, 2.65rem);
  line-height: 1.2;
  letter-spacing: 0.02em;
  overflow-wrap: break-word;
  min-width: 0;
}
.hero-title__accent {
  display: block;
  font-family: inherit;
  font-weight: inherit;
  font-size: inherit;
  letter-spacing: inherit;
}

/* About and visit: text on one side, facts or the map on the other. */
.home-about,
.home-visit {
  display: grid;
  gap: clamp(2rem, 5vw, 4.5rem);
  align-items: start;
}
@media (min-width: 860px) {
  .home-about {
    grid-template-columns: minmax(0, 1fr) minmax(260px, 310px);
    align-items: center;
  }
  .home-visit {
    grid-template-columns: minmax(0, 6fr) minmax(0, 5fr);
  }
}
.home-about__body {
  display: grid;
  gap: 2rem;
}
.home-about__intro p {
  margin-top: 1.2rem;
  max-width: 60ch;
  color: var(--text-muted);
}
.home-about__media {
  margin: 0;
  width: 100%;
  max-width: 310px;
  justify-self: center;
}
.home-about__frame {
  position: relative;
  overflow: hidden;
  aspect-ratio: 9 / 16;
  border: 1px solid var(--line);
  border-radius: var(--r-md);
  background: var(--surface);
}
.home-about__video {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.home-about__toggle {
  position: absolute;
  right: 0.75rem;
  bottom: 0.75rem;
  display: inline-grid;
  place-items: center;
  width: 44px;
  height: 44px;
  border: 1px solid var(--overlay-control-border);
  border-radius: 999px;
  background: var(--overlay-control-bg);
  color: var(--on-plum);
  cursor: pointer;
  transition:
    background-color 0.15s ease,
    transform 0.12s var(--ease-out-expo);
}
.home-about__toggle:hover {
  background: var(--overlay-control-bg-hover);
}
.home-about__toggle:active {
  transform: scale(0.96);
}
.home-about__toggle:disabled,
.home-about__toggle[aria-disabled="true"] {
  opacity: 0.55;
  cursor: not-allowed;
  transform: none;
}
.home-about__toggle:focus-visible {
  outline: 2px solid var(--on-plum);
  outline-offset: 2px;
}
@media (prefers-reduced-motion: reduce) {
  .home-about__toggle {
    transition: background-color 0.15s linear;
  }
  .home-about__toggle:active {
    transform: none;
  }
}
.home-about__toggle svg {
  width: 1.05rem;
  height: 1.05rem;
}

.fact-list {
  display: grid;
  margin: 0;
}
.fact-list > div {
  display: grid;
  gap: 0.25rem;
  padding-block: 1.1rem;
  border-top: 1px solid var(--line);
}
.fact-list > div:last-child {
  border-bottom: 1px solid var(--line);
}
.fact-list dt {
  font-weight: 700;
  color: var(--ink);
}
.fact-list dd {
  margin: 0;
  color: var(--text-muted);
}
.fact-list dd a {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  color: var(--rose-strong);
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
}
.fact-phones {
  display: grid;
  gap: 0.1rem;
}
.fact-phones__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.15rem 0.55rem;
}
.fact-phones__label {
  min-width: 4.5rem;
  font-size: 0.85rem;
  font-weight: 700;
  color: var(--ink);
}
.fact-phones__wa {
  font-size: 0.85rem;
  color: var(--text-muted);
}
@media (max-width: 360px) {
  .fact-phones {
    gap: 0.65rem;
  }
  .fact-phones__row {
    gap: 0 0.75rem;
  }
  .fact-phones__label {
    flex-basis: 100%;
    min-width: 0;
    line-height: 1.25;
  }
}
.home-visit .fact-list {
  margin-top: 1.8rem;
}
@media (min-width: 560px) {
  .home-visit .fact-list > div {
    grid-template-columns: 11rem minmax(0, 1fr);
    gap: 1rem;
  }
}

.home-visit__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  margin-top: 1.8rem;
}
.home-visit__actions .btn,
.hero__cta .btn {
  white-space: nowrap;
}
@media (max-width: 420px) {
  .home-visit__actions .btn,
  .hero__cta .btn {
    width: 100%;
  }
  .hero__cta {
    gap: 0.75rem;
  }
}

/* Same box as the map it replaces, so nothing moves when the map loads. */
.home-visit__map {
  display: grid;
  gap: 0.75rem;
}
.home-visit__map-frame {
  position: relative;
}
.home-visit__map-toggle {
  display: inline-flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
  width: 100%;
  min-height: 48px;
  padding: 0.7rem 1rem;
  border: 1px solid var(--line);
  border-radius: var(--r-md);
  background: var(--panel);
  color: var(--ink);
  font: inherit;
  font-size: 0.9rem;
  font-weight: 700;
  cursor: pointer;
  transition:
    background-color 0.15s ease,
    border-color 0.15s ease;
}
.home-visit__map-toggle:hover {
  border-color: var(--gold-deep);
  background: var(--surface);
}
.home-visit__map-toggle:focus-visible {
  outline: 2px solid var(--rose-strong);
  outline-offset: 2px;
}
.home-visit__map-toggle-label {
  display: inline-flex;
  align-items: center;
  gap: 0.55rem;
}
.home-visit__map-toggle-icon {
  width: 1.05rem;
  height: 1.05rem;
  flex: none;
  color: var(--gold-deep);
}
.home-visit__map-toggle-chevron {
  width: 1.05rem;
  height: 1.05rem;
  flex: none;
  color: var(--text-muted);
}
.map-placeholder,
.home-visit__map iframe {
  display: block;
  width: 100%;
  aspect-ratio: 4 / 3;
  border: 1px solid var(--line);
  border-radius: var(--r-md);
}
.home-visit__map iframe {
  position: relative;
  z-index: 1;
  background: transparent;
}
.map-placeholder {
  display: grid;
  place-content: center;
  justify-items: center;
  gap: 0.6rem;
  padding: 1.5rem;
  background: var(--surface);
  color: var(--ink);
  text-align: center;
}
.map-placeholder--underlay {
  position: absolute;
  inset: 0;
}
.map-placeholder__pin {
  width: 2rem;
  height: 2rem;
  color: var(--gold-deep);
  stroke-width: 1.5;
}
.map-placeholder__address {
  max-width: 22rem;
  font-weight: 600;
  color: var(--ink);
}
/* Stacked under the details, an empty 4:3 box would only push the page down. */
@media (max-width: 859px) {
  .map-placeholder:not(.map-placeholder--underlay) {
    aspect-ratio: auto;
  }
}
@media (max-width: 640px) {
  .public-catalog--home {
    padding-bottom: 1.75rem;
  }
  .public-catalog--home .official-menu__header {
    margin-bottom: 1.35rem;
  }
  .home-about__body {
    gap: 1.25rem;
  }
  .home-visit .fact-list {
    margin-top: 1rem;
  }
  .fact-list > div {
    padding-block: 0.85rem;
  }
  .home-visit__actions {
    margin-top: 1.25rem;
  }
}
</style>

<template>
  <Head
    :title="
      title.includes('Shin Joy Spa') ? title : `${title} · Shin Joy Spa Malang`
    "
  />

  <MainLayout>
    <section class="hero">
      <div class="hero__media">
        <!-- Same srcset and sizes as the preload in app.blade.php. The photo
             covers the hero (2000x1180, at most 880px tall), so it is drawn
             at the wider of 100vw and 156vh. -->
        <img
          src="/img/hero.webp"
          srcset="/img/hero-1600.webp 1600w, /img/hero.webp 2000w"
          sizes="(min-aspect-ratio: 39/23) 100vw, 156vh"
          :alt="tr('hero.title')"
          fetchpriority="high"
        />
      </div>
      <div class="hero__scrim"></div>
      <div class="container hero__inner">
        <h1 class="hero-title reveal" data-delay="1">
          {{ tr("hero.heading") }}
          <span class="hero-title__accent">{{ tr("hero.headingAccent") }}</span>
        </h1>
        <p class="reveal" data-delay="2">{{ tr("hero.sub") }}</p>
        <div class="hero__cta reveal" data-delay="3">
          <Link class="btn btn--primary btn--lg" href="/booking">{{
            tr("hero.cta1")
          }}</Link>
          <Link class="btn btn--on-dark btn--lg" href="/#menu">{{
            tr("hero.cta2")
          }}</Link>
        </div>
      </div>
    </section>

    <section
      id="menu"
      class="official-menu public-catalog public-catalog--home section"
      aria-labelledby="menu-title"
    >
      <div class="container">
        <header class="official-menu__header">
          <h2 id="menu-title">{{ tr("menu.title") }}</h2>
          <p>{{ tr("menu.sub") }}</p>
        </header>
        <div v-if="visibleCategories.length" class="public-catalog__categories">
          <section
            v-for="category in visibleCategories"
            :key="category.slug"
            class="public-catalog__category"
            :data-catalog-category="category.slug"
            :aria-labelledby="`home-category-${category.slug}`"
          >
            <header class="sr-only">
              <h3 :id="`home-category-${category.slug}`">
                {{ language === "id" ? category.nameId : category.nameEn }}
              </h3>
            </header>
            <div
              class="official-menu__grid public-catalog__grid public-catalog__grid--compact"
            >
              <PackageMenuCard
                v-for="servicePackage in category.packages"
                :key="servicePackage.slug"
                :service-package="servicePackage"
                variant="compact"
              />
            </div>
          </section>
        </div>
        <div v-else class="public-catalog__empty" data-catalog-empty>
          <h3>{{ tr("menu.emptyTitle") }}</h3>
          <p>{{ tr("menu.emptyBody") }}</p>
        </div>
        <footer v-if="visibleCategories.length" class="home-menu-footer">
          <Link
            class="home-menu-footer__link"
            href="/services"
            data-home-full-menu
          >
            {{ tr("menu.fullPriceList") }}
          </Link>
        </footer>
      </div>
    </section>

    <section id="about" class="section" aria-labelledby="about-title">
      <div class="container home-about">
        <div class="home-about__body">
          <div class="home-about__intro">
            <h2 id="about-title" class="reveal">{{ tr("about.title") }}</h2>
            <p class="reveal" data-delay="1">{{ tr("about.body") }}</p>
          </div>
          <dl class="fact-list reveal" data-delay="2">
            <div>
              <dt>{{ tr("about.f1t") }}</dt>
              <dd>{{ tr("about.f1d") }}</dd>
            </div>
            <div>
              <dt>{{ tr("about.f2t") }}</dt>
              <dd>{{ tr("about.f2d") }}</dd>
            </div>
            <div>
              <dt>{{ tr("about.f3t") }}</dt>
              <dd>{{ tr("about.f3d") }}</dd>
            </div>
          </dl>
        </div>
        <div class="home-about__media reveal" data-delay="2">
          <div
            class="home-about__frame"
            @pointerenter="suspendTourLoop"
            @pointerleave="resumeTourLoop"
            @focusin="suspendTourLoop"
            @focusout="resumeTourLoop"
          >
            <video
              ref="tourVideo"
              class="home-about__video"
              :src="tourActivated ? '/img/shin-joy-tour.mp4' : undefined"
              poster="/img/shin-joy-tour-poster.webp"
              width="720"
              height="1280"
              muted
              loop
              playsinline
              preload="none"
              :aria-label="tr('about.videoLabel')"
              @play="tourPlaying = true"
              @pause="tourPlaying = false"
            />
            <button
              type="button"
              class="home-about__toggle"
              data-tour-toggle
              :aria-pressed="tourPlaying"
              :aria-label="
                tourPlaying ? tr('about.videoPause') : tr('about.videoPlay')
              "
              @click="toggleTourVideo"
            >
              <Pause v-if="tourPlaying" aria-hidden="true" />
              <Play v-else aria-hidden="true" />
            </button>
          </div>
        </div>
      </div>
    </section>

    <section id="faq" class="section tint" aria-labelledby="faq-title">
      <div class="container">
        <div class="section-head center">
          <h2 id="faq-title" class="reveal">{{ tr("faq.title") }}</h2>
        </div>
        <div class="faq reveal">
          <details v-for="faq in faqs" :key="faq.qId" class="faq-item">
            <summary>
              <span>{{ language === "id" ? faq.qId : faq.qEn }}</span>
              <span class="faq-ic" aria-hidden="true"></span>
            </summary>
            <div class="faq-a">{{ language === "id" ? faq.aId : faq.aEn }}</div>
          </details>
        </div>
      </div>
    </section>

    <section id="contact" class="section" aria-labelledby="contact-title">
      <div class="container home-visit">
        <div class="home-visit__body">
          <h2 id="contact-title" class="reveal">{{ tr("loc.title") }}</h2>
          <dl class="fact-list reveal" data-delay="1">
            <div>
              <dt>{{ tr("loc.addresst") }}</dt>
              <dd>{{ contactInformation.address }}</dd>
            </div>
            <div>
              <dt>{{ tr("loc.hourst") }}</dt>
              <dd>{{ contactInformation.hours }}</dd>
            </div>
            <div>
              <dt>{{ tr("loc.phonet") }}</dt>
              <dd class="fact-phones">
                <span
                  v-for="entry in contactInformation.phones"
                  :key="entry.phoneUrl"
                  class="fact-phones__row"
                >
                  <span class="fact-phones__label">{{ entry.label }}</span>
                  <a :href="entry.phoneUrl">{{ entry.phone }}</a>
                  <a
                    v-if="entry.whatsappUrl"
                    class="fact-phones__wa"
                    :href="entry.whatsappUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    :aria-label="`${tr('loc.whatsapp')} ${entry.label}`"
                  >
                    {{ tr("loc.whatsapp")
                    }}<span class="sr-only">{{ tr("bookings.newTab") }}</span>
                  </a>
                </span>
              </dd>
            </div>
          </dl>
          <div class="home-visit__actions reveal" data-delay="2">
            <a
              v-if="contactInformation.whatsappUrl"
              class="btn btn--primary"
              :href="contactInformation.whatsappUrl"
              target="_blank"
              rel="noopener noreferrer"
            >
              {{ tr("loc.whatsapp")
              }}<span class="sr-only">{{ tr("bookings.newTab") }}</span>
            </a>
            <a
              class="btn btn--ghost"
              :href="contactInformation.directionsUrl"
              target="_blank"
              rel="noopener noreferrer"
            >
              {{ tr("loc.directions")
              }}<span class="sr-only">{{ tr("bookings.newTab") }}</span>
            </a>
          </div>
        </div>
        <div ref="mapContainer" class="home-visit__map reveal">
          <button
            v-if="compactMap"
            type="button"
            class="home-visit__map-toggle"
            data-home-map-toggle
            :aria-expanded="mapExpanded"
            aria-controls="home-location-map"
            @click="toggleCompactMap"
          >
            <span class="home-visit__map-toggle-label">
              <MapPin class="home-visit__map-toggle-icon" aria-hidden="true" />
              <span>{{
                mapExpanded ? tr("loc.hideMap") : tr("loc.showMap")
              }}</span>
            </span>
            <ChevronUp
              v-if="mapExpanded"
              class="home-visit__map-toggle-chevron"
              aria-hidden="true"
            />
            <ChevronDown
              v-else
              class="home-visit__map-toggle-chevron"
              aria-hidden="true"
            />
          </button>
          <div
            v-if="showMapFrame"
            id="home-location-map"
            class="home-visit__map-frame"
          >
            <div
              class="map-placeholder"
              :class="{ 'map-placeholder--underlay': mapLoaded }"
              aria-hidden="true"
            >
              <MapPin class="map-placeholder__pin" aria-hidden="true" />
              <span class="map-placeholder__address">{{
                contactInformation.address
              }}</span>
            </div>
            <iframe
              v-if="mapLoaded"
              :title="tr('loc.title')"
              :src="contactInformation.mapEmbedUrl"
              loading="lazy"
              referrerpolicy="no-referrer-when-downgrade"
              @load="mapFrameReady = true"
            ></iframe>
          </div>
        </div>
      </div>
    </section>

    <section class="section cta-band" aria-labelledby="cta-title">
      <div class="container inner">
        <h2 id="cta-title" class="reveal">{{ tr("cta.title") }}</h2>
        <p class="reveal" data-delay="1">{{ tr("cta.sub") }}</p>
        <Link
          class="btn btn--gold btn--lg reveal"
          data-delay="2"
          href="/booking"
          >{{ tr("cta.btn") }}</Link
        >
      </div>
    </section>
  </MainLayout>
</template>
