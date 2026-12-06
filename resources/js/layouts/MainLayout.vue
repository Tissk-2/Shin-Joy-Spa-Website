<script setup lang="ts">
import { Head, Link, router, usePage } from "@inertiajs/vue3";
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from "vue";
import { useContactInformation } from "@/composables/useContactInformation";
import { useLanguage } from "@/composables/useLanguage";
import { ClipboardList, X } from "lucide-vue-next";
import {
  accountInitial as deriveAccountInitial,
  initialHeaderMenuState,
  transitionHeaderMenuState,
  type HeaderMenuEvent,
} from "@/lib/headerMenuState";
import { onUnexpectedVisitFailure } from "@/lib/inertiaMutationError";
import type { AppPageProps } from "@/types";

const page = usePage<AppPageProps>();
const { language, setLanguage, tr } = useLanguage();
// Flash notices shown on public/member pages (account deletion, already signed in on reset link).
const siteNoticeKeys: Record<string, string> = {
  "account-deleted": "account.deleted",
  "password-reset-signed-in": "auth.resetSignedIn",
};
const noticeClosed = ref(false);
const siteNoticeKey = computed(() => {
  if (noticeClosed.value) return null;
  const status = page.props.flash?.status;
  return status ? (siteNoticeKeys[status] ?? null) : null;
});
const contactInformation = useContactInformation();

const headerMenuState = ref(initialHeaderMenuState);
const isMenuOpen = computed(() => headerMenuState.value.mobileMenuOpen);
const isAccountMenuOpen = computed(() => headerMenuState.value.accountMenuOpen);
const isScrolled = ref(false);
const isMobileNavigation = ref(
  typeof window !== "undefined" &&
    typeof window.matchMedia === "function" &&
    window.matchMedia("(max-width: 1100px)").matches,
);
let mobileNavigation: MediaQueryList | null = null;
const navElement = ref<HTMLElement | null>(null);
const navToggle = ref<HTMLButtonElement | null>(null);
const accountMenu = ref<HTMLElement | null>(null);
const accountToggle = ref<HTMLButtonElement | null>(null);
const logoutError = ref(false);
const loggingOut = ref(false);
const currentUser = computed(() => page.props.auth.user);
const isAuthenticated = computed(() => currentUser.value !== null);
const currentUrl = computed(() => {
  const [withoutHash, hash = ""] = page.url.split("#", 2);
  const path = withoutHash.split("?", 1)[0] || "/";

  return { path, hash: hash ? `#${hash}` : "" };
});
const isHome = computed(() => currentUrl.value.path === "/");
const accountInitial = computed(() =>
  deriveAccountInitial(currentUser.value?.name),
);
const accountLabel = computed(
  () => `${tr("nav.account")}: ${currentUser.value?.name?.trim() || "?"}`,
);
const activeSection = ref("");
const catalogPackages = computed(() => page.props.catalog.packages);
// The booking page is the destination itself, so it needs no button to it.
const showsBookingLink = computed(() => currentUrl.value.path !== "/booking");

