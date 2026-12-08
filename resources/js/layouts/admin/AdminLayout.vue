<script setup lang="ts">
import "../../../css/admin.css";

import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { useMediaQuery } from "@vueuse/core";
import {
  BookOpen,
  CalendarClock,
  CalendarDays,
  CircleHelp,
  DoorOpen,
  ExternalLink,
  LayoutDashboard,
  LogOut,
  Menu,
  PauseCircle,
  Search,
  Settings,
  Users,
  X,
} from "lucide-vue-next";
import { computed, nextTick, ref, watch, type Component } from "vue";
import BookingServiceStatusDialog, {
  type BookingServiceDialogMode,
} from "@/components/admin/BookingServiceStatusDialog.vue";
import { useLanguage } from "@/composables/useLanguage";
import type { AppPageProps } from "@/types";

const brandMarkPath =
  "M276.9 125.5C449.2 132.2 505.1 4.5 607.5 0.8A161.6 161.6 0 1 1 600.3 323.4C479.7 313.7 448.6 150.5 276.9 125.5ZM1.1 368.5C173.3 375.3 229.2 247.5 331.7 243.9A161.6 161.6 0 1 1 324.4 566.4C203.8 556.7 172.7 393.6 1.1 368.5ZM1.1 659.6C108.0 663.8 170.0 616.2 226.2 578.6A195.6 195.6 0 0 0 456.5 587.3A161.6 161.6 0 0 1 324.4 857.5C203.8 847.8 172.7 684.7 1.1 659.6Z";

// hideTabbar: form pages drop the phone bottom bar so the form keeps the screen.
const props = defineProps<{
  title: string;
  subtitle?: string;
  hideTabbar?: boolean;
}>();
const page = usePage<AppPageProps>();
const { language, setLanguage, tr } = useLanguage();
const loggingOut = ref(false);
const currentUser = computed(() => page.props.auth.user);
const accountInitial = computed(() =>
  (currentUser.value?.name ?? "?").trim().charAt(0).toUpperCase(),
);

// Below the desktop breakpoint the sidebar becomes a drawer opened from the
// bottom bar. Keep in step with the 1024px breakpoint in admin.css.
const isMobile = useMediaQuery("(max-width: 1023px)");
const menuOpen = ref(false);
const menuToggle = ref<HTMLButtonElement | null>(null);
const sidebar = ref<HTMLElement | null>(null);
const drawerOpen = computed(() => isMobile.value && menuOpen.value);

interface NavItem {
  href: string;
  label: string;
  icon: Component;
  /** Requests waiting for an answer, shown on Bookings. */
  badge?: number;
}

const waiting = computed(() => page.props.adminNav?.pendingBookings ?? 0);
const bookingService = computed(() => page.props.adminBookingService ?? null);
const serviceDialogMode = ref<BookingServiceDialogMode | null>(null);
const serviceDialogTrigger = ref<HTMLElement | null>(null);
const pausedSinceLabel = computed(() => {
  const iso = bookingService.value?.pausedAt;
  if (!iso) return null;
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return null;
  const formatted = new Intl.DateTimeFormat(
    language.value === "id" ? "id-ID" : "en-GB",
    {
      day: "numeric",
      month: "short",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
      hourCycle: "h23",
      timeZone: "Asia/Jakarta",
    },
  ).format(date);
  return `${formatted} WIB`;
});

function openServiceDialog(
  mode: BookingServiceDialogMode,
  event: MouseEvent,
): void {
  serviceDialogTrigger.value = event.currentTarget as HTMLElement | null;
  serviceDialogMode.value = mode;
}

function closeServiceDialog(changed: boolean): void {
  serviceDialogMode.value = null;
  if (!changed) {
    void nextTick(() => {
      if (serviceDialogTrigger.value?.isConnected) {
        serviceDialogTrigger.value.focus();
      }
    });
  }
}
// Only people who may see bookings get the search; adminNav is null otherwise.
// The bookings list has its own search, so the sidebar one steps aside there.
const canSearch = computed(
  () =>
    page.props.adminNav != null &&
    !(
      page.url === "/admin/bookings" || page.url.startsWith("/admin/bookings?")
    ),
);
const searchText = ref("");

