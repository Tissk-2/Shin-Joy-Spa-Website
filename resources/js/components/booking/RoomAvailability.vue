<script setup lang="ts">
import { computed } from "vue";
import type { AvailabilityStatus } from "@/composables/useRoomAvailability";
import {
  jakartaAppointment,
  slotFreeRooms,
  slotTotalRooms,
  type AvailabilitySlot,
} from "@/lib/roomAvailability";

const props = defineProps<{
  language: string;
  status: AvailabilityStatus;
  slots: readonly {
    readonly start_at: string;
    readonly rooms?: Readonly<AvailabilitySlot["rooms"]>;
    readonly available_rooms?: number;
    readonly total_rooms?: number;
    readonly has_waiting_requests?: boolean;
    readonly waiting_requests_count?: number;
  }[];
  selectedTime: string;
  generatedAt: string | null;
  // On the review step the time cannot be changed here, so say how to go on.
  reviewing?: boolean;
  // Staff see individual rooms; guests only need a plain-language summary.
  showRooms?: boolean;
  // Single concise status line under the time picker on the customer booking form.
  compact?: boolean;
  // Tighter spacing when docked inline beneath the active mobile time band.
  docked?: boolean;
  // What is still missing, so the prompt does not ask for a choice already made.
  needs?: "treatment" | "date";
  // Time restored after sign-in/verification that became full before the customer returned.
  restoredTimeLost?: string;
  // Route expired-session sign-in through the parent's draft-preserving handoff on left click.
  handoffSignIn?: boolean;
}>();
const emit = defineEmits<{ refresh: []; signIn: [] }>();
function onSignInClick(event: MouseEvent): void {
  if (
    !props.handoffSignIn ||
    event.defaultPrevented ||
    event.button !== 0 ||
    event.metaKey ||
    event.ctrlKey ||
    event.shiftKey ||
    event.altKey
  ) {
    return;
  }
  event.preventDefault();
  emit("signIn");
}
const copy = computed(() =>
  props.language === "id"
    ? {
        title: "Ketersediaan ruangan",
        rooms: "Ruangan",
        refresh: "Muat ulang ketersediaan",
        refreshShort: "Muat ulang",
        refreshing: "Memeriksa…",
        incomplete:
          "Pilih perawatan, tanggal, dan jumlah tamu untuk melihat ketersediaan.",
        treatment: "Pilih perawatan dan durasinya untuk melihat ketersediaan.",
        date: "Pilih tanggal untuk melihat ketersediaan.",
        loading: "Memuat ketersediaan ruangan…",
        invalid:
          "Pilihan tidak valid. Periksa perawatan, tanggal, dan jumlah tamu, lalu muat ulang.",
        "rate-limit":
          "Terlalu banyak permintaan. Tunggu sebentar, lalu muat ulang.",
        auth: "Sesi Anda berakhir atau akses tidak tersedia. Masuk kembali, lalu muat ulang.",
        signIn: "Masuk kembali",
        unavailable:
          "Ketersediaan belum dapat dimuat. Muat ulang untuk mencoba lagi.",
        empty: "Tidak ada waktu mulai untuk tanggal dan perawatan ini.",
        incompatible:
          "Tidak ada ruangan yang sesuai dengan perawatan dan jumlah tamu ini.",
        occupied:
          "Semua ruangan yang sesuai sudah terisi untuk waktu yang ditampilkan. Pilih tanggal atau perawatan lain, atau muat ulang.",
        slotUnavailable:
          "Jam {time} WIB sudah tidak tersedia. Pilih waktu lain atau muat ulang.",
        restoredLost:
          "Jam {time} WIB baru saja terisi saat Anda masuk atau memverifikasi akun. Pilih waktu lain atau muat ulang.",
        chooseRooms: "Pilih waktu untuk melihat ruangan yang sesuai.",
        chooseSummary: "Pilih waktu untuk memeriksa ketersediaan.",
        summaryAvailable: "Jam {time} WIB tersedia.",
        summaryLastRoom: "Tinggal 1 ruangan kosong untuk jam {time} WIB.",
        available: "Tersedia",
        busy: "Tidak tersedia",
        capacity: "Kapasitas",
        updated: "Diperiksa",
        caveat:
          "Ketersediaan dapat berubah. Persetujuan staf memesan ruangan yang sesuai dan memastikan terapisnya.",
        waitingGuest:
          "Ada permintaan lain yang juga menunggu untuk jam {time} WIB. Anda tetap bisa mengirim pesanan, atau pilih jam lain agar lebih pasti.",
        waitingGuestLast:
          "Tinggal 1 ruangan di jam {time} WIB, dan ada permintaan lain yang juga menunggu. Staf mengonfirmasi sesuai urutan masuk, atau Anda bisa pilih jam lain agar lebih pasti.",
        waitingOne:
          "{count} permintaan sedang menunggu konfirmasi untuk waktu ini.",
        waitingCount:
          "{count} permintaan sedang menunggu konfirmasi untuk waktu ini.",
        blocked:
          "Periksa ketersediaan terbaru dan pilih kembali waktu yang tersedia sebelum melanjutkan.",
      }
    : {
        title: "Room availability",
        rooms: "Rooms",
        refresh: "Refresh availability",
        refreshShort: "Refresh",
        refreshing: "Checking…",
        incomplete:
          "Choose treatment, date and guest count to see availability.",
        treatment: "Choose a treatment and its length to see availability.",
        date: "Choose a date to see availability.",
        loading: "Loading room availability…",
        invalid:
          "Invalid selection. Check treatment, date and guests, then refresh.",
        "rate-limit": "Too many requests. Wait a moment, then refresh.",
        auth: "Your session expired or access is unavailable. Sign in again, then refresh.",
        signIn: "Sign in",
        unavailable: "Availability could not be loaded. Refresh to try again.",
        empty: "No start times are available for this date and treatment.",
        incompatible: "No compatible rooms for this treatment and guest count.",
        occupied:
          "Suitable rooms are fully occupied for the displayed times. Choose another date or treatment, or refresh.",
        slotUnavailable:
          "{time} WIB is no longer available. Choose another time or refresh.",
        restoredLost:
          "{time} WIB filled up while you signed in or verified your email. Choose another time or refresh.",
        chooseRooms: "Choose a time to see suitable rooms.",
        chooseSummary: "Choose a time to check availability.",
        summaryAvailable: "{time} WIB is available.",
        summaryLastRoom: "Only 1 room left for {time} WIB.",
        available: "Available",
        busy: "Unavailable",
        capacity: "Capacity",
        updated: "Checked",
        caveat:
          "Availability can change. Staff approval reserves a suitable room and confirms the therapist.",
        waitingGuest:
          "Another request is also awaiting review for {time} WIB. You can still send your request, or pick another time to be surer.",
        waitingGuestLast:
          "Only 1 room is left for {time} WIB, and another request is also awaiting review. Staff confirm in order received, or you can pick another time to be surer.",
        waitingOne:
          "1 pending request is waiting for confirmation at this time.",
        waitingCount:
          "{count} pending requests are waiting for confirmation at this time.",
        blocked:
          "Check the latest availability and select an available time again before continuing.",
      },
);
const selected = computed(() =>
  props.slots.find(
    (slot) => jakartaAppointment(slot.start_at).time === props.selectedTime,
  ),
);
const freeRoomCount = computed(() =>
  selected.value ? slotFreeRooms(selected.value) : 0,
);
const totalRoomCount = computed(() =>
  selected.value ? slotTotalRooms(selected.value) : 0,
);
const isLastRoom = computed(
  () => freeRoomCount.value === 1 && totalRoomCount.value > 1,
);
const selectedAvailable = computed(() => freeRoomCount.value > 0);
const restoredLostMessage = computed(() =>
  props.status === "success" && props.restoredTimeLost && !props.selectedTime
    ? copy.value.restoredLost.replace("{time}", props.restoredTimeLost)
    : "",
);
const message = computed(() => {
  if (props.status === "incomplete" && props.needs)
    return copy.value[props.needs];
  if (props.status !== "success")
    return props.status === "disabled" ? "" : copy.value[props.status];
  if (!props.slots.length) return copy.value.empty;
  if (!props.slots.some((slot) => slotTotalRooms(slot) > 0))
    return copy.value.incompatible;
  if (!props.slots.some((slot) => slotFreeRooms(slot) > 0))
    return copy.value.occupied;
  if (selected.value && !selectedAvailable.value) {
    return copy.value.slotUnavailable.replace("{time}", props.selectedTime);
  }
  if (restoredLostMessage.value) {
    return restoredLostMessage.value;
  }
  return selected.value
    ? ""
    : props.showRooms
      ? copy.value.chooseRooms
      : copy.value.chooseSummary;
});
const waitingNote = computed(() => {
  if (
    props.status !== "success" ||
    !selected.value ||
    !selectedAvailable.value ||
    selected.value.has_waiting_requests !== true
  )
    return "";
  const count = selected.value.waiting_requests_count;
  if (typeof count === "number" && count > 0) {
    if (props.language !== "id" && count === 1) return copy.value.waitingOne;
    return copy.value.waitingCount.replace("{count}", String(count));
  }
  const template = isLastRoom.value
    ? copy.value.waitingGuestLast
    : copy.value.waitingGuest;
  return template.replace("{time}", props.selectedTime);
});
const guestSummary = computed(() => {
  if (
    props.showRooms ||
    props.status !== "success" ||
    !selected.value ||
    !selectedAvailable.value ||
    waitingNote.value
  )
    return "";
  const template = isLastRoom.value
    ? copy.value.summaryLastRoom
    : copy.value.summaryAvailable;
  return template.replace("{time}", props.selectedTime);
});
const checkedAt = computed(() =>
  props.generatedAt ? jakartaAppointment(props.generatedAt) : null,
);
const compactVisible = computed(
  () =>
    props.status !== "disabled" &&
    (props.status !== "incomplete" || Boolean(props.reviewing)),
);
</script>

