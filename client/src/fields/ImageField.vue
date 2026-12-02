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
const multiple = !!data.multiple;
const noun = isImage ? 'image' : 'file';
const known = ref(Object.fromEntries((data.files || []).map((file) => [file.id, file])));
const browsing = ref(false);
const browseFolder = ref(data.folderId || 0);
const browseFile = ref(0);
// The picker reopens where a file was last chosen.
const lastFolder = ref(null);
const busy = ref(false);
const error = ref('');

const ids = computed(() => props.modelValue?.Files || []);
const currentId = computed(() => ids.value[0] || null);
const current = computed(() => (currentId.value ? known.value[currentId.value] : null));
// Changing one entry of a multi field replaces just that one.
const replacing = ref(null);

/** Open the browser in the field's folder, or (view) in the current file's folder. */
function browse(folderId = lastFolder.value ?? data.folderId ?? 0, fileId = 0) {
  browseFolder.value = folderId;
  browseFile.value = fileId;
  browsing.value = true;
}

function remember(file) {
  // Records from the browser use the AssetAdmin shape; keep what the field shows.
  const info = {
    id: file.id,
    title: file.title,
    name: file.name || file.filename,
    thumb: file.thumbnail || file.smallThumbnail || file.url || file.thumb || null,
    folderId: file.parentId ?? file.parent?.id ?? file.folderId ?? 0,
  };
  known.value[info.id] = { ...known.value[info.id], ...info };
  lastFolder.value = info.folderId;
  return info.id;
}

function choose(chosen) {
  const list = (Array.isArray(chosen) ? chosen : [chosen]).filter(Boolean).map(remember);
  if (!multiple) {
    emit('update:modelValue', { Files: list.slice(0, 1) });
  } else if (replacing.value) {
    const index = ids.value.indexOf(replacing.value);
    const next = [...ids.value];
    next.splice(index, 1, ...list.filter((id) => !next.includes(id) || id === replacing.value));
    emit('update:modelValue', { Files: next });
  } else {
    emit('update:modelValue', { Files: [...ids.value, ...list.filter((id) => !ids.value.includes(id))] });
  }
  replacing.value = null;
  browsing.value = false;
}

function removeFile(id) {
  emit('update:modelValue', { Files: ids.value.filter((item) => item !== id) });
}

function change(id) {
  replacing.value = id;
  // Like the classic field: the folder last browsed (else the field's), with
  // the file in the panel.
  browse(lastFolder.value ?? data.folderId ?? 0, id);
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
    emit('update:modelValue', { Files: multiple ? [...ids.value, uploaded.id] : [uploaded.id] });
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
  <div v-else class="al-img uploadfield" :class="{ 'al-img--multiple': multiple }">
    <!-- First child: the actions (classic: the drop zone); items follow ("uploadfield-item"). -->
    <div v-if="!field.readOnly" class="al-img__actions uploadfield__actions">
      <!-- Wording of the classic UploadField. -->
      <button type="button" class="al-btn al-btn--small" @click="replacing = null; browse()">Choose existing</button>
      <label class="al-btn al-btn--small" :class="{ 'is-busy': busy }">{{ busy ? 'Uploading…' : 'Upload new' }}<input type="file" :accept="isImage ? 'image/*' : null" class="al-visually-hidden" @change="onUpload"></label>
    </div>
    <div v-for="id in ids" :key="id" class="al-img__current uploadfield-item">
      <img v-if="known[id]?.thumb" :src="known[id].thumb" alt="" class="al-img__thumb">
      <span v-else class="al-img__empty">{{ isImage ? 'Image' : 'File' }}</span>
      <div class="al-img__meta">
        <span class="uploadfield-item__title">{{ known[id]?.title || known[id]?.name || '#' + id }}</span>
        <div v-if="!field.readOnly" class="al-img__actions">
          <button type="button" class="al-btn al-btn--small uploadfield-item__view-btn" :aria-label="`View ${known[id]?.title || noun}`" @click="change(id)">View</button>
          <button type="button" class="al-btn al-btn--small al-btn--quiet uploadfield-item__remove-btn" :aria-label="`Remove ${known[id]?.title || noun}`" @click="removeFile(id)">Remove</button>
        </div>
      </div>
    </div>
    <p v-if="!ids.length" class="al-img__none al-hint">No {{ noun }}{{ multiple ? 's' : '' }} selected</p>
    <p v-if="error" class="al-message al-message--error" role="alert">{{ error }}</p>
    <Modal :open="browsing" :title="multiple && !replacing ? `Choose ${noun}s` : `Choose ${noun}`" width="1100px" @close="browsing = false">
      <FileBrowser v-if="browsing" mode="select" :start-folder="browseFolder" :start-file="browseFile" :kind="isImage ? 'image' : 'file'" :multiple="multiple && !replacing" @select="choose" />
    </Modal>
  </div>
</template>
