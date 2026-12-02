<script setup lang="ts">
import { computed } from "vue";
import { useLanguage } from "@/composables/useLanguage";
import type { AdminRoom } from "@/types";

const props = defineProps<{
  rooms: readonly AdminRoom[];
  generatedAt: string;
  schedulingEnabled: boolean;
  canEdit: boolean;
}>();
const { language, tr } = useLanguage();

type MapState = "guest" | "cleaning" | "off" | "blocked" | "free";
const states: readonly MapState[] = [
  "guest",
  "cleaning",
  "free",
  "blocked",
  "off",
];
const stateOf = (room: AdminRoom): MapState =>
  room.occupancy?.state ??
  (!room.isActive ? "off" : room.currentBlockCount > 0 ? "blocked" : "free");
const label = (state: MapState) =>
  ({
    guest: tr("ad.rooms.mapGuest"),
    cleaning: tr("ad.rooms.mapCleaning"),
    // Without scheduling no room is reserved, so an enabled room is only known to be open.
    free: tr(props.schedulingEnabled ? "ad.rooms.mapFree" : "ad.rooms.mapOpen"),
    blocked: tr("ad.rooms.blocked"),
    off: tr("ad.rooms.disabled"),
  })[state];
const counts = computed(() =>
  Object.fromEntries(
    states.map((state) => [
      state,
      props.rooms.filter((room) => stateOf(room) === state).length,
    ]),
  ),
);
// Counted from the observation, not the viewer's clock, so the map agrees with itself
// until the next refresh. A room still marked in use always has at least a minute left.
const minutesUntil = (value: string) =>
  Math.max(
    1,
    Math.ceil((Date.parse(value) - Date.parse(props.generatedAt)) / 60_000),
  );
const timeLeft = (value: string) => {
  const minutes = minutesUntil(value);
  if (minutes < 60) return tr("ad.rooms.mapLeftMinutes", { minutes });
  const hours = Math.floor(minutes / 60);
  return minutes % 60
    ? tr("ad.rooms.mapLeftHoursMinutes", { hours, minutes: minutes % 60 })
    : tr("ad.rooms.mapLeftHours", { hours });
};
// With scheduling off nothing records guests, so the key shows no count for them.
const keyStates = computed(() =>
  props.schedulingEnabled
    ? states
    : states.filter(
        (state) =>
          (state !== "guest" && state !== "cleaning") || counts.value[state],
      ),
);
// Only owners may edit rooms; other staff manage a room through its blocks.
const href = (room: AdminRoom) =>
  props.canEdit
    ? `/admin/rooms/${room.id}/edit`
    : `/admin/room-blocks?roomId=${room.id}`;
</script>

<template>
  <section class="admin-filter-panel" aria-labelledby="room-map">
    <h2 id="room-map" class="room-map__title">{{ tr("ad.rooms.map") }}</h2>
    <!-- One tile per room in code order: what is happening there now. -->
    <ul class="room-map" role="list" data-room-map>
      <li v-for="room in rooms" :key="room.id">
        <a
          :href="href(room)"
          class="room-map__room"
          :class="`room-map--${stateOf(room)}`"
          :data-room-map-id="room.id"
          :data-room-state="stateOf(room)"
        >
          <span class="room-map__code">{{ room.code }}</span>
          <span class="room-map__name">{{ room.name }}</span>
          <span class="room-map__status">
            <span class="room-map__state">{{ label(stateOf(room)) }}</span>
            <template v-if="room.occupancy?.state === 'guest'">
              <span class="room-map__who">{{
                room.occupancy.customerName
              }}</span>
              <span
                >{{
                  language === "id"
                    ? room.occupancy.packageNameId
                    : room.occupancy.packageNameEn
                }}
                · {{ timeLeft(room.occupancy.treatmentEndsAt) }} ·
                {{
                  tr("ad.rooms.mapGuestsOf", {
                    guests: room.occupancy.guests,
                    capacity: room.capacity,
                    count: room.capacity,
                  })
                }}</span
              >
            </template>
            <span v-else-if="room.occupancy">{{
              tr("ad.rooms.mapReadyIn", {
                minutes: minutesUntil(room.occupancy.endsAt),
              })
            }}</span>
            <span v-else-if="room.currentBlockCount > 0 && room.blocks[0]">{{
              room.blocks[0].reason
            }}</span>
          </span>
        </a>
      </li>
    </ul>
    <ul class="room-map__key" role="list">
      <li v-for="state in keyStates" :key="state" :data-room-map-key="state">
        <span class="room-map__swatch" :class="`room-map--${state}`" />
        <span>{{ label(state) }}</span>
        <span class="room-map__count">{{ counts[state] }}</span>
      </li>
    </ul>
    <p v-if="!schedulingEnabled" class="room-map__note">
      {{ tr("ad.rooms.mapSchedulingOff") }}
    </p>
  </section>