const navGroups = computed(() => {
  const groups: Array<{ id: string; label: string; items: NavItem[] }> = [
    {
      id: "daily",
      label: tr("ad.nav.groupDaily"),
      items: [
        {
          href: "/admin",
          label: tr("ad.nav.dashboard"),
          icon: LayoutDashboard,
        },
        {
          href: "/admin/bookings",
          label: tr("ad.nav.bookings"),
          icon: CalendarDays,
          badge: waiting.value,
        },
        {
          href: "/admin/schedule",
          label: tr("ad.nav.schedule"),
          icon: CalendarClock,
        },
      ],
    },
    {
      id: "manage",
      label: tr("ad.nav.groupManage"),
      items: [
        { href: "/admin/rooms", label: tr("ad.nav.rooms"), icon: DoorOpen },
        { href: "/admin/catalog", label: tr("ad.nav.catalog"), icon: BookOpen },
        { href: "/admin/guide", label: tr("ad.nav.guide"), icon: CircleHelp },
      ],
    },
  ];
  if (page.props.auth.isOwner) {
    groups.push({
      id: "owner",
      label: tr("ad.nav.groupOwner"),
      items: [
        { href: "/admin/staff", label: tr("ad.staff.title"), icon: Users },
        {
          href: "/admin/settings/booking",
          label: tr("ad.settings.title"),
          icon: Settings,
        },
      ],
    });
  }
  return groups;
});

const quickItems = computed(() => navGroups.value[0].items);

function isCurrent(href: string): boolean {
  // The dashboard lives at the parent path, so it only counts when it is the
  // current path itself, never as a prefix of every other admin page.
  if (href === "/admin") {
    return page.url === "/admin" || page.url.startsWith("/admin?");
  }
  return (
    page.url === href ||
    page.url.startsWith(`${href}?`) ||
    page.url.startsWith(`${href}/`)
  );
}

function openMenu(): void {
  menuOpen.value = true;
  nextTick(() =>
    sidebar.value?.querySelector<HTMLElement>("a, button, input")?.focus(),
  );
}

function closeMenu(restoreFocus = true): void {
  if (!menuOpen.value) return;
  menuOpen.value = false;
  if (restoreFocus) nextTick(() => menuToggle.value?.focus());
}

function onSidebarKeydown(event: KeyboardEvent): void {
  if (event.key === "Escape" && drawerOpen.value) {
    event.preventDefault();
    closeMenu();
  }
}

// Searches every booking, whatever tab the list had open last.
function search(): void {
  const q = searchText.value.trim();
  router.get(
    "/admin/bookings",
    q === "" ? { scope: "all" } : { scope: "all", q },
  );
}

watch(
  () => page.url,
  () => {
    closeMenu(false);
    searchText.value = "";
  },
);
watch(isMobile, (mobile) => {
  if (!mobile) menuOpen.value = false;
});

function logout(): void {
  if (loggingOut.value) return;
  loggingOut.value = true;
  router.post(
    "/logout",
    {},
    {
      onFinish: () => {
        loggingOut.value = false;
      },
    },
  );
}
</script>

