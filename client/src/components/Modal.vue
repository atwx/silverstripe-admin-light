<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';

/**
 * Modal dialog on the top layer (native <dialog> with showModal()), moved to
 * <body> so it never nests inside the page form. Escape, the close button and
 * a click on the backdrop emit "close"; the parent owns the open state.
 *
 *   <Modal :open="editing" title="Edit link" @close="editing = false">…</Modal>
 */
const props = defineProps({
  open: { type: Boolean, default: false },
  title: { type: String, default: '' },
  width: { type: String, default: '560px' },
});
const emit = defineEmits(['close']);
const dialog = ref(null);

watch(() => props.open, async (open) => {
  await nextTick();
  if (!dialog.value) {
    return;
  }
  if (open && !dialog.value.open) {
    dialog.value.showModal();
  } else if (!open && dialog.value.open) {
    dialog.value.close();
  }
}, { immediate: true });

function onCancel(event) {
  // Escape: let the parent decide (it closes by changing "open").
  event.preventDefault();
  emit('close');
}

function onBackdrop(event) {
  if (event.target === dialog.value) {
    emit('close');
  }
}

onBeforeUnmount(() => dialog.value?.open && dialog.value.close());
</script>

<template>
  <Teleport to="body">
    <dialog
      ref="dialog"
      class="al-modal"
      role="dialog"
      :style="{ '--al-modal-width': width }"
      :aria-label="title || undefined"
      @cancel="onCancel"
      @mousedown="onBackdrop"
    >
      <!-- modal-dialog/-header/-title/-body, btn-close: classes of the classic (Bootstrap) modals, which Behat steps look for. -->
      <div v-if="open" class="al-modal__box modal-dialog">
        <header class="al-modal__head modal-header">
          <h2 class="al-modal__title modal-title">{{ title }}</h2>
          <button type="button" class="al-modal__close btn-close" aria-label="Close" @click="emit('close')">×</button>
        </header>
        <div class="al-modal__body modal-body"><slot /></div>
        <footer v-if="$slots.actions" class="al-modal__actions"><slot name="actions" /></footer>
      </div>
    </dialog>
  </Teleport>
</template>
