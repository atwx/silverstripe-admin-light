<script setup>
import { inject, nextTick, ref } from 'vue';
import { boot } from '../api.js';

/**
 * Sudo mode prompt (SudoModePasswordField of the classic admin): sections and
 * records with sensitive data stay read-only until the member enters their
 * password again. Posts to the classic SudoModeController and reloads the form.
 */
defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
defineEmits(['update:modelValue']);

const reloadForm = inject('reloadForm', () => window.location.reload());
const open = ref(false);
const password = ref('');
const error = ref('');
const busy = ref(false);
const input = ref(null);

async function show() {
  open.value = true;
  await nextTick();
  input.value?.focus();
}

async function verify() {
  if (!password.value || busy.value) {
    return;
  }
  busy.value = true;
  error.value = '';
  try {
    const body = new URLSearchParams({ Password: password.value, SecurityID: boot.securityID });
    const response = await fetch(`${boot.base}/sudomode/activate`, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      body,
    });
    if (!response.ok) {
      const data = await response.json().catch(() => ({}));
      error.value = data.message || 'Verification failed';
      return;
    }
    password.value = '';
    reloadForm();
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <!-- Class names and wording of the classic sudo mode field (Behat). -->
  <div class="al-sudo al-alert sudo-mode-password-field" role="region" aria-label="Verify your identity">
    <p>These fields require you to verify your identity before you can edit them.</p>
    <button v-if="!open" type="button" class="al-btn sudo-mode-password-field__notice-button" @click="show">Verify to continue</button>
    <!-- Not a <form>: this sits inside the record form. -->
    <div v-else class="al-sudo__form" @keydown.enter.prevent="verify">
      <label :for="`${field.id}__password`">Your password</label>
      <input :id="`${field.id}__password`" ref="input" v-model="password" name="SudoModePassword" class="al-input" type="password" autocomplete="current-password" :aria-invalid="error ? 'true' : null" :aria-describedby="error ? `${field.id}__error` : null">
      <button type="button" class="al-btn al-btn--primary sudo-mode-password-field__verify-button" :disabled="busy" @click="verify">Verify</button>
      <p v-if="error" :id="`${field.id}__error`" class="al-message al-message--error" role="alert">{{ error }}</p>
    </div>
  </div>
</template>
