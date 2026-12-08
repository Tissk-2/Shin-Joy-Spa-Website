<script setup lang="ts">
import { router } from "@inertiajs/vue3";
import { DialogContent, DialogOverlay, DialogPortal } from "radix-vue";
import { computed, nextTick, ref, watch } from "vue";

import { Dialog, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useLanguage } from "@/composables/useLanguage";

export type BookingServiceDialogMode = "pause" | "edit-note" | "resume";

const props = defineProps<{
  mode: BookingServiceDialogMode | null;
  currentReason?: string | null;
}>();
const emit = defineEmits<{ close: [changed: boolean] }>();

const { tr } = useLanguage();
const heading = ref<HTMLElement | null>(null);
const feedback = ref<HTMLElement | null>(null);
const reasonValue = ref("");
const processing = ref(false);
const errors = ref<Record<string, string>>({});

const open = computed(() => props.mode !== null);
const showReasonField = computed(
  () => props.mode === "pause" || props.mode === "edit-note",
);

const reason = computed({
  get: () => reasonValue.value,
  set: (value: string) => {
    reasonValue.value = value.slice(0, 500);
  },
});

const titleKey = computed(() => {
  if (props.mode === "edit-note") return "ad.servicePause.editNoteTitle";
  if (props.mode === "resume") return "ad.servicePause.resumeTitle";
  return "ad.servicePause.pauseTitle";
});

const descriptionKey = computed(() => {
  if (props.mode === "edit-note") return "ad.servicePause.editNoteDesc";
  if (props.mode === "resume") return "ad.servicePause.resumeDesc";
  return "ad.servicePause.pauseDesc";
});

const submitKey = computed(() => {
  if (props.mode === "edit-note") return "ad.servicePause.editNoteConfirm";
  if (props.mode === "resume") return "ad.servicePause.resumeConfirm";
  return "ad.servicePause.pauseConfirm";
});

const hasErrors = computed(() => Object.keys(errors.value).length > 0);
const formErrors = computed(() =>
  Object.entries(errors.value)
    .filter(([key]) => key !== "reason")
    .map(([, value]) => value),
);

watch(
  open,
  (isOpen) => {
    if (!isOpen || !props.mode) return;
    reasonValue.value =
      props.mode === "edit-note" ? (props.currentReason ?? "") : "";
    errors.value = {};
  },
  { immediate: true },
);

function close(): void {
  if (!processing.value) emit("close", false);
}

function submit(): void {
  if (processing.value || !props.mode) return;
  const isPaused = props.mode !== "resume";
  processing.value = true;
  errors.value = {};
  router.patch(
    "/admin/booking-service-status",
    {
      is_paused: isPaused,
      reason: isPaused ? reasonValue.value.trim() || null : null,
    },
    {
      preserveScroll: true,
      onSuccess: () => emit("close", true),
      onError: (responseErrors) => {
        errors.value = responseErrors;
        void nextTick(() => feedback.value?.focus());
      },
      onFinish: () => {
        processing.value = false;
      },
    },
  );
}
</script>

<template>
  <Dialog :open="open" @update:open="(value) => value || close()">
    <DialogPortal>
      <DialogOverlay class="admin-dialog-overlay" />
      <DialogContent
        class="admin-shell admin-dialog-content"
        role="alertdialog"
        data-booking-service-dialog
        @open-auto-focus="
          (event) => {
            event.preventDefault();
            heading?.focus();
          }
        "
        @close-auto-focus="(event) => event.preventDefault()"
        @interact-outside.prevent
        @escape-key-down="
          (event) => {
            if (processing) event.preventDefault();
          }
        "
      >
        <DialogTitle as-child>
          <h2 ref="heading" tabindex="-1">{{ tr(titleKey) }}</h2>
        </DialogTitle>
        <DialogDescription>{{ tr(descriptionKey) }}</DialogDescription>
        <p v-if="processing" role="status" aria-live="polite">
          {{ tr("ad.confirm.processing") }}
        </p>
        <form
          data-booking-service-form
          :aria-busy="processing"
          :aria-describedby="
            hasErrors ? 'admin-booking-service-error' : undefined
          "
          @submit.prevent="submit"
        >
          <fieldset v-if="showReasonField" :disabled="processing">
            <label for="admin-booking-pause-reason">{{
              tr("ad.servicePause.reasonLabel")
            }}</label>
            <p
              id="admin-booking-pause-reason-hint"
              class="admin-record-secondary"
            >
              {{ tr("ad.servicePause.reasonHint") }}
            </p>
            <textarea
              id="admin-booking-pause-reason"
              v-model="reason"
              class="admin-control"
              name="reason"
              rows="3"
              maxlength="500"
              :placeholder="tr('ad.servicePause.reasonPlaceholder')"
              :aria-invalid="Boolean(errors.reason)"
              :aria-describedby="
                [
                  'admin-booking-pause-reason-hint',
                  errors.reason ? 'admin-booking-pause-reason-error' : '',
                ]
                  .filter(Boolean)
                  .join(' ')
              "
            />
            <p
              v-if="errors.reason"
              id="admin-booking-pause-reason-error"
              class="admin-filter-error"
              role="alert"
            >
              {{ errors.reason }}
            </p>
          </fieldset>
          <div
            v-if="hasErrors"
            id="admin-booking-service-error"
            ref="feedback"
            class="admin-filter-error"
            role="alert"
            tabindex="-1"
          >
            <p>{{ tr("ad.confirm.error") }}</p>
            <p v-for="(error, index) in formErrors" :key="index">
              {{ error }}
            </p>
          </div>
          <div class="admin-status-actions">
            <button
              class="admin-button"
              data-cancel-booking-service
              type="button"
              :disabled="processing"
              @click="close()"
            >
              {{ tr("ad.confirm.cancel") }}
            </button>
            <button
              class="admin-button"
              :class="
                mode === 'pause'
                  ? 'admin-button--danger-solid'
                  : 'admin-button--primary'
              "
              type="submit"
              data-submit-booking-service
              :disabled="processing"
            >
              {{ tr(submitKey) }}
            </button>
          </div>
        </form>
      </DialogContent>
    </DialogPortal>
  </Dialog>
</template>
