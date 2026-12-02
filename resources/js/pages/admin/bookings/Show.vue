<script setup lang="ts">
import { Link, router, usePage } from "@inertiajs/vue3";
import { Check, ChevronLeft, Copy } from "lucide-vue-next";
import { DialogContent, DialogOverlay, DialogPortal } from "radix-vue";
import { computed, nextTick, onMounted, onUnmounted, ref } from "vue";

import BookingStatusDialog from "@/components/admin/BookingStatusDialog.vue";
import { Dialog, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useLanguage } from "@/composables/useLanguage";
import AdminLayout from "@/layouts/admin/AdminLayout.vue";
import {
  addMinutes,
  formatAppointment,
  formatDay,
  formatPrice,
  packageName as bookingPackageName,
  timeAgo,
  timezoneLabel,
} from "@/lib/adminBooking";
import type {
  AdminBookingDetailData,
  AdminBookingNotification,
  AppPageProps,
  BookingStatus,
} from "@/types";

const props = defineProps<{
  booking: AdminBookingDetailData;
  backUrl: string;
}>();
const { language, tr } = useLanguage();
const page = usePage<AppPageProps>();
const selectedNextStatus = ref<BookingStatus | null>(null);
const trigger = ref<HTMLButtonElement | null>(null);
const statusSummary = ref<HTMLElement | null>(null);
const copied = ref(false);

const packageName = computed(() =>
  bookingPackageName(props.booking, language.value),
);
const appointment = computed(() =>
  formatAppointment(props.booking.appointment, language.value),
);

const notifications = computed(() => props.booking.notifications ?? []);
// A guest without an email can't get status emails, so staff must tell them another way.
const needsContact = computed(() =>
  notifications.value.some(
    (notice) =>
      notice.channel === "customer" && notice.detail === "skipped: no_email",
  ),
);
const telegramMessageKey = computed(() => {
  const message = props.booking.telegramMessage;
  // A finished Telegram notice without a recorded chat message can mean Telegram was off
  // or the booking was entered by staff, so say clearly when no message was stored.
  if (!message) return "ad.notify.telegram.none";
  return message.state === "sent"
    ? `ad.notify.telegram.sent.${message.current ? "current" : "stale"}`
    : `ad.notify.telegram.${message.state}`;
});

function noticeStatus(notice: AdminBookingNotification): string {
  if (notice.state === "skipped") {
    const reason = (notice.detail ?? "").replace(/^skipped: /, "");
    const key =
      reason === "disabled" && notice.channel === "telegram"
        ? "ad.notify.skip.disabled.telegram"
        : `ad.notify.skip.${reason}`;
    const label = tr(key);
    // An unknown reason shows its code instead of an untranslated key.
    return tr("ad.notify.state.skipped", {
      reason: label === key ? reason : label,
    });
  }
  if (notice.state === "completed")
    return tr(`ad.notify.state.completed.${notice.channel}`);
  // A requeued delivery is "retry" with no attempts: nothing has failed since, so it is waiting.
  const state =
    notice.state === "retry" && notice.attempts === 0
      ? "pending"
      : notice.state;
  return tr(`ad.notify.state.${state}`, { attempts: notice.attempts });
}

// A failure's sanitized code, so an owner can quote it. A skip already explains itself.
function noticeDetail(notice: AdminBookingNotification): string | null {
  return notice.state === "failed" || notice.state === "retry"
    ? notice.detail
    : null;
}

function formatDate(value: string, includeTime = false): string {
  return new Intl.DateTimeFormat(language.value === "id" ? "id-ID" : "en-GB", {
    day: "numeric",
    month: "long",
    year: "numeric",
    ...(includeTime
      ? ({
          hour: "2-digit",
          minute: "2-digit",
          timeZone: props.booking.appointment.timezone,
        } as const)
      : { timeZone: "UTC" }),
  }).format(new Date(includeTime ? value : `${value}T00:00:00Z`));
}

// The main action goes last, as on Hari ini and Reservasi (Tolak, then Setujui), so the
// same thumb position always means the same answer.
const actions = computed(() =>
  [...props.booking.allowedTransitions].sort(
    (a, b) =>
      Number(a === "confirmed" || a === "completed") -
      Number(b === "confirmed" || b === "completed"),
  ),
);

