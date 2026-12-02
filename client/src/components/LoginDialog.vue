<script setup>
import { nextTick, ref, watch } from 'vue';
import { finishLogin, login } from '../api.js';

/**
 * CMS login after the session expired: the CMSSecurity login form in an
 * iframe. Class names and the iframe id of the classic login dialog
 * (".login-dialog", "login-dialog-iframe"; Behat steps use them).
 */
const dialog = ref(null);

watch(() => login.open, async (open) => {
  await nextTick();
  if (open && !dialog.value?.open) {
    dialog.value?.showModal();
  } else if (!open && dialog.value?.open) {
    dialog.value.close();
  }
});

function cancel(event) {
  event?.preventDefault();
  finishLogin(false);
}
</script>

<template>
  <dialog ref="dialog" class="al-modal al-login-dialog" style="--al-modal-width: 480px" aria-labelledby="al-login-dialog-title" @cancel="cancel">
    <div v-if="login.open" class="al-modal__box modal-dialog login-dialog">
      <header class="al-modal__head modal-header">
        <h2 id="al-login-dialog-title" class="al-modal__title modal-title">Login</h2>
        <button type="button" class="al-modal__close btn-close" aria-label="Close" @click="cancel()">×</button>
      </header>
      <div class="al-modal__body modal-body login-dialog__body">
        <p class="al-hint">Your session has expired. Log in again to continue; unsaved changes are kept.</p>
        <iframe id="login-dialog-iframe" name="login-dialog-iframe" class="al-login-dialog__iframe login-dialog__body__iframe" :src="login.url" title="Login"></iframe>
      </div>
    </div>
  </dialog>
</template>