<template>
  <div
    v-if="compact"
    v-show="compactVisible"
    data-room-availability
    data-room-availability-compact
    class="room-availability room-availability--compact"
    :class="{
      'room-availability--review': reviewing,
      'room-availability--docked': docked,
    }"
    :aria-busy="status === 'loading'"
  >
    <p
      v-if="!reviewing && waitingNote"
      id="room-availability-waiting"
      data-availability-waiting
      class="room-availability__waiting"
      role="status"
      aria-live="polite"
    >
      {{ waitingNote }}
    </p>
    <div
      v-if="!reviewing"
      class="room-availability__line"
      :class="{ 'room-availability__line--meta': Boolean(waitingNote) }"
    >
      <p
        v-if="guestSummary || message"
        id="room-availability-status"
        :data-availability-restored-lost="restoredLostMessage ? '' : undefined"
        :class="
          restoredLostMessage
            ? 'room-availability__waiting room-availability__waiting--full'
            : guestSummary
              ? 'room-availability__summary'
              : 'room-availability__note'
        "
        role="status"
        aria-live="polite"
      >
        <span v-if="guestSummary" data-availability-summary>{{
          guestSummary
        }}</span>
        <template v-else>{{ message }}</template>
        <span
          v-if="guestSummary && checkedAt"
          class="room-availability__checked room-availability__note"
        >
          {{ copy.updated }} {{ checkedAt.time }} WIB
        </span>
      </p>
      <span
        v-else-if="waitingNote && checkedAt"
        class="room-availability__checked room-availability__note"
      >
        {{ copy.updated }} {{ checkedAt.time }} WIB
      </span>
      <a
        v-if="status === 'auth'"
        href="/login"
        class="room-availability__refresh room-availability__login"
        data-availability-login
        @click="onSignInClick"
      >
        {{ copy.signIn }}
      </a>
      <button
        v-if="status !== 'incomplete'"
        type="button"
        class="room-availability__refresh"
        data-availability-refresh
        :disabled="status === 'loading'"
        @click="$emit('refresh')"
      >
        {{ waitingNote && !checkedAt ? copy.refresh : copy.refreshShort }}
      </button>
    </div>
    <p
      v-if="reviewing && guestSummary"
      data-availability-summary
      class="room-availability__summary"
      role="status"
      aria-live="polite"
    >
      {{ guestSummary }}
    </p>
    <p
      v-if="reviewing && waitingNote"
      id="room-availability-waiting"
      data-availability-waiting
      class="room-availability__waiting"
      role="status"
      aria-live="polite"
    >
      {{ waitingNote }}
    </p>
    <p
      v-if="reviewing && status === 'loading'"
      id="room-availability-loading"
      class="room-availability__note"
      role="status"
      aria-live="polite"
      data-availability-loading
    >
      {{ copy.loading }}
    </p>
    <p
      v-if="reviewing && status !== 'loading' && !selectedAvailable"
      id="room-availability-status"
      class="room-availability__waiting"
      role="status"
      aria-live="polite"
    >
      {{ message || copy.blocked }}
    </p>
    <div v-if="reviewing" class="room-availability__line">
      <p
        v-if="status === 'success'"
        id="room-availability-caveat"
        class="room-availability__note"
      >
        {{ copy.caveat }}
        <template v-if="checkedAt">
          {{ copy.updated }}: {{ checkedAt.time }} WIB.</template
        >
      </p>
      <a
        v-if="status === 'auth'"
        href="/login"
        class="room-availability__refresh room-availability__login"
        data-availability-login
        @click="onSignInClick"
      >
        {{ copy.signIn }}
      </a>
      <button
        v-if="status !== 'incomplete'"
        type="button"
        class="room-availability__refresh"
        data-availability-refresh
        :disabled="status === 'loading'"
        @click="$emit('refresh')"
      >
        {{ status === "loading" ? copy.refreshing : copy.refresh }}
      </button>
    </div>
  </div>
  <section
    v-else
    data-room-availability
    class="bk-step__block room-availability"
    aria-labelledby="room-availability-heading"
    :aria-busy="status === 'loading'"
  >
    <div class="room-availability__head">
      <h3 id="room-availability-heading">{{ copy.title }}</h3>
      <button
        v-if="status !== 'incomplete'"
        type="button"
        class="room-availability__refresh"
        data-availability-refresh
        :disabled="status === 'loading'"
        @click="$emit('refresh')"
      >
        {{ copy.refresh }}
      </button>
    </div>
    <p
      v-if="message"
      id="room-availability-status"
      role="status"
      aria-live="polite"
    >
      {{ message }}
    </p>
    <a
      v-if="status === 'auth'"
      href="/login"
      class="room-availability__refresh room-availability__login"
      data-availability-login
    >
      {{ copy.signIn }}
    </a>
    <p
      v-else-if="guestSummary"
      id="room-availability-status"
      data-availability-summary
      class="room-availability__summary"
      role="status"
      aria-live="polite"
    >
      {{ guestSummary }}
    </p>
    <p
      v-if="waitingNote"
      id="room-availability-waiting"
      data-availability-waiting
      class="room-availability__waiting"
      role="status"
      aria-live="polite"
    >
      {{ waitingNote }}
    </p>
    <ul
      v-if="showRooms && selected?.rooms?.length"
      class="availability-rooms"
      :aria-label="copy.rooms"
    >
      <li v-for="room in selected.rooms" :key="room.code">
        <strong>{{ room.name }}</strong
        ><span v-if="room.type"> · {{ room.type }}</span>
        <span>
          · {{ copy.capacity }}: {{ room.capacity }} ·
          {{ room.available ? copy.available : copy.busy }}</span
        >
      </li>
    </ul>
    <p
      v-if="reviewing && status !== 'loading' && !selectedAvailable"
      class="room-availability__note"
    >
      {{ copy.blocked }}
    </p>
    <p
      v-if="status === 'success'"
      id="room-availability-caveat"
      class="room-availability__note"
    >
      {{ copy.caveat }}
      <template v-if="checkedAt">
        {{ copy.updated }}: {{ checkedAt.time }} WIB.</template
      >
    </p>
  </section>
