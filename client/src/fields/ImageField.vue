<script setup>
import { computed, ref } from 'vue';
import { upload, FileBrowser, Modal, Unsupported } from 'admin-light';

const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

/**
 * Single-file upload field (UploadField): upload a new file or choose one in
 * the file browser (a modal, starting in the field's folder). Class names of
 * the classic field (uploadfield, uploadfield-item__…) for Behat.
 */
const data = props.field.data || {};
// "image" (thumbnails, images only) or "file" (any file).
const isImage = data.kind === 'image';
const noun = isImage ? 'image' : 'file';
const known = ref(Object.fromEntries((data.files || []).map((file) => [file.id, file])));
const browsing = ref(false);
const browseFolder = ref(data.folderId || 0);
const busy = ref(false);
const error = ref('');

const currentId = computed(() => props.modelValue?.Files?.[0] || null);
const current = computed(() => (currentId.value ? known.value[currentId.value] : null));

/** Open the browser in the field's folder, or (view) in the current file's folder. */
function browse(folderId = data.folderId || 0) {
  browseFolder.value = folderId;
  browsing.value = true;
}

function choose(file) {
  // Records from the browser use the AssetAdmin shape; keep what the field shows.
  const info = {
    id: file.id,
    title: file.title,
    name: file.name || file.filename,
    thumb: file.thumbnail || file.smallThumbnail || file.url || null,
    folderId: file.parentId ?? file.parent?.id ?? 0,
  };
  known.value[info.id] = { ...known.value[info.id], ...info };
  emit('update:modelValue', { Files: [info.id] });
  browsing.value = false;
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
    const uploaded = (await upload('/upload', formData)).file;
    known.value[uploaded.id] = uploaded;
    emit('update:modelValue', { Files: [uploaded.id] });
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
  <div v-else class="al-img uploadfield">
    <div class="al-img__current uploadfield-item">
      <img v-if="current?.thumb" :src="current.thumb" alt="" class="al-img__thumb">
      <span v-else-if="isImage || !current" class="al-img__empty">No {{ noun }}</span>
      <div class="al-img__meta">
        <span v-if="current" class="uploadfield-item__title">{{ current.title || current.name }}</span>
        <span v-else-if="currentId" class="uploadfield-item__title">#{{ currentId }}</span>
        <div v-if="!field.readOnly" class="al-img__actions">
          <!-- Wording of the classic UploadField. -->
          <button type="button" class="al-btn al-btn--small" @click="browse()">Choose existing</button>
          <label class="al-btn al-btn--small" :class="{ 'is-busy': busy }">{{ busy ? 'Uploading…' : 'Upload new' }}<input type="file" :accept="isImage ? 'image/*' : null" class="al-visually-hidden" @change="onUpload"></label>
          <button v-if="currentId" type="button" class="al-btn al-btn--small uploadfield-item__view-btn" :aria-label="`Change ${current?.title || noun}`" @click="browse(current?.folderId ?? data.folderId ?? 0)">Change</button>
          <button v-if="currentId" type="button" class="al-btn al-btn--small al-btn--quiet uploadfield-item__remove-btn" :aria-label="`Remove ${current?.title || noun}`" @click="emit('update:modelValue', { Files: [] })">Remove</button>
        </div>
      </div>
    </div>
    <p v-if="error" class="al-message al-message--error" role="alert">{{ error }}</p>
    <Modal :open="browsing" :title="`Choose ${noun}`" width="1100px" @close="browsing = false">
      <FileBrowser v-if="browsing" mode="select" :start-folder="browseFolder" :kind="isImage ? 'image' : 'file'" @select="choose" />
    </Modal>
  </div>
</template>
