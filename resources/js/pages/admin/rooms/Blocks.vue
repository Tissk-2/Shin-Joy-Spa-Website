<script setup lang="ts">
import { computed } from "vue";
import { usePage } from "@inertiajs/vue3";
import { ChevronLeft, Plus } from "lucide-vue-next";
import AdminLayout from "@/layouts/admin/AdminLayout.vue";
import BlockHistory from "@/components/admin/rooms/BlockHistory.vue";
import { useLanguage } from "@/composables/useLanguage";
import type { RoomBlockSchedule } from "@/types";
defineProps<{ schedule: RoomBlockSchedule }>();
const { tr, language } = useLanguage();
const page = usePage();
const flash = computed(() => (page.props.flash as { status?: string })?.status);
const display = (value: string) =>
  new Intl.DateTimeFormat(language.value === "id" ? "id-ID" : "en-GB", {
    timeZone: "Asia/Jakarta",
    dateStyle: "medium",
    timeStyle: "short",
    hourCycle: "h23",
  }).format(new Date(value)) + " WIB";
</script>

<template>
  <div class="admin-shell">
    <AdminLayout
      :title="tr('ad.blocks.title')"
      :subtitle="
        tr(
          schedule.view === 'history'
            ? 'ad.blocks.subtitle_history'
            : 'ad.blocks.subtitle',
        )
      "
    >
      <template #back>
        <a href="/admin/rooms" class="admin-back-link"
          ><ChevronLeft aria-hidden="true" />{{ tr("ad.rooms.back") }}</a
        >
      </template>
      <template
        v-if="
          schedule.blockManagement.canManageBlocks &&
          schedule.blockManagement.ready
        "
        #actions
      >
        <a
          href="/admin/room-blocks/create"
          class="admin-button admin-button--primary"
          ><Plus aria-hidden="true" />{{ tr("ad.blocks.create") }}</a
        >
      </template>
      <div class="admin-content">
        <p v-if="flash" role="status" class="admin-flash">{{ flash }}</p>
        <nav class="admin-tabs" :aria-label="tr('ad.blocks.views')">
          <a
            v-for="view in ['active', 'history'] as const"
            :key="view"
            :href="`/admin/room-blocks?${schedule.roomId ? `roomId=${schedule.roomId}&` : ''}view=${view}`"
            :aria-current="
              (schedule.view ?? 'active') === view ? 'page' : undefined
            "
            class="admin-tab"
            >{{ tr(`ad.blocks.view_${view}`) }}</a
          >
        </nav>
        <div class="admin-notes">
          <p>{{ tr("ad.blocks.staffOnly") }}</p>
          <p>{{ tr("ad.blocks.limits") }}</p>
        </div>
        <div class="admin-filter-panel">
          <form
            action="/admin/room-blocks"
            method="get"
            class="admin-inline-form"
          >
            <input
              type="hidden"
              name="view"
              :value="schedule.view ?? 'active'"
            />
            <div class="admin-field admin-inline-form__grow">
              <label for="room-filter">{{ tr("ad.blocks.room") }}</label>
              <select
                id="room-filter"
                name="roomId"
                :value="schedule.roomId ?? ''"
                class="admin-control"
                :disabled="!schedule.rooms.length"
              >
                <option value="" disabled>
                  {{ tr("ad.blocks.selectRoom") }}
                </option>
                <option
                  v-for="room in schedule.rooms"
                  :key="room.id"
                  :value="room.id"
                >
                  {{ room.code }} · {{ room.name }}
                </option>
              </select>
            </div>
            <button
              class="admin-button"
              type="submit"
              :disabled="!schedule.rooms.length"
            >
              {{ tr("ad.blocks.filter") }}
            </button>
            <a
              :href="`/admin/room-blocks?view=${schedule.view ?? 'active'}`"
              class="admin-button"
              >{{ tr("ad.blocks.allRooms") }}</a
            >
          </form>
        </div>
        <p
          v-if="schedule.state === 'unavailable'"
          class="admin-empty"
          role="status"
        >
          {{ tr("ad.blocks.unavailable") }}
        </p>
        <template v-else>
          <p v-if="!schedule.blocks.length" class="admin-empty">
            {{
              tr(
                schedule.view === "history"
                  ? "ad.blocks.empty_history"
                  : "ad.blocks.empty",
              )
            }}
          </p>
          <ol v-if="schedule.blocks.length" class="admin-block-list">
            <li
              v-for="block in schedule.blocks"
              :key="block.id"
              class="admin-block-row"
            >
              <div class="admin-block-row__head">
                <h2>
                  {{ block.roomCode
                  }}<span class="admin-record-secondary">#{{ block.id }}</span>
                </h2>
                <span
                  class="admin-status"
                  :class="`admin-status--block-${block.state}`"
                  >{{ tr(`ad.blocks.${block.state}`) }}</span
                >
              </div>
              <div class="admin-block-row__body">
                <BlockHistory
                  v-if="schedule.view === 'history'"
                  :block="block"
                />
                <template v-else>
                  <p class="admin-block-row__when">
                    <time :datetime="block.startsAt">{{
                      display(block.startsAt)
                    }}</time>
                    →
                    <time :datetime="block.endsAt">{{
                      display(block.endsAt)
                    }}</time>
                  </p>
                  <p class="admin-block-row__reason">{{ block.reason }}</p>
                </template>
              </div>
              <a
                v-if="
                  schedule.blockManagement.canManageBlocks &&
                  schedule.blockManagement.ready
                "
                :href="`/admin/room-blocks/${block.id}/edit`"
                class="admin-button admin-button--compact admin-block-row__action"
                >{{
                  tr(
                    ["future", "active"].includes(block.state)
                      ? "ad.blocks.edit"
                      : "ad.blocks.details",
                  )
                }}</a
              >
            </li>
          </ol>
          <nav
            v-if="schedule.pagination.lastPage > 1"
            class="admin-pagination admin-pagination--pages"
            :aria-label="tr('ad.blocks.pagination')"
          >
            <a
              v-if="schedule.pagination.previous"
              :href="schedule.pagination.previous"
              class="admin-button"
              >{{ tr("ad.blocks.previous") }}</a
            >
            <p>
              {{
                tr("ad.blocks.pageOf", {
                  page: schedule.pagination.page,
                  lastPage: schedule.pagination.lastPage,
                })
              }}
            </p>
            <a
              v-if="schedule.pagination.next"
              :href="schedule.pagination.next"
              class="admin-button"
              >{{ tr("ad.blocks.next") }}</a
            >
          </nav>
        </template>
      </div>
    </AdminLayout>
  </div>
</template>