const activeHomeSection = computed(() => {
  if (!isHome.value) return "";
  const raw = activeSection.value || currentUrl.value.hash.replace(/^#/, "");
  if (raw === "about" || raw === "faq" || raw === "contact") return raw;
  return "home";
});

const links = computed(() => [
  {
    label: tr("nav.home"),
    to: "/",
    active: isHome.value && activeHomeSection.value === "home",
    mobileOnly: false,
  },
  {
    label: tr("nav.services"),
    to: "/services",
    active: currentUrl.value.path.startsWith("/services"),
    mobileOnly: false,
  },
  {
    label: tr("nav.about"),
    to: "/#about",
    active: isHome.value && activeHomeSection.value === "about",
    mobileOnly: false,
  },
  ...(isMobileNavigation.value
    ? [
        {
          label: tr("faq.eyebrow"),
          to: "/#faq",
          active: isHome.value && activeHomeSection.value === "faq",
          mobileOnly: true,
        },
      ]
    : []),
  {
    label: tr("nav.contact"),
    to: "/#contact",
    active: isHome.value && activeHomeSection.value === "contact",
    mobileOnly: false,
  },
]);

const drawerBlocksBackground = computed(
  () => isMobileNavigation.value && isMenuOpen.value,
);

function onGuestAuthClick(event: MouseEvent): void {
  setMenu(false, false);
  if (
    currentUrl.value.path === "/booking" &&
    typeof window !== "undefined" &&
    typeof CustomEvent !== "undefined"
  ) {
    const handoffEvent = new CustomEvent("shinjoy:booking-handoff", {
      cancelable: true,
      detail: { intent: "login" },
    });
    window.dispatchEvent(handoffEvent);
    if (handoffEvent.defaultPrevented) {
      event.preventDefault();
    }
  }
}

function handleScroll() {
  isScrolled.value = window.scrollY > 32;

  if (!isHome.value) {
    activeSection.value = "";
    return;
  }

  const sections = [
    { id: "contact", el: document.getElementById("contact") },
    { id: "faq", el: document.getElementById("faq") },
    { id: "about", el: document.getElementById("about") },
    { id: "menu", el: document.getElementById("menu") },
  ];

  const scrollPosition = window.scrollY + 120;
  let current = "home";

  for (const { id, el } of sections) {
    if (el && scrollPosition >= el.offsetTop) {
      current = id;
      break;
    }
  }
  activeSection.value = current;
}

function transitionMenuState(event: HeaderMenuEvent): void {
  headerMenuState.value = transitionHeaderMenuState(
    headerMenuState.value,
    event,
    () => {
      nextTick(() => accountToggle.value?.focus());
    },
  );
}

function setMenu(open: boolean, restoreFocus = true): void {
  const wasOpen = isMenuOpen.value;
  transitionMenuState({
    type: "set-mobile-menu",
    open,
    restoreAccountFocus: false,
  });
  document.body.style.overflow = isMenuOpen.value ? "hidden" : "";
  if (isMenuOpen.value) {
    nextTick(() =>
      navElement.value
        ?.querySelector<HTMLElement>("a, button:not([disabled])")
        ?.focus(),
    );
  } else if (wasOpen && restoreFocus) {
    nextTick(() => navToggle.value?.focus());
  }
}

function handleNavigationBreakpoint(event: MediaQueryListEvent): void {
  isMobileNavigation.value = event.matches;
  if (!event.matches && isMenuOpen.value) setMenu(false, false);
}

function setAccountMenu(open: boolean, restoreFocus = true): void {
  if (open) logoutError.value = false;
  transitionMenuState({
    type: "set-account-menu",
    open,
    restoreAccountFocus: restoreFocus,
  });
}

function handleOutsidePointer(event: PointerEvent): void {
  if (!isAccountMenuOpen.value) return;
  if (
    accountMenu.value?.contains(event.target as Node) ||
    accountToggle.value?.contains(event.target as Node)
  )
    return;
  transitionMenuState({ type: "outside-pointer" });
}

function handleLogout(): void {
  if (loggingOut.value) return;
  loggingOut.value = true;
  logoutError.value = false;
  router.post(
    "/logout",
    {},
    {
      onSuccess: () => {
        transitionMenuState({ type: "logout" });
        document.body.style.overflow = "";
      },
      onError: () => {
        logoutError.value = true;
      },
      ...onUnexpectedVisitFailure(() => {
        logoutError.value = true;
        loggingOut.value = false;
      }),
      onFinish: () => {
        loggingOut.value = false;
      },
    },
  );
}

function handleKeydown(event: KeyboardEvent): void {
  if (event.key === "Escape") {
    const wasMenuOpen = isMenuOpen.value;
    transitionMenuState({ type: "escape" });
    if (wasMenuOpen && !isMenuOpen.value) {
      document.body.style.overflow = "";
      nextTick(() => navToggle.value?.focus());
    }
    return;
  }

  if (event.key !== "Tab" || !isMenuOpen.value) return;

  const links = [
    ...(navElement.value?.querySelectorAll<HTMLElement>(
      "a[href], button:not([disabled])",
    ) ?? []),
  ];
  const first = links[0];
  const last = links.at(-1);
  const toggle = navToggle.value;
  const active = document.activeElement;

  if (!first || !last || !toggle) return;

  if (!navElement.value?.contains(active) && active !== toggle) {
    event.preventDefault();
    (event.shiftKey ? last : first).focus();
    return;
  }

  if (event.shiftKey && active === first) {
    event.preventDefault();
    toggle.focus();
  } else if (!event.shiftKey && active === last) {
    event.preventDefault();
    toggle.focus();
  } else if (event.shiftKey && active === toggle) {
    event.preventDefault();
    last.focus();
  } else if (!event.shiftKey && active === toggle) {
    event.preventDefault();
    first.focus();
  }
}

watch(
  () => page.url,
  () => {
    transitionMenuState({ type: "route-change" });
    document.body.style.overflow = "";
  },
);

watch(
  language,
  (locale) => {
    document.documentElement.lang = locale;
  },
  { immediate: true },
);

onMounted(() => {
  if (typeof window.matchMedia === "function") {
    mobileNavigation = window.matchMedia("(max-width: 1100px)");
    isMobileNavigation.value = mobileNavigation.matches;
    mobileNavigation.addEventListener("change", handleNavigationBreakpoint);
  }
  window.addEventListener("scroll", handleScroll, { passive: true });
  document.addEventListener("keydown", handleKeydown);
  document.addEventListener("pointerdown", handleOutsidePointer);
  // After the first paint: reading scrollY now would force a full layout mid-mount.
  requestAnimationFrame(() => requestAnimationFrame(handleScroll));
});

onUnmounted(() => {
  mobileNavigation?.removeEventListener("change", handleNavigationBreakpoint);
  window.removeEventListener("scroll", handleScroll);
  document.removeEventListener("keydown", handleKeydown);
  document.removeEventListener("pointerdown", handleOutsidePointer);
  document.body.style.overflow = "";
});
</script>

<template>
  <div>
    <Head>
      <meta
        head-key="description"
        name="description"
        :content="tr('meta.tagline')"
      />
    </Head>
    <a
      class="skip-link"
      href="#main"
      :inert="drawerBlocksBackground || undefined"
      >{{ tr("skip") }}</a
    >

    <header
      class="site-header"
      :class="{
        'site-header--overlay': isHome,
        scrolled: isScrolled || !isHome,
      }"
    >
      <div class="container bar">
        <Link
          class="brand"
          href="/"
          aria-label="Shin Joy Spa Malang"
          :inert="drawerBlocksBackground || undefined"
          @click="setMenu(false, false)"
        >
          <!-- The three drops from the Shin Joy logo, traced as vectors. The same
               path is in the footer below, AuthLayout.vue and public/img/favicon.svg. -->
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

        <nav
          id="primary-nav"
          ref="navElement"
          class="nav"
          :class="{ open: isMenuOpen }"
          :inert="(isMobileNavigation && !isMenuOpen) || undefined"
          :aria-label="tr('nav.primary')"
        >
          <ul class="nav-list">
            <li
              v-for="link in links"
              :key="link.to"
              :class="{ 'nav-list__mobile-only': link.mobileOnly }"
            >
              <Link
                class="nav-link"
                :href="link.to"
                :aria-current="link.active ? 'page' : undefined"
                @click="setMenu(false, false)"
              >
                {{ link.label }}
              </Link>
            </li>
          </ul>

          <Link
            v-if="showsBookingLink"
            class="btn btn--primary nav-book"
            href="/booking"
            @click="setMenu(false, false)"
          >
            {{ tr("nav.book") }}
          </Link>

          <div v-if="!isAuthenticated" class="nav-auth-actions">
            <Link
              class="btn btn--ghost"
              href="/login"
              :aria-current="
                currentUrl.path === '/login' || currentUrl.path === '/register'
                  ? 'page'
                  : undefined
              "
              @click="onGuestAuthClick"
            >
              {{ tr("nav.loginRegister") }}
            </Link>
          </div>

          <div
            v-else-if="isMobileNavigation"
            class="nav-drawer-account"
            data-mobile-account-nav
          >
            <div class="nav-drawer-account__identity">
              <span class="account-toggle__initial" aria-hidden="true">{{
                accountInitial
              }}</span>
              <span class="nav-drawer-account__name">{{
                currentUser?.name
              }}</span>
            </div>
            <Link
              class="nav-drawer-account__link"
              href="/bookings"
              :aria-current="
                currentUrl.path.startsWith('/bookings') ? 'page' : undefined
              "
              @click="setMenu(false, false)"
            >
              {{ tr("nav.bookings") }}
            </Link>
            <Link
              v-if="page.props.auth.canAccessAdmin"
              class="nav-drawer-account__link"
              href="/admin/bookings"
              @click="setMenu(false, false)"
            >
              {{ tr("ad.panel") }}
            </Link>
            <Link
              class="nav-drawer-account__link"
              href="/profile"
              :aria-current="
                currentUrl.path === '/profile' ? 'page' : undefined
              "
              @click="setMenu(false, false)"
            >
              {{ tr("nav.profile") }}
            </Link>
            <button
              type="button"
              class="account-menu__logout nav-drawer-account__logout"
              :disabled="loggingOut"
              @click="handleLogout"
            >
              {{ tr("nav.logout") }}
            </button>
            <p
              v-if="logoutError"
              class="auth-notice account-menu__notice"
              role="status"
              aria-live="polite"
            >
              {{ tr("auth.error.logout") }}
            </p>
          </div>

          <div v-else class="account-menu-wrapper">
            <button
              ref="accountToggle"
              type="button"
              class="account-toggle"
              :aria-expanded="isAccountMenuOpen"
              aria-controls="account-menu"
              :aria-label="accountLabel"
              @click="setAccountMenu(!isAccountMenuOpen)"
            >
              <span class="account-toggle__initial" aria-hidden="true">{{
                accountInitial
              }}</span>
              <span class="account-toggle__name" aria-hidden="true">{{
                currentUser?.name
              }}</span>
            </button>

            <div
              v-if="isAccountMenuOpen"
              id="account-menu"
              ref="accountMenu"
              class="account-menu"
            >
              <p class="account-menu__name">{{ currentUser?.name }}</p>
              <Link
                href="/bookings"
                :aria-current="
                  currentUrl.path.startsWith('/bookings') ? 'page' : undefined
                "
                @click="setAccountMenu(false, false)"
              >
                {{ tr("nav.bookings") }}
              </Link>
              <Link
                v-if="page.props.auth.canAccessAdmin"
                href="/admin/bookings"
                @click="setAccountMenu(false, false)"
              >
                {{ tr("ad.panel") }}
              </Link>
              <Link
                href="/profile"
                :aria-current="
                  currentUrl.path === '/profile' ? 'page' : undefined
                "
                @click="setAccountMenu(false, false)"
              >
                {{ tr("nav.profile") }}
              </Link>
              <button
                type="button"
                class="account-menu__logout"
                :disabled="loggingOut"
                @click="handleLogout"
              >
                {{ tr("nav.logout") }}
              </button>
              <p
                v-if="logoutError"
                class="auth-notice account-menu__notice"
                role="status"
                aria-live="polite"
              >
                {{ tr("auth.error.logout") }}
              </p>
            </div>
          </div>

          <div class="nav-drawer-foot">
            <p class="nav-drawer-foot__hours">{{ contactInformation.hours }}</p>
            <a
              v-if="contactInformation.whatsappUrl"
              class="nav-drawer-foot__link"
              :href="contactInformation.whatsappUrl"
              target="_blank"
              rel="noopener noreferrer"
              @click="setMenu(false, false)"
            >
              {{ tr("loc.whatsapp") }}
            </a>
          </div>
        </nav>

        <div class="header-actions">
          <div
            class="lang-toggle"
            role="group"
            :aria-label="tr('nav.language')"
            :inert="drawerBlocksBackground || undefined"
          >
            <button
              type="button"
              :aria-pressed="language === 'id'"
              @click="setLanguage('id')"
            >
              ID
            </button>
            <button
              type="button"
              :aria-pressed="language === 'en'"
              @click="setLanguage('en')"
            >
              EN
            </button>
          </div>

          <Link
            v-if="showsBookingLink"
            class="btn btn--primary header-book"
            href="/booking"
          >
            {{ tr("nav.book") }}
          </Link>

          <Link
            v-if="isAuthenticated && isMobileNavigation && showsBookingLink"
            class="header-account-link"
            href="/bookings"
            data-header-account-link
            :inert="drawerBlocksBackground || undefined"
            :aria-label="tr('nav.bookings')"
            :aria-current="
              currentUrl.path.startsWith('/bookings') ? 'page' : undefined
            "
            @click="setMenu(false, false)"
          >
            <span class="header-account-link__pill">
              <ClipboardList aria-hidden="true" />
              <span>{{ tr("nav.bookingsShort") }}</span>
            </span>
          </Link>

          <button
            ref="navToggle"
            type="button"
            class="nav-toggle relative z-[400]"
            :aria-expanded="isMenuOpen"
            aria-controls="primary-nav"
            :aria-label="isMenuOpen ? tr('nav.close') : tr('nav.menu')"
            @click="setMenu(!isMenuOpen)"
          >
            <svg
              v-if="!isMenuOpen"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.8"
              aria-hidden="true"
            >
              <path d="M3 6h18M3 12h18M3 18h18" stroke-linecap="round" />
            </svg>
            <svg
              v-else
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="1.8"
              aria-hidden="true"
            >
              <path d="M6 6l12 12M18 6L6 18" stroke-linecap="round" />
            </svg>
          </button>
        </div>
      </div>

      <div
        class="nav-backdrop"
        :class="{ show: isMenuOpen }"
        aria-hidden="true"
        @click="setMenu(false)"
      ></div>
    </header>

    <main id="main" :inert="drawerBlocksBackground || undefined">
      <slot />
    </main>

    <p v-if="siteNoticeKey" class="site-notice" role="status">
      <span>{{ tr(siteNoticeKey) }}</span>
      <button
        type="button"
        class="site-notice__close"
        :aria-label="tr('account.deletedClose')"
        @click="noticeClosed = true"
      >
        <X aria-hidden="true" />
      </button>
    </p>

    <footer
      class="site-footer"
      :inert="drawerBlocksBackground || undefined"
    >
      <div class="container">
        <div class="footer-grid">
          <div class="footer-about">
            <Link class="brand" href="/" aria-label="Shin Joy Spa Malang">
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
            <p>{{ tr("foot.tagline") }}</p>
          </div>

          <div class="footer-col">
            <h2>{{ tr("foot.explore") }}</h2>
            <ul>
              <li>
                <Link href="/">{{ tr("nav.home") }}</Link>
              </li>
              <li>
                <Link href="/services" @click="setMenu(false, false)">{{
                  tr("nav.services")
                }}</Link>
              </li>
              <li>
                <Link href="/#about" @click="setMenu(false, false)">{{
                  tr("nav.about")
                }}</Link>
              </li>
              <li>
                <Link href="/#faq" @click="setMenu(false, false)">{{
                  tr("faq.eyebrow")
                }}</Link>
              </li>
            </ul>
          </div>

          <div class="footer-col">
            <h2>{{ tr("foot.services") }}</h2>
            <ul>
              <li
                v-for="servicePackage in catalogPackages"
                :key="servicePackage.slug"
              >
                <Link
                  :href="`/booking?service=${servicePackage.slug}`"
                  @click="setMenu(false, false)"
                >
                  {{
                    language === "id"
                      ? servicePackage.nameId
                      : servicePackage.nameEn
                  }}
                </Link>
              </li>
            </ul>
          </div>

          <div class="footer-col">
            <h2>{{ tr("foot.contactt") }}</h2>
            <ul class="footer-contact">
              <li>
                <svg
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  aria-hidden="true"
                >
                  <path
                    d="M12 21s7-5.5 7-11a7 7 0 10-14 0c0 5.5 7 11 7 11Z"
                    stroke-linejoin="round"
                  />
                  <circle cx="12" cy="10" r="2.5" />
                </svg>
                <span>{{ contactInformation.address }}</span>
              </li>
              <li
                v-for="entry in contactInformation.phones"
                :key="entry.phoneUrl"
              >
                <svg
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  aria-hidden="true"
                >
                  <path
                    d="M5 4h4l2 5-2.5 1.5a11 11 0 005 5L15 13l5 2v4a2 2 0 01-2 2A16 16 0 013 6a2 2 0 012-2Z"
                    stroke-linejoin="round"
                  />
                </svg>
                <a :href="entry.phoneUrl"
                  >{{ entry.label }} · {{ entry.phone }}</a
                >
              </li>
              <template
                v-for="entry in contactInformation.phones"
                :key="`wa-${entry.phoneUrl}`"
              >
                <li v-if="entry.whatsappUrl">
                  <svg
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.6"
                    aria-hidden="true"
                  >
                    <path
                      d="M4 20l1.3-3.9A8 8 0 1 1 8 19.1L4 20Z"
                      stroke-linejoin="round"
                    />
                  </svg>
                  <a
                    :href="entry.whatsappUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    >{{ tr("loc.whatsapp") }} ({{ entry.label }})
                    <span class="sr-only">{{ tr("bookings.newTab") }}</span></a
                  >
                </li>
              </template>
              <li>
                <svg
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  aria-hidden="true"
                >
                  <circle cx="12" cy="12" r="9" />
                  <path d="M12 7v5l3 2" stroke-linecap="round" />
                </svg>
                <span>{{ contactInformation.hours }}</span>
              </li>
            </ul>
          </div>
        </div>

        <div class="footer-bottom">
          <span
            >&copy; {{ new Date().getFullYear() }} {{ tr("foot.rights") }}</span
          >
        </div>
      </div>
    </footer>
  </div>
</template>