</template>

<style scoped>
.room-availability {
  display: grid;
  gap: 0.5rem;
}
.room-availability--compact {
  margin-top: 0.35rem;
  gap: 0.45rem;
}
.room-availability--docked {
  margin-top: 0;
  gap: 0.25rem;
}
.room-availability--review {
  margin-top: 1.25rem;
  min-height: 4.75rem;
  padding-top: 0.9rem;
  border-top: 1px solid var(--line);
}
.room-availability__line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 0.25rem 0.85rem;
}
.room-availability__line--meta {
  padding-inline: 0.125rem;
}
.room-availability__waiting--full {
  flex: 1 1 100%;
}
.room-availability p {
  margin: 0;
}
.room-availability__head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 0.25rem 1rem;
}
.room-availability__head h3 {
  margin: 0;
  font-family: inherit;
  font-size: 1rem;
  font-weight: 700;
}
.room-availability__refresh {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  font-size: 0.85rem;
  font-weight: 600;
  text-decoration: underline;
  text-underline-offset: 3px;
  cursor: pointer;
}
.room-availability__refresh:disabled {
  cursor: default;
  opacity: 0.55;
}
.room-availability__login {
  display: inline-flex;
  align-items: center;
  justify-self: start;
}
.room-availability__summary {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.1rem 0.55rem;
  font-size: 0.875rem;
  font-weight: 600;
  line-height: 1.5;
  color: var(--ink);
}
.room-availability__checked {
  font-weight: 500;
  font-variant-numeric: tabular-nums;
}
.room-availability__note {
  color: var(--text-muted);
  font-size: 0.85rem;
  line-height: 1.55;
}
.room-availability__waiting {
  padding: 0.625rem 0.875rem;
  border: 1px solid
    color-mix(
      in srgb,
      var(--admin-warning, var(--gold-deep, currentColor)) 30%,
      transparent
    );
  border-radius: var(--admin-radius, 0.625rem);
  background: var(--admin-warning-bg, var(--gold-soft, transparent));
  color: var(--admin-warning, var(--ink, currentColor));
  font-size: 0.85rem;
  font-weight: 600;
  line-height: 1.5;
}
.room-availability--docked .room-availability__waiting {
  padding: 0.55rem 0 0.15rem;
  border: 0;
  border-top: 1px solid
    color-mix(
      in srgb,
      var(--admin-warning, var(--gold-deep, currentColor)) 38%,
      transparent
    );
  border-radius: 0;
  background: transparent;
}
.availability-rooms {
  margin: 0;
  padding-left: 1.25rem;
  overflow-wrap: anywhere;
}
.availability-rooms li {
  margin-block: 0.35rem;
}
</style>
