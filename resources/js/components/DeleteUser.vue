<script setup lang="ts">
import { useForm } from "@inertiajs/vue3";
import { Eye, EyeOff } from "lucide-vue-next";
import { DialogContent, DialogOverlay, DialogPortal } from "radix-vue";
import { ref } from "vue";
import { Dialog, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { useLanguage } from "@/composables/useLanguage";

const props = withDefaults(
  defineProps<{
    activeBookingsCount?: number;
  }>(),
  { activeBookingsCount: 0 },
);
const { tr } = useLanguage();
const open = ref(false);
const showPassword = ref(false);
const passwordInput = ref<HTMLInputElement | null>(null);

const form = useForm({
  password: "",
});

function close(): void {
  open.value = false;
  showPassword.value = false;
  form.clearErrors();
  form.reset();
}

function deleteUser(): void {
  form.delete("/settings/profile", {
    // Stay in place for a wrong password; a deleted account opens the home page at the top.
    preserveScroll: "errors",
    onSuccess: () => close(),
    onError: () => passwordInput.value?.focus(),
    onFinish: () => form.reset(),
  });
}
</script>

<template>
  <section
    class="account-block account-block--danger"
    aria-labelledby="delete-account-title"
  >
    <h2 id="delete-account-title">{{ tr("profile.delete.title") }}</h2>
    <p class="account-hint">
      {{ tr("profile.delete.subtitle") }}
      {{ tr("profile.delete.warningBody") }}
    </p>
    <div class="account-actions">
      <button
        type="button"
        class="btn btn--ghost account-danger-button"
        @click="open = true"
      >
        {{ tr("profile.delete.title") }}
      </button>
    </div>

    <Dialog :open="open" @update:open="(value) => (value ? null : close())">
      <DialogPortal>
        <DialogOverlay class="account-dialog-overlay" />
        <DialogContent class="account-dialog" role="alertdialog">
          <form novalidate @submit.prevent="deleteUser">
            <DialogTitle as-child>
              <h2>{{ tr("profile.delete.dialogTitle") }}</h2>
            </DialogTitle>
            <DialogDescription as-child>
              <p class="account-hint">{{ tr("profile.delete.dialogBody") }}</p>
            </DialogDescription>
            <p
              v-if="props.activeBookingsCount > 0"
              class="err"
              role="status"
              data-delete-active-bookings
            >
              {{
                tr("profile.delete.activeBookingsWarning", {
                  count: props.activeBookingsCount,
                })
              }}
            </p>
            <div class="field">
              <label for="delete-password">{{
                tr("profile.delete.password")
              }}</label>
              <div class="input-wrap">
                <input
                  id="delete-password"
                  ref="passwordInput"
                  v-model="form.password"
                  :type="showPassword ? 'text' : 'password'"
                  name="password"
                  autocomplete="current-password"
                  :aria-invalid="form.errors.password ? 'true' : undefined"
                  :aria-describedby="
                    form.errors.password ? 'delete-password-error' : undefined
                  "
                />
                <button
                  type="button"
                  class="pw-toggle"
                  :aria-pressed="showPassword"
                  :aria-label="
                    showPassword
                      ? tr('auth.hidePassword')
                      : tr('auth.showPassword')
                  "
                  @click="showPassword = !showPassword"
                >
                  <Eye v-if="!showPassword" aria-hidden="true" />
                  <EyeOff v-else aria-hidden="true" />
                </button>
              </div>
              <span
                v-if="form.errors.password"
                id="delete-password-error"
                class="err"
                >{{ form.errors.password }}</span
              >
            </div>
            <div class="account-actions">
              <button type="button" class="btn btn--ghost" @click="close">
                {{ tr("profile.delete.cancel") }}
              </button>
              <button
                type="submit"
                class="btn btn--primary account-danger-submit"
                :disabled="form.processing"
              >
                {{ tr("profile.delete.confirm") }}
              </button>
            </div>
          </form>
        </DialogContent>
      </DialogPortal>
    </Dialog>
  </section>
</template>
