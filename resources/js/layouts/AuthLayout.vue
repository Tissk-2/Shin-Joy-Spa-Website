<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { useMediaQuery } from "@vueuse/core";
import { computed, onMounted, onUnmounted } from "vue";
import BookingAuthContext from "@/components/BookingAuthContext.vue";
import { useLanguage } from "@/composables/useLanguage";
import type { BookingAuthContext as BookingAuthContextData } from "@/types";

const props = withDefaults(
  defineProps<{
    title?: string;
    description?: string;
    bookingContext?: BookingAuthContextData | null;
    bookingStep?: "login" | "register" | "verify";
  }>(),
  {
    bookingContext: null,
    bookingStep: "login",
  },
);

const backHref = computed(() =>
  props.bookingContext?.returnUrl && props.bookingStep !== "verify"
    ? props.bookingContext.returnUrl
    : "/",
);
const backLabel = computed(() =>
  tr(
    props.bookingContext?.returnUrl && props.bookingStep !== "verify"
      ? "auth.backToBooking"
      : "auth.back",
  ),
);

const { language, setLanguage, tr } = useLanguage();
// legacy.css hides the aside at 880px and below; a hidden <img> still downloads.
const showsAside = useMediaQuery("(min-width: 881px)");

onMounted(() => {
  document.documentElement.classList.add("auth-page");
  document.body.classList.add("auth-body");
});

onUnmounted(() => {
  document.documentElement.classList.remove("auth-page");
  document.body.classList.remove("auth-body");
});
</script>

<template>
  <main class="auth">
    <!-- Same description and head-key as MainLayout, so pages never carry two. -->
    <Head>
      <meta
        head-key="description"
        name="description"
        :content="tr('meta.tagline')"
      />
    </Head>
    <section class="auth__panel" :aria-labelledby="'auth-title'">
      <div class="auth-bar">
        <Link class="auth-back" :href="backHref">
          <span aria-hidden="true">‹</span>
          <span>{{ backLabel }}</span>
        </Link>

        <div class="lang-toggle" :aria-label="tr('auth.language')" role="group">
          <button
            type="button"
            :class="{ active: language === 'id' }"
            :aria-pressed="language === 'id'"
            @click="setLanguage('id')"
          >
            ID
          </button>
          <button
            type="button"
            :class="{ active: language === 'en' }"
            :aria-pressed="language === 'en'"
            @click="setLanguage('en')"
          >
            EN
          </button>
        </div>
      </div>

      <div class="auth-card">
        <Link class="brand" href="/" :aria-label="tr('auth.brand')">
          <!-- The Shin Joy drops: same path as in MainLayout.vue. -->
          <svg class="mark" viewBox="0 0 776 859" aria-hidden="true">
            <path
              class="mark-drops"
              d="M276.9 125.5C449.2 132.2 505.1 4.5 607.5 0.8A161.6 161.6 0 1 1 600.3 323.4C479.7 313.7 448.6 150.5 276.9 125.5ZM1.1 368.5C173.3 375.3 229.2 247.5 331.7 243.9A161.6 161.6 0 1 1 324.4 566.4C203.8 556.7 172.7 393.6 1.1 368.5ZM1.1 659.6C108.0 663.8 170.0 616.2 226.2 578.6A195.6 195.6 0 0 0 456.5 587.3A161.6 161.6 0 0 1 324.4 857.5C203.8 847.8 172.7 684.7 1.1 659.6Z"
            />
          </svg>
          <span class="wordmark">
            <b>Shin Joy</b>
            <!-- A real space: the two lines are blocks, so it only joins the link name. -->
            {{ " " }}
            <span>Spa &middot; Malang</span>
          </span>
        </Link>

        <div class="auth-card__head">
          <h1 id="auth-title">{{ title }}</h1>
          <p class="auth-sub">{{ description }}</p>
        </div>

        <BookingAuthContext
          v-if="bookingContext?.slug"
          :booking-context="bookingContext"
          :step="bookingStep"
        />

        <slot />
      </div>
    </section>

    <aside class="auth__aside" aria-hidden="true">
      <img
        v-if="showsAside"
        src="/img/stilllife.webp"
        :alt="tr('auth.demo.asideAlt')"
      />
      <div class="auth__aside-inner">
        <blockquote>{{ tr("auth.demo.asideQuote") }}</blockquote>
        <span class="auth-aside-brand">
          <span class="rule"></span>
          Shin Joy Spa
        </span>
      </div>
    </aside>
  </main>
</template>