<template>
  <Head :title="props.title">
    <!-- Same description and head-key as MainLayout and AuthLayout. -->
    <meta
      head-key="description"
      name="description"
      :content="tr('meta.tagline')"
    />
  </Head>
  <div
    class="admin-shell admin-frame"
    :class="{
      'is-drawer-open': drawerOpen,
      'admin-shell--no-tabbar': props.hideTabbar,
    }"
  >
    <a href="#main" class="admin-skip">{{ tr("ad.skip") }}</a>

    <div
      v-if="isMobile"
      class="admin-mobilebar"
      :inert="drawerOpen || undefined"
    >
      <Link href="/admin" class="admin-brand admin-brand--compact">
        <!-- The three drops from the Shin Joy logo, same path as MainLayout.vue, AuthLayout.vue and favicon.svg. -->
        <span class="admin-brand-mark" aria-hidden="true">
          <svg viewBox="0 0 776 859" focusable="false">
            <path :d="brandMarkPath" />
          </svg>
        </span>
        <span class="admin-brand-name">Shin Joy</span>
      </Link>
      <div
        class="admin-language"
        role="group"
        :aria-label="tr('auth.language')"
      >
        <button
          v-for="locale in ['id', 'en'] as const"
          :key="locale"
          type="button"
          :aria-pressed="language === locale"
          :data-admin-locale="locale"
          @click="setLanguage(locale)"
        >
          {{ locale }}
        </button>
      </div>
    </div>

    <div
      v-if="drawerOpen"
      class="admin-backdrop"
      aria-hidden="true"
      @click="closeMenu(false)"
    />

    <aside
      id="admin-sidebar"
      ref="sidebar"
      class="admin-sidebar"
      :inert="(isMobile && !menuOpen) || undefined"
      @keydown="onSidebarKeydown"
    >
      <div class="admin-brand-row">
        <Link href="/admin" class="admin-brand">
          <span class="admin-brand-mark" aria-hidden="true">
            <svg viewBox="0 0 776 859" focusable="false">
              <path :d="brandMarkPath" />
            </svg>
          </span>
          <span>
            <span class="admin-brand-name">Shin Joy</span>
            <span class="admin-brand-caption">{{ tr("ad.panel") }}</span>
          </span>
        </Link>
        <button
          v-if="isMobile"
          type="button"
          class="admin-icon-button"
          :aria-label="tr('ad.nav.close')"
          @click="(e) => closeMenu(e.detail === 0)"
        >
          <X aria-hidden="true" />
        </button>
      </div>

      <form
        v-if="canSearch"
        class="admin-search"
        role="search"
        action="/admin/bookings"
        method="get"
        data-admin-search
        @submit.prevent="search"
      >
        <label for="admin-search-input" class="sr-only">{{
          tr("ad.nav.search")
        }}</label>
        <Search aria-hidden="true" />
        <input
          id="admin-search-input"
          v-model="searchText"
          type="search"
          name="q"
          autocomplete="off"
          :placeholder="tr('ad.nav.searchHint')"
        />
        <input type="hidden" name="scope" value="all" />
      </form>

      <nav class="admin-navigation" :aria-label="tr('ad.panel')">
        <div v-for="group in navGroups" :key="group.id" class="admin-nav-group">
          <p :id="`admin-nav-${group.id}`" class="admin-nav-group__label">
            {{ group.label }}
          </p>
          <ul :aria-labelledby="`admin-nav-${group.id}`">
            <li v-for="item in group.items" :key="item.href">
              <Link
                :href="item.href"
                class="admin-nav-link"
                :aria-current="isCurrent(item.href) ? 'page' : undefined"
              >
                <component :is="item.icon" aria-hidden="true" />{{ item.label
                }}<template v-if="item.badge"
                  ><span class="admin-nav-badge" aria-hidden="true">{{
                    item.badge
                  }}</span
                  ><span class="sr-only"
                    >, {{ tr("ad.nav.waiting", { n: item.badge }) }}</span
                  ></template
                >
              </Link>
            </li>
          </ul>
        </div>
      </nav>

      <div class="admin-sidebar-footer">
        <div class="admin-identity-row">
          <div data-admin-identity class="admin-identity">
            <span class="admin-avatar" aria-hidden="true">{{
              accountInitial
            }}</span>
            <div>
              <p class="admin-identity__name">{{ currentUser?.name }}</p>
              <p class="admin-identity__email">{{ currentUser?.email }}</p>
            </div>
          </div>
          <button
            type="button"
            data-admin-logout
            class="admin-icon-button admin-logout"
            :title="tr('ad.logout')"
            :disabled="loggingOut"
            :aria-busy="loggingOut"
            @click="logout"
          >
            <LogOut aria-hidden="true" /><span class="sr-only">{{
              tr("ad.logout")
            }}</span>
          </button>
        </div>
        <div class="admin-sidebar-tools">
          <div
            v-if="!isMobile"
            class="admin-language"
            role="group"
            :aria-label="tr('auth.language')"
          >
            <button
              v-for="locale in ['id', 'en'] as const"
              :key="locale"
              type="button"
              :aria-pressed="language === locale"
              :data-admin-locale="locale"
              @click="setLanguage(locale)"
            >
              {{ locale }}
            </button>
          </div>
          <a href="/" class="admin-sidebar-link"
            ><ExternalLink aria-hidden="true" />{{ tr("ad.viewsite") }}</a
          >
        </div>
      </div>
    </aside>

    <div class="admin-frame__body" :inert="drawerOpen || undefined">
      <header class="admin-page-heading">
        <div v-if="$slots.back" class="admin-page-heading__back">
          <slot name="back" />
        </div>
        <div class="admin-page-heading__text">
          <h1>{{ props.title }}</h1>
          <p v-if="props.subtitle">{{ props.subtitle }}</p>
        </div>
        <div v-if="$slots.actions" class="admin-page-heading__actions">
          <slot name="actions" />
        </div>
      </header>
      <div v-if="bookingService?.isPaused" class="admin-service-banner-wrap">
        <section
          class="admin-service-banner"
          role="status"
          data-booking-service-banner
        >
          <div class="admin-service-banner__body">
            <p class="admin-service-banner__title">
              <PauseCircle aria-hidden="true" />{{
                tr("ad.servicePause.bannerTitle")
              }}
            </p>
            <p class="admin-service-banner__meta">
              <template v-if="pausedSinceLabel && bookingService.updatedByName">
                {{
                  tr("ad.servicePause.bannerMetaBySince", {
                    name: bookingService.updatedByName,
                    since: pausedSinceLabel,
                  })
                }}
              </template>
              <template v-else-if="pausedSinceLabel">
                {{
                  tr("ad.servicePause.bannerMetaSince", {
                    since: pausedSinceLabel,
                  })
                }}
              </template>
              <template v-else>
                {{ tr("ad.servicePause.bannerMetaDefault") }}
              </template>
            </p>
            <p
              v-if="bookingService.reason"
              class="admin-service-banner__note"
              data-booking-service-banner-note
            >
              {{ bookingService.reason }}
            </p>
          </div>
          <div
            v-if="bookingService.canToggle"
            class="admin-service-banner__actions"
          >
            <button
              type="button"
              class="admin-button admin-button--compact"
              data-edit-pause-note
              @click="openServiceDialog('edit-note', $event)"
            >
              {{ tr("ad.servicePause.editNoteButton") }}
            </button>
            <button
              type="button"
              class="admin-button admin-button--primary admin-button--compact"
              data-resume-booking-service
              @click="openServiceDialog('resume', $event)"
            >
              {{ tr("ad.servicePause.resumeButton") }}
            </button>
          </div>
        </section>
      </div>
      <main id="main" tabindex="-1" class="admin-main"><slot /></main>
    </div>

    <BookingServiceStatusDialog
      v-if="serviceDialogMode !== null"
      :mode="serviceDialogMode"
      :current-reason="bookingService?.reason ?? null"
      @close="closeServiceDialog"
    />

    <nav
      v-if="isMobile && !props.hideTabbar"
      class="admin-tabbar"
      :aria-label="tr('ad.nav.quick')"
      :inert="drawerOpen || undefined"
    >
      <Link
        v-for="item in quickItems"
        :key="item.href"
        :href="item.href"
        class="admin-tabbar__item"
        :aria-current="isCurrent(item.href) ? 'page' : undefined"
      >
        <span class="admin-tabbar__icon">
          <component :is="item.icon" aria-hidden="true" /><span
            v-if="item.badge"
            class="admin-nav-badge admin-nav-badge--dot"
            aria-hidden="true"
            >{{ item.badge }}</span
          >
        </span>
        <span>{{ item.label }}</span
        ><span v-if="item.badge" class="sr-only"
          >, {{ tr("ad.nav.waiting", { n: item.badge }) }}</span
        >
      </Link>
      <button
        ref="menuToggle"
        type="button"
        class="admin-tabbar__item"
        aria-controls="admin-sidebar"
        :aria-expanded="menuOpen"
        @click="menuOpen ? closeMenu() : openMenu()"
      >
        <Menu aria-hidden="true" />
        <span>{{ tr("ad.nav.menu") }}</span>
      </button>
    </nav>
  </div>
</template>
