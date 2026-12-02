<script setup>
import { nextTick, onMounted, ref, watch } from 'vue';
import { get } from '../api.js';
import FileEditor from './FileEditor.vue';

/**
 * Picker side panel (upload fields): the chosen file with "Insert", and its
 * edit form under "Details". IDs and classes of the classic fileSelectForm.
 */
const props = defineProps({ id: { type: Number, required: true } });
const emit = defineEmits(['insert', 'close', 'saved']);

const record = ref(null);
const error = ref('');
const details = ref(false);
const insertButton = ref(null);

async function load() {
  error.value = '';
  try {
    record.value = (await get(`/assets/file/${props.id}`)).record;
  } catch (e) {
    error.value = e.message;
  }
}

async function onSaved(saved) {
  record.value = { ...record.value, ...saved };
  details.value = false;
  emit('saved', record.value);
  await nextTick();
  insertButton.value?.focus();
}

watch(() => props.id, () => {
  details.value = false;
  load();
});
onMounted(async () => {
  await load();
  await nextTick();
  insertButton.value?.focus();
});
</script>

<template>
  <aside class="al-file-editor al-file-select" aria-labelledby="Form_fileSelectForm_TitleHeader">
    <header class="al-file-editor__head editor-header">
      <h2 id="Form_fileSelectForm_TitleHeader" class="al-file-editor__title editor__heading">{{ record?.title || 'Loading…' }}</h2>
      <button type="button" class="al-btn al-btn--small al-btn--quiet al-file-editor__close" aria-label="Close" title="Close" @click="emit('close')">×</button>
    </header>
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>
    <form v-if="record" id="Form_fileSelectForm" class="al-file-select__form" @submit.prevent="emit('insert', record)">
      <div class="al-file-editor__preview">
        <span class="al-file-editor__preview-link">
          <img v-if="record.category === 'image' && record.url" :src="record.url" alt="">
          <span v-else class="al-file-editor__ext" aria-hidden="true">{{ (record.extension || '').toUpperCase() }}</span>
        </span>
      </div>
      <p class="al-hint al-file-select__meta">{{ record.name }}<template v-if="record.width"> · {{ record.width }}×{{ record.height }}</template></p>
      <div class="al-file-select__actions">
        <button ref="insertButton" type="submit" class="al-btn al-btn--primary" name="action_insert">Insert</button>
        <button type="button" class="al-btn" :aria-expanded="details" aria-controls="al-file-select-details" @click="details = !details">Details</button>
      </div>
    </form>
    <div v-if="details" id="al-file-select-details" class="al-file-select__details">
      <FileEditor :id="props.id" embedded @saved="onSaved" @close="details = false" />
    </div>
  </aside>
</template>
