<script setup>
import { computed, ref } from 'vue';
import { get, upload, Unsupported } from 'admin-light';

const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const data = props.field.data || {};
// "image" (thumbnails, images only) or "file" (any file).
const isImage = data.kind === 'image';
const noun = isImage ? 'image' : 'file';
const known = ref(Object.fromEntries((data.files || []).map((file) => [file.id, file])));
const open = ref(false);
const files = ref([]);
const query = ref('');
const busy = ref(false);
const error = ref('');

const currentId = computed(() => props.modelValue?.Files?.[0] || null);
const current = computed(() => (currentId.value ? known.value[currentId.value] : null));

async function browse() {
  open.value = !open.value;
  if (open.value) {
    await search();
  }
}

async function search() {
  busy.value = true;
  try {
    files.value = (await get('/files', { q: query.value, kind: data.kind })).files;
    files.value.forEach((file) => { known.value[file.id] = file; });
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = false;
  }
}

function choose(file) {
  known.value[file.id] = file;
  emit('update:modelValue', { Files: [file.id] });
  open.value = false;
}

async function onUpload(event) {
  const file = event.target.files?.[0];
  if (!file) {
    return;
  }
  busy.value = true;
  error.value = '';
  const formData = new FormData();
  formData.append('file', file);
  formData.append('folder', data.folder || '');
  formData.append('kind', data.kind);
  try {
    choose((await upload('/upload', formData)).file);
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = false;
    event.target.value = '';
  }
}
</script>

<template>
  <Unsupported v-if="data.kind !== 'image' && data.kind !== 'file'" :field="field" />
  <div v-else class="al-img">
    <div class="al-img__current">
      <img v-if="current?.thumb" :src="current.thumb" alt="" class="al-img__thumb">
      <span v-else-if="isImage || !current" class="al-img__empty">No {{ noun }}</span>
      <div class="al-img__meta">
        <span v-if="current">{{ current.title || current.name }}</span>
        <span v-else-if="currentId">#{{ currentId }}</span>
        <div v-if="!field.readOnly" class="al-img__actions">
          <!-- Wording of the classic UploadField. -->
          <button type="button" class="al-btn al-btn--small" :aria-expanded="open" @click="browse">Choose existing</button>
          <label class="al-btn al-btn--small">Upload new<input type="file" :accept="isImage ? 'image/*' : null" class="al-visually-hidden" @change="onUpload"></label>
          <button v-if="currentId" type="button" class="al-btn al-btn--small al-btn--quiet" @click="emit('update:modelValue', { Files: [] })">Remove</button>
        </div>
      </div>
    </div>
    <p v-if="error" class="al-message al-message--error">{{ error }}</p>
    <div v-if="open" class="al-img__browser">
      <!-- Not a <form>: the field sits inside the page form. -->
      <div class="al-img__search">
        <input v-model="query" class="al-input" type="search" placeholder="Search" :aria-label="'Search ' + noun + 's'" @keydown.enter.prevent="search">
      </div>
      <p v-if="busy" class="al-hint">Loading…</p>
      <div class="al-img__grid">
        <button v-for="file in files" :key="file.id" type="button" class="al-img__tile" :class="{ 'is-selected': file.id === currentId }" :title="file.title" @click="choose(file)">
          <img v-if="file.thumb" :src="file.thumb" alt="" loading="lazy">
          <span>{{ file.title || file.name }}</span>
        </button>
      </div>
    </div>
  </div>
</template>
