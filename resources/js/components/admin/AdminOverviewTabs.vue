<script setup lang="ts">
import { Link, usePage } from "@inertiajs/vue3";
import { computed } from "vue";

import { useLanguage } from "@/composables/useLanguage";
import type { AppPageProps } from "@/types";

const props = defineProps<{
  active: "today" | "reports";
}>();

const { tr } = useLanguage();
const page = usePage<AppPageProps>();
const isOwner = computed(() => Boolean(page.props.auth.isOwner));
</script>

<template>
  <nav
    v-if="isOwner"
    class="admin-tabs"
    :aria-label="tr('ad.today.title')"
    data-overview-tabs
  >
    <Link
      href="/admin"
      class="admin-tab"
      :aria-current="props.active === 'today' ? 'page' : undefined"
    >
      {{ tr("ad.nav.dashboard") }}
    </Link>
    <Link
      href="/admin/reports"
      class="admin-tab"
      :aria-current="props.active === 'reports' ? 'page' : undefined"
    >
      {{ tr("ad.reports.title") }}
    </Link>
  </nav>
</template>