</template>

<style scoped>
/* Room tiles: code, name, then the state as a dot and a word, and who or what
   is in the room. A blocked room has a dashed edge; a disabled one is greyed. */
.room-map__title {
  font-size: var(--sj-text-lg);
  font-weight: 600;
}
.room-map {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 0.75rem;
  margin: 0;
  padding: 0;
  list-style: none;
}
.room-map > li {
  display: grid;
}
.room-map__room {
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  min-height: 6.75rem;
  padding: 0.75rem 0.875rem;
  border: 1px solid var(--sj-line);
  border-radius: var(--sj-r);
  background: var(--sj-surface);
  color: var(--sj-ink);
  text-decoration: none;
  transition: border-color var(--sj-fast) var(--sj-ease);
}
.room-map__room:hover {
  border-color: var(--sj-control-line);
}
.room-map__room.room-map--blocked {
  border-style: dashed;
  border-color: var(--sj-line-strong);
}
.room-map__room.room-map--off {
  background: var(--sj-sunken);
  color: var(--sj-ink-muted);
}
.room-map__code {
  color: var(--sj-ink-muted);
  font-size: var(--sj-text-xs);
}
.room-map__name {
  font-weight: 600;
}
.room-map__status {
  display: grid;
  gap: 0.125rem;
  margin-top: auto;
  padding-top: 0.5rem;
  color: var(--sj-ink-muted);
  font-size: var(--sj-text-xs);
}
.room-map__state {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
  color: var(--sj-ink-soft);
  font-weight: 500;
}
.room-map__who {
  color: var(--sj-ink);
  font-weight: 600;
}
.room-map__state::before,
.room-map__swatch {
  content: "";
  flex: none;
  width: 0.375rem;
  height: 0.375rem;
  border-radius: 50%;
  background: var(--sj-confirmed-dot);
}
.room-map--guest .room-map__state::before,
.room-map__swatch.room-map--guest {
  background: var(--sj-rose);
}
.room-map--cleaning .room-map__state::before,
.room-map__swatch.room-map--cleaning {
  background: var(--sj-done-dot);
}
.room-map--blocked .room-map__state::before,
.room-map__swatch.room-map--blocked {
  background: var(--sj-pending-dot);
}
.room-map--off .room-map__state::before,
.room-map__swatch.room-map--off {
  background: transparent;
  box-shadow: inset 0 0 0 1px var(--sj-control-line);
}
.room-map__key {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem 1.25rem;
  margin: 0;
  padding: 0;
  list-style: none;
  color: var(--sj-ink-soft);
  font-size: var(--sj-text-xs);
}
.room-map__key li {
  display: inline-flex;
  align-items: center;
  gap: 0.375rem;
}
.room-map__swatch {
  display: inline-block;
}
.room-map__count {
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.room-map__note {
  color: var(--sj-ink-muted);
  font-size: var(--sj-text-xs);
}
@media (max-width: 767px) {
  .room-map {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