// Declining a request is an everyday answer; cancelling a confirmed visit is not.
function actionClass(next: BookingStatus): string {
  if (next === "cancelled")
    return props.booking.status === "pending"
      ? "admin-button"
      : "admin-button admin-button--danger";
  if (next === "confirmed" || next === "completed")
    return "admin-button admin-button--primary";
  return "admin-button";
}

// Done is allowed from the visit's start, no-show from 15 minutes after start; until then
// the button waits with the reason. The clock ticks so a page left open unlocks on its own.
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 30_000)));
onUnmounted(() => clearInterval(clock));
function notYet(next: BookingStatus): boolean {
  const from =
    next === "completed"
      ? props.booking.completeFrom
      : next === "no_show"
        ? props.booking.noShowFrom
        : null;
  return Boolean(from) && now.value < Date.parse(from as string);
}

function openConfirmation(nextStatus: BookingStatus, event: MouseEvent): void {
  if (!props.booking.allowedTransitions.includes(nextStatus)) return;
  if (notYet(nextStatus)) return;
  trigger.value = event.currentTarget as HTMLButtonElement;
  selectedNextStatus.value = nextStatus;
}

// Back to the button that opened the dialog, or to the status when that button is gone.
function closeConfirmation(): void {
  selectedNextStatus.value = null;
  void nextTick(() => {
    const target = trigger.value;
    if (target?.isConnected && !target.disabled) target.focus();
    else statusSummary.value?.focus();
  });
}

async function copyReference(): Promise<void> {
  try {
    await navigator.clipboard.writeText(props.booking.reference);
    copied.value = true;
    window.setTimeout(() => (copied.value = false), 2000);
  } catch {
    copied.value = false;
  }
}

const payment = computed(() => props.booking.payment ?? null);
const showPaymentPanel = computed(() => {
  if (!payment.value) return false;
  return (
    payment.value.refunds.length > 0 ||
    (payment.value.state !== "at_spa_unrecorded" &&
      payment.value.state !== "unknown")
  );
});
const paymentStateLabel = computed(() =>
  payment.value ? tr(`ad.payment.state.${payment.value.state}`) : "",
);
function refundTriggerLabel(trigger: string): string {
  const key = `ad.payment.trigger.${trigger}`;
  const label = tr(key);
  return label === key ? trigger : label;
}

const canMarkRefunded = computed(
  () =>
    props.booking.canMarkRefunded === true &&
    payment.value?.state === "refund_due",
);
const refundOpen = ref(false);
const refundProcessing = ref(false);
const refundError = ref(false);
const refundNote = ref("");
const refundTrigger = ref<HTMLButtonElement | null>(null);

function openRefundDialog(event: MouseEvent): void {
  refundTrigger.value = event.currentTarget as HTMLButtonElement;
  refundNote.value = "";
  refundError.value = false;
  refundOpen.value = true;
}

function closeRefundDialog(): void {
  if (refundProcessing.value) return;
  refundOpen.value = false;
  void nextTick(() => {
    const target = refundTrigger.value;
    if (target?.isConnected && !target.disabled) target.focus();
  });
}

function submitRefund(): void {
  if (refundProcessing.value) return;
  refundProcessing.value = true;
  refundError.value = false;
  router.patch(
    `/admin/bookings/${encodeURIComponent(props.booking.reference)}/refund`,
    { note: refundNote.value.trim() || null },
    {
      preserveScroll: true,
      onSuccess: () => {
        refundOpen.value = false;
      },
      onError: () => {
        refundError.value = true;
      },
      onFinish: () => {
        refundProcessing.value = false;
      },
    },
  );
}
</script>

