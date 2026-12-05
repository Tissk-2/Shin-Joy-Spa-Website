<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { ArrowRight, MapPin, Pause, Play } from "lucide-vue-next";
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

// The embed pulls about 400 KB of Google Maps scripts, so wait until the visitor scrolls near it.
const mapLoaded = ref(false);
const mapContainer = ref<HTMLElement | null>(null);
let mapObserver: IntersectionObserver | null = null;

// Keep the tour clip off the initial load and respect reduced motion.
const tourVideo = ref<HTMLVideoElement | null>(null);
const tourActivated = ref(false);
const tourPlaying = ref(false);
const tourPausedByUser = ref(false);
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
  if (tourPlaying.value) {
    tourPausedByUser.value = true;
    el.pause();
    tourPlaying.value = false;
    return;
  }
  tourPausedByUser.value = false;
  startTourPlayback();
}

function setupTourObserver(): void {
  const el = tourVideo.value;
  if (!el || typeof IntersectionObserver === "undefined") return;
  tourObserver = new IntersectionObserver(
    (entries) => {
      const visible = entries.some((entry) => entry.isIntersecting);
      if (visible) {
        if (!tourPausedByUser.value && !prefersReducedMotion()) {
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

function setupMapObserver(): void {
  const container = mapContainer.value;
  if (!container) return;
  if (typeof IntersectionObserver === "undefined") {
    mapLoaded.value = true;
    return;
  }
  mapObserver = new IntersectionObserver(
    (entries) => {
      if (!entries.some((entry) => entry.isIntersecting)) return;
      mapLoaded.value = true;
      mapObserver?.disconnect();
      mapObserver = null;
    },
    { rootMargin: "350px 0px" },
  );
  mapObserver.observe(container);
}

onMounted(() => {
  setupTourObserver();
  setupMapObserver();
});

onUnmounted(() => {
  tourObserver?.disconnect();
  tourObserver = null;
  mapObserver?.disconnect();
  mapObserver = null;
});
</script>

<style scoped>
.hero-title {
  font-family: var(--font-display);
  font-weight: 400;
  font-size: clamp(1.85rem, 3.2vw, 2.65rem);
  line-height: 1.2;
  letter-spacing: 0.02em;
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
  border: 1px solid rgb(255 255 255 / 0.28);
  border-radius: 999px;
  background: rgb(36 26 24 / 0.72);
  color: #ffffff;
  cursor: pointer;
  transition: background-color 0.15s ease;
}
.home-about__toggle:hover {
  background: rgb(36 26 24 / 0.88);
}
.home-about__toggle:focus-visible {
  outline: 2px solid #ffffff;
  outline-offset: 2px;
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
  color: var(--rose-strong);
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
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
.map-placeholder,
.home-visit__map iframe {
  width: 100%;
  aspect-ratio: 4 / 3;
  border: 1px solid var(--line);
  border-radius: var(--r-md);
}
.map-placeholder {
  display: grid;
  place-content: center;
  justify-items: center;
  gap: 1rem;
  padding: 1.5rem;
  background: var(--surface);
  color: var(--text-muted);
  text-align: center;
}
.map-placeholder__pin {
  width: 2rem;
  height: 2rem;
  color: var(--gold-deep);
  stroke-width: 1.5;
}
.map-placeholder p {
  max-width: 22rem;
}
/* Stacked under the details, an empty 4:3 box would only push the page down. */
@media (max-width: 859px) {
  .map-placeholder {
    aspect-ratio: auto;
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
        <span class="eyebrow reveal">{{ tr("hero.eyebrow") }}</span>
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
            <span>{{ tr("menu.fullPriceList") }}</span>
            <ArrowRight aria-hidden="true" />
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
          <div class="home-about__frame">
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
              <dd>
                <a :href="contactInformation.phoneUrl">{{
                  contactInformation.phone
                }}</a>
              </dd>
            </div>
          </dl>
          <div class="home-visit__actions reveal" data-delay="2">
            <a
              v-if="contactInformation.whatsappUrl"
              class="btn btn--primary"
              :href="contactInformation.whatsappUrl"
              target="_blank"
              rel="noopener"
            >
              {{ tr("loc.whatsapp") }}
            </a>
            <a
              class="btn btn--ghost"
              :href="contactInformation.directionsUrl"
              target="_blank"
              rel="noopener"
            >
              {{ tr("loc.directions") }}
            </a>
          </div>
        </div>
        <div ref="mapContainer" class="home-visit__map reveal">
          <iframe
            v-if="mapLoaded"
            :title="tr('loc.title')"
            :src="contactInformation.mapEmbedUrl"
            loading="lazy"
            referrerpolicy="no-referrer-when-downgrade"
          ></iframe>
          <div v-else class="map-placeholder">
            <MapPin class="map-placeholder__pin" aria-hidden="true" />
            <p>{{ tr("loc.mapNote") }}</p>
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