<template>
  <div class="admin-shell">
    <AdminLayout :title="booking.customer.name" :subtitle="appointment">
      <template #back>
        <Link class="admin-back-link" data-back-bookings :href="backUrl"
          ><ChevronLeft aria-hidden="true" />{{ tr("ad.detail.back") }}</Link
        >
      </template>
      <div class="admin-content">
        <section
          ref="statusSummary"
          class="admin-decision"
          :class="`admin-decision--${booking.status}`"
          tabindex="-1"
          :aria-label="tr('ad.table.status')"
        >
          <div class="admin-decision__state">
            <p class="admin-decision__status">
              <span class="sr-only">{{ tr("ad.table.status") }}</span
              ><strong
                class="admin-status"
                :class="`admin-status--${booking.status}`"
                >{{ tr(`ad.status.${booking.status}`) }}</strong
              ><span
                v-if="booking.requestedAt"
                class="admin-record-secondary admin-requested"
                >{{
                  tr("ad.list.requested", {
                    when: timeAgo(booking.requestedAt, language),
                  })
                }}</span
              >
            </p>
            <p class="admin-reference">
              <span class="sr-only">{{ tr("ad.booking.reference") }}</span>
              <span class="admin-code" data-booking-reference>{{
                booking.reference
              }}</span>
              <button
                type="button"
                class="admin-icon-button admin-icon-button--small"
                :aria-label="tr('ad.detail.copy')"
                :title="tr('ad.detail.copy')"
                @click="copyReference"
              >
                <Check v-if="copied" aria-hidden="true" />
                <Copy v-else aria-hidden="true" />
              </button>
              <span v-if="copied" class="sr-only" role="status">{{
                tr("ad.detail.copied")
              }}</span>
            </p>
          </div>
          <div
            v-if="booking.allowedTransitions.length"
            class="admin-decision__actions"
            role="group"
            :aria-label="tr('ad.table.action')"
          >
            <button
              v-for="status in actions"
              :key="status"
              :class="actionClass(status)"
              type="button"
              :data-next-status="status"
              :disabled="selectedNextStatus !== null || notYet(status)"
              :aria-describedby="
                notYet(status) ? `admin-action-wait-${status}` : undefined
              "
              @click="openConfirmation(status, $event)"
            >
              {{ tr(`ad.action.${booking.status}.${status}`) }}
            </button>
          </div>
          <template v-for="status in booking.allowedTransitions" :key="status">
            <p
              v-if="notYet(status)"
              :id="`admin-action-wait-${status}`"
              class="admin-record-secondary admin-decision__wait"
              :data-action-wait="status"
            >
              {{ tr(`ad.action.notYet.${status}`) }}
            </p>
          </template>
        </section>
        <p
          v-if="page.props.flash.status"
          class="admin-flash"
          role="status"
          aria-live="polite"
        >
          {{ page.props.flash.status }}
        </p>

        <div class="admin-detail-layout">
          <div class="admin-detail-main">
            <section
              v-if="booking.notes?.trim()"
              class="admin-guest-note"
              aria-labelledby="admin-notes-title"
            >
              <h2 id="admin-notes-title">{{ tr("ad.detail.notes") }}</h2>
              <p data-booking-notes>{{ booking.notes }}</p>
            </section>

            <section
              class="admin-detail-card"
              aria-labelledby="admin-appointment-title"
            >
              <h2 id="admin-appointment-title">
                {{ tr("ad.detail.appointment") }}
              </h2>
              <p class="admin-visit">
                <span class="admin-visit__day">{{
                  formatDay(booking.appointment.date, language, "full")
                }}</span>
                <span class="admin-visit__time"
                  >{{ booking.appointment.time }}–{{
                    addMinutes(
                      booking.appointment.time,
                      booking.totalDurationMinutes,
                    )
                  }}
                  {{ timezoneLabel(booking.appointment.timezone) }}</span
                >
              </p>
              <dl class="admin-facts">
                <div>
                  <dt>{{ tr("ad.table.guests") }}</dt>
                  <dd data-booking-guests>{{ booking.guests }}</dd>
                </div>
                <div>
                  <dt>{{ tr("bookings.totalDuration") }}</dt>
                  <dd>
                    {{ booking.totalDurationMinutes }}
                    {{ tr("bookings.minutes") }}
                  </dd>
                </div>
              </dl>
            </section>

            <section
              class="admin-detail-card"
              aria-labelledby="admin-treatment-title"
            >
              <h2 id="admin-treatment-title">
                {{ tr("ad.detail.treatment") }}
              </h2>
              <p class="admin-receipt__package">
                <strong>{{ packageName }}</strong
                ><span v-if="booking.package.isVip" class="admin-vip">{{
                  tr("bookings.vip")
                }}</span>
              </p>
              <dl class="admin-receipt">
                <div>
                  <dt>{{ tr("bookings.baseTreatment") }}</dt>
                  <dd>
                    <span
                      >{{
                        tr(`bookings.treatmentMode.${booking.treatmentMode}`)
                      }}
                      · {{ booking.base.durationMinutes }}
                      {{ tr("bookings.minutes") }}</span
                    >
                    <span class="admin-price">{{
                      formatPrice(booking.base.priceIdr)
                    }}</span>
                  </dd>
                </div>
                <div>
                  <dt>{{ tr("bookings.extension") }}</dt>
                  <dd v-if="booking.extension">
                    <span
                      >{{ booking.extension.durationMinutes }}
                      {{ tr("bookings.minutes") }}</span
                    >
                    <span class="admin-price">{{
                      formatPrice(booking.extension.priceIdr)
                    }}</span>
                  </dd>
                  <dd v-else>
                    <span class="admin-record-secondary">{{
                      tr("ad.detail.noExtension")
                    }}</span>
                  </dd>
                </div>
                <div class="admin-receipt__total">
                  <dt>{{ tr("bookings.totalPrice") }}</dt>
                  <dd class="admin-price">
                    {{ formatPrice(booking.totalPriceIdr) }}
                  </dd>
                </div>
              </dl>
            </section>

            <section
              v-if="showPaymentPanel && payment"
              class="admin-detail-card"
              data-admin-payment
              aria-labelledby="admin-payment-title"
            >
              <div class="admin-payment-header">
                <h2 id="admin-payment-title">{{ tr("ad.payment.title") }}</h2>
                <span
                  class="admin-status"
                  :class="`admin-payment-state--${payment.state}`"
                  data-admin-payment-state
                  >{{ paymentStateLabel }}</span
                >
              </div>
              <dl class="admin-facts">
                <div v-if="payment.paymentChannel">
                  <dt>{{ tr("ad.payment.channel") }}</dt>
                  <dd data-admin-payment-channel>
                    {{ payment.paymentChannel.toUpperCase() }}
                  </dd>
                </div>
                <div v-if="payment.providerOrderId">
                  <dt>{{ tr("ad.payment.orderId") }}</dt>
                  <dd class="admin-code" data-admin-payment-order>
                    {{ payment.providerOrderId }}
                  </dd>
                </div>
                <div v-if="payment.paidAt">
                  <dt>{{ tr("ad.payment.paidAt") }}</dt>
                  <dd>{{ formatDate(payment.paidAt, true) }}</dd>
                </div>
                <div v-if="payment.deadline">
                  <dt>{{ tr("ad.payment.deadline") }}</dt>
                  <dd>{{ formatDate(payment.deadline, true) }}</dd>
                </div>
              </dl>
              <button
                v-if="canMarkRefunded"
                type="button"
                class="admin-button admin-button--primary"
                data-mark-refunded
                @click="openRefundDialog"
              >
                {{ tr("ad.payment.markRefunded") }}
              </button>
              <div v-if="payment.refunds.length" class="admin-refunds">
                <h3>{{ tr("ad.payment.refunds") }}</h3>
                <ul role="list">
                  <li
                    v-for="refund in payment.refunds"
                    :key="refund.id"
                    data-admin-refund
                  >
                    <p>
                      <strong>{{
                        tr(`ad.payment.refundState.${refund.state}`)
                      }}</strong>
                      · {{ formatPrice(refund.amountIdr) }} ·
                      {{ refundTriggerLabel(refund.trigger) }}
                    </p>
                    <p v-if="refund.staffNote" class="admin-record-secondary">
                      {{ refund.staffNote }}
                    </p>
                  </li>
                </ul>
              </div>
            </section>
          </div>

          <aside class="admin-detail-side">
            <section
              class="admin-detail-card"
              aria-labelledby="admin-customer-title"
            >
              <h2 id="admin-customer-title">{{ tr("ad.detail.customer") }}</h2>
              <dl class="admin-stack">
                <div>
                  <dt>{{ tr("bookings.customerName") }}</dt>
                  <dd>{{ booking.customer.name }}</dd>
                </div>
                <div>
                  <dt>{{ tr("bookings.customerPhone") }}</dt>
                  <dd>
                    <a
                      v-if="booking.customer.phone"
                      class="admin-record-link"
                      :href="`tel:${encodeURIComponent(booking.customer.phone)}`"
                      >{{ booking.customer.phone }}</a
                    >
                    <template v-else>{{ tr("ad.detail.noPhone") }}</template>
                  </dd>
                </div>
                <div>
                  <dt>{{ tr("bookings.customerEmail") }}</dt>
                  <dd>
                    <a
                      v-if="booking.customer.email"
                      class="admin-record-link"
                      :href="`mailto:${encodeURIComponent(booking.customer.email)}`"
                      >{{ booking.customer.email }}</a
                    >
                    <template v-else>{{ tr("ad.detail.noEmail") }}</template>
                  </dd>
                </div>
                <div v-if="booking.origin?.source" data-booking-origin>
                  <dt>{{ tr("ad.detail.source") }}</dt>
                  <dd>
                    {{ tr(`ad.source.${booking.origin.source}`) }}
                    <template v-if="booking.origin.staffName">
                      ·
                      {{
                        tr("ad.detail.enteredBy", {
                          name: booking.origin.staffName,
                        })
                      }}
                    </template>
                  </dd>
                </div>
              </dl>
            </section>

            <section
              v-if="booking.assignedRoom"
              class="admin-detail-card"
              data-assigned-room
            >
              <h2>{{ tr("ad.room.title") }}</h2>
              <p class="admin-detail-card__lead">
                {{ booking.assignedRoom.name }}
                <span class="admin-record-secondary"
                  >{{ booking.assignedRoom.code }} ·
                  <template v-if="booking.assignedRoom.type"
                    >{{ booking.assignedRoom.type }} · </template
                  >{{ tr("ad.room.capacity") }}:
                  {{ booking.assignedRoom.capacity }}</span
                >
              </p>
              <p class="admin-record-secondary">
                {{ formatDate(booking.assignedRoom.startsAt, true) }} →
                {{ formatDate(booking.assignedRoom.endsAt, true) }}
              </p>
              <p
                v-if="booking.assignedRoom.releasedAt"
                class="admin-record-secondary"
              >
                {{ tr("ad.room.released") }}
                {{ formatDate(booking.assignedRoom.releasedAt, true) }}
              </p>
              <p
                v-else-if="
                  ['cancelled', 'completed', 'no_show'].includes(booking.status)
                "
                class="admin-record-secondary"
              >
                {{ tr("ad.room.retained") }}
              </p>
            </section>

            <section
              class="admin-detail-card admin-history"
              aria-labelledby="admin-history-title"
            >
              <h2 id="admin-history-title">{{ tr("ad.history.title") }}</h2>
              <p v-if="!booking.history.length" class="admin-record-secondary">
                {{ tr("ad.history.empty") }}
              </p>
              <ol v-else class="admin-timeline">
                <li
                  v-for="(change, index) in booking.history"
                  :key="index"
                  class="admin-history-item"
                  :class="`admin-history-item--${change.toStatus}`"
                >
                  <time :datetime="change.createdAt">{{
                    formatDate(change.createdAt, true)
                  }}</time>
                  <div>
                    <p>
                      <strong
                        >{{ tr(`ad.status.${change.fromStatus}`) }} →
                        {{ tr(`ad.status.${change.toStatus}`) }}</strong
                      >
                    </p>
                    <p>
                      {{
                        change.actor.name ??
                        tr(
                          change.reason === "slot_full"
                            ? "ad.history.systemAuto"
                            : "ad.history.system",
                        )
                      }}<span
                        v-if="change.actor.email"
                        class="admin-record-secondary admin-history-item__email"
                        >{{ change.actor.email }}</span
                      >
                    </p>
                    <p
                      v-if="change.operationalConfirmedAt"
                      data-operational-attestation
                    >
                      {{ tr("ad.history.operational") }}
                      {{ formatDate(change.operationalConfirmedAt, true) }}
                    </p>
                    <p>
                      <span
                        class="admin-record-secondary admin-history-item__label"
                        >{{ tr("ad.history.reason") }}</span
                      >{{
                        change.actor.name === null &&
                        change.reason === "slot_full"
                          ? tr("ad.history.slotFull")
                          : change.reason === "staff_declined"
                            ? tr("ad.history.staffDeclined")
                            : change.reason?.trim()
                              ? change.reason
                              : tr("ad.history.noReason")
                      }}
                    </p>
                  </div>
                </li>
              </ol>
            </section>

            <section
              class="admin-detail-card admin-history"
              aria-labelledby="admin-notify-title"
              data-notifications
            >
              <h2 id="admin-notify-title">{{ tr("ad.notify.title") }}</h2>
              <p
                v-if="booking.telegramMessage || notifications.length"
                data-telegram-message
              >
                <strong>{{ tr("ad.notify.channel.telegram") }}:</strong>
                {{ tr(telegramMessageKey) }}
              </p>
              <p v-if="needsContact" class="admin-callout" data-contact-task>
                {{ tr("ad.notify.contact") }}
              </p>
              <p v-if="!notifications.length" class="admin-record-secondary">
                {{ tr("ad.notify.empty") }}
              </p>
              <ol v-else class="admin-timeline">
                <li
                  v-for="(notice, index) in notifications"
                  :key="index"
                  class="admin-history-item"
                  data-notice
                  :data-notice-state="notice.state"
                >
                  <time :datetime="notice.updatedAt">{{
                    formatDate(notice.updatedAt, true)
                  }}</time>
                  <div>
                    <p>
                      <strong
                        >{{ tr(`ad.notify.event.${notice.event}`) }} ·
                        {{ tr(`ad.notify.channel.${notice.channel}`) }}</strong
                      >
                    </p>
                    <p>{{ noticeStatus(notice) }}</p>
                    <p
                      v-if="noticeDetail(notice)"
                      class="admin-record-secondary"
                    >
                      {{ noticeDetail(notice) }}
                    </p>
                  </div>
                </li>
              </ol>
            </section>
          </aside>
        </div>
      </div>
    </AdminLayout>
    <!-- Stays mounted: a change can remove the last action while the dialog is open. -->
    <BookingStatusDialog
      :booking="selectedNextStatus ? booking : null"
      :next-status="selectedNextStatus"
      :room-scheduling-enabled="booking.roomSchedulingEnabled"
      @close="closeConfirmation"
    />
    <Dialog
      :open="refundOpen"
      @update:open="(value) => value || closeRefundDialog()"
    >
      <DialogPortal>
        <DialogOverlay class="admin-dialog-overlay" />
        <DialogContent
          class="admin-shell admin-dialog-content"
          role="alertdialog"
          @interact-outside.prevent
          @escape-key-down="
            (event) => {
              if (refundProcessing) event.preventDefault();
            }
          "
        >
          <DialogTitle as-child
            ><h2>{{ tr("ad.payment.refundDialog.title") }}</h2></DialogTitle
          >
          <DialogDescription>{{
            tr("ad.payment.refundDialog.body")
          }}</DialogDescription>
          <form
            data-refund-confirmation
            :aria-busy="refundProcessing"
            @submit.prevent="submitRefund"
          >
            <fieldset :disabled="refundProcessing">
              <label for="admin-refund-note">{{
                tr("ad.payment.refundDialog.note")
              }}</label>
              <textarea
                id="admin-refund-note"
                v-model="refundNote"
                class="admin-control"
                name="note"
                rows="3"
                maxlength="500"
                aria-describedby="admin-refund-note-hint"
              />
              <p id="admin-refund-note-hint" class="admin-record-secondary">
                {{ tr("ad.payment.refundNote") }}
              </p>
            </fieldset>
            <p v-if="refundError" class="admin-filter-error" role="alert">
              {{ tr("ad.payment.refundDialog.error") }}
            </p>
            <div class="admin-status-actions">
              <button
                class="admin-button"
                type="button"
                :disabled="refundProcessing"
                @click="closeRefundDialog"
              >
                {{ tr("ad.payment.refundDialog.cancel") }}
              </button>
              <button
                class="admin-button admin-button--primary"
                type="submit"
                :disabled="refundProcessing"
              >
                {{ tr("ad.payment.refundDialog.confirm") }}
              </button>
            </div>
          </form>
        </DialogContent>
      </DialogPortal>
    </Dialog>
  </div>
</template>
