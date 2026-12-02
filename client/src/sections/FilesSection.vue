<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { adminLink, get, navigate, post, showToast, upload } from '../api.js';
import Modal from '../components/Modal.vue';
import FileEditor from '../components/FileEditor.vue';

/**
 * The Files section (AssetAdmin): a folder's files as a gallery or table,
 * breadcrumbs, upload by button or drag and drop, folder creation, a selection
 * with bulk actions, search, and the edit form of a file or folder beside it.
 * The path is the classic URL without "admin/":
 *   assets                     root folder
 *   assets/show/5              folder 5
 *   assets/show/5/edit/7       folder 5 with file 7 in the editor
 *
 * Class names of the classic gallery (gallery-item, bulk-actions, breadcrumb__item)
 * are kept where the upstream Behat steps look for them.
 */
const props = defineProps({ path: { type: String, required: true } });

const segment = computed(() => props.path.split('/')[0]);
const folderId = computed(() => Number(props.path.match(/\/show\/(\d+)/)?.[1] || 0));
const editId = computed(() => Number(props.path.match(/\/edit\/(\d+)/)?.[1] || 0));

const folder = ref(null);
const loading = ref(false);
const error = ref('');
const page = ref(1);
const sort = ref('title,asc');
const view = ref(readPref('view') || 'grid');
// Uploads in progress or failed (shown in front of the folder's files).
const uploads = ref([]);
let uploadSeq = 0;
const selected = ref([]);
const dragOver = ref(false);
const editor = ref(null);

function readPref(key) {
  try {
    return window.localStorage.getItem(`al-files-${key}`);
  } catch {
    return null;
  }
}
function writePref(key, value) {
  try {
    window.localStorage.setItem(`al-files-${key}`, value);
  } catch {
    // Not persisted.
  }
}

// Search: name and the advanced filters, applied to the whole library
// (or the current folder only).
const searchOpen = ref(false);
const advancedOpen = ref(false);
const search = reactive({ name: '', appCategory: '', lastEditedFrom: '', lastEditedTo: '', currentFolderOnly: false });
const applied = ref(null);
const CATEGORIES = [
  ['archive', 'Archive'],
  ['audio', 'Audio'],
  ['document', 'Document'],
  ['folder', 'Folder'],
  ['image', 'Image'],
  ['video', 'Video'],
];
const appliedTags = computed(() => {
  const tags = [];
  if (!applied.value) {
    return tags;
  }
  const { name, appCategory, lastEditedFrom, lastEditedTo, currentFolderOnly } = applied.value;
  if (name) tags.push(['name', `Name: ${name}`]);
  if (appCategory) tags.push(['appCategory', `File type: ${CATEGORIES.find(([key]) => key === appCategory)?.[1] || appCategory}`]);
  if (lastEditedFrom) tags.push(['lastEditedFrom', `From: ${lastEditedFrom}`]);
  if (lastEditedTo) tags.push(['lastEditedTo', `To: ${lastEditedTo}`]);
  if (currentFolderOnly) tags.push(['currentFolderOnly', 'Current folder only']);
  return tags;
});

const items = computed(() => folder.value?.children?.nodes || []);
const folders = computed(() => items.value.filter((item) => item.type === 'folder'));
const files = computed(() => items.value.filter((item) => item.type !== 'folder'));
const total = computed(() => folder.value?.children?.pageInfo?.totalCount || 0);
const pageCount = computed(() => Math.max(1, Math.ceil(total.value / (folder.value?.pageSize || 50))));
const crumbs = computed(() => {
  if (!folder.value) {
    return [];
  }
  const list = [{ id: 0, title: 'Files' }];
  (folder.value.ancestors || []).forEach((item) => list.push({ id: item.id, title: item.title, restricted: item.hasRestrictedAccess }));
  if (folderId.value) {
    list.push({ id: folderId.value, title: folder.value.title, restricted: folder.value.hasRestrictedAccess });
  }
  return list;
});
const selectedItems = computed(() => items.value.filter((item) => selected.value.includes(item.id)));
const hasFolderSelected = computed(() => selectedItems.value.some((item) => item.type === 'folder'));
const canPublishSelection = computed(() => !hasFolderSelected.value && selectedItems.value.some((item) => !item.published || item.modified));
const canUnpublishSelection = computed(() => !hasFolderSelected.value && selectedItems.value.some((item) => item.published));
const canDeleteSelection = computed(() => selectedItems.value.length > 0 && selectedItems.value.every((item) => item.canDelete));
const canMoveSelection = computed(() => selectedItems.value.length > 0 && selectedItems.value.every((item) => item.canEdit));
const moreOpen = ref(false);

function folderPath(id) {
  return id ? `${segment.value}/show/${id}` : segment.value;
}
function filePath(id, parent = folderId.value) {
  return `${segment.value}/show/${parent}/edit/${id}`;
}

let loadNo = 0;
async function load() {
  const no = ++loadNo;
  loading.value = true;
  error.value = '';
  const params = { page: page.value > 1 ? page.value : null, sort: sort.value };
  if (applied.value) {
    Object.entries(applied.value).forEach(([key, value]) => {
      if (value) {
        params[`filter[${key}]`] = value === true ? 1 : value;
      }
    });
  }
  try {
    const data = await get(`/assets/folder/${folderId.value}`, params);
    if (no === loadNo) {
      folder.value = data;
      // Keep only selected items that are still listed.
      selected.value = selected.value.filter((id) => data.children?.nodes?.some((item) => item.id === id));
    }
  } catch (e) {
    if (no === loadNo) {
      error.value = e.message;
    }
  } finally {
    if (no === loadNo) {
      loading.value = false;
    }
  }
}

watch(folderId, (value, old) => {
  if (value !== old) {
    page.value = 1;
    selected.value = [];
    uploads.value = [];
    // Opening a folder (also from search results) shows its content.
    applied.value = null;
  }
  load();
}, { immediate: true });

function go(path, event) {
  if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0)) {
    return;
  }
  event?.preventDefault();
  navigate(path);
}

function open(item) {
  if (item.type === 'folder') {
    navigate(folderPath(item.id));
  } else {
    navigate(filePath(item.id, item.parentId ?? folderId.value));
  }
}

function toggle(item) {
  const index = selected.value.indexOf(item.id);
  if (index >= 0) {
    selected.value.splice(index, 1);
  } else {
    selected.value.push(item.id);
  }
}

function selectAll() {
  selected.value = items.value.map((item) => item.id);
}

function clearSelection() {
  selected.value = [];
  moreOpen.value = false;
}

function setView(value) {
  view.value = value;
  writePref('view', value);
}

function setSort(value) {
  sort.value = value;
  page.value = 1;
  load();
}

function setPage(value) {
  page.value = Math.min(Math.max(1, value), pageCount.value);
  load();
}

// Search
function runSearch() {
  const values = { ...search };
  applied.value = Object.values(values).some(Boolean) ? values : null;
  page.value = 1;
  load();
}
function removeTag(key) {
  search[key] = key === 'currentFolderOnly' ? false : '';
  runSearch();
}
function closeSearch() {
  Object.assign(search, { name: '', appCategory: '', lastEditedFrom: '', lastEditedTo: '', currentFolderOnly: false });
  searchOpen.value = false;
  advancedOpen.value = false;
  const hadSearch = !!applied.value;
  applied.value = null;
  // Like the classic admin, closing the search returns to the top level.
  if (folderId.value) {
    navigate(folderPath(0));
  } else if (hadSearch) {
    load();
  }
}
async function openSearch() {
  searchOpen.value = true;
  await nextTick();
  document.getElementById('AssetSearchForm_searchbox_name')?.focus();
}

// Upload
const fileInput = ref(null);
function onPick(event) {
  uploadFiles([...(event.target.files || [])]);
  event.target.value = '';
}
function onDrop(event) {
  dragOver.value = false;
  if (event.dataTransfer?.files?.length) {
    uploadFiles([...event.dataTransfer.files]);
  }
}
function onDragOver(event) {
  if (folder.value?.canUpload && [...(event.dataTransfer?.types || [])].includes('Files')) {
    event.preventDefault();
    dragOver.value = true;
  }
}
async function uploadFiles(list) {
  const target = folderId.value;
  await Promise.all(list.map(async (file) => {
    const entry = reactive({ key: ++uploadSeq, name: file.name, error: '', done: false });
    uploads.value.push(entry);
    const formData = new FormData();
    formData.append('Upload', file);
    formData.append('ParentID', String(target));
    try {
      await upload('/assets/upload', formData);
      entry.done = true;
    } catch (e) {
      entry.error = e.message || 'Failed to upload file';
    }
  }));
  // Uploaded files are now part of the folder; failed ones stay with their error.
  uploads.value = uploads.value.filter((entry) => !entry.done);
  if (target === folderId.value) {
    await load();
  }
}
function dismissUpload(entry) {
  uploads.value = uploads.value.filter((item) => item !== entry);
}

// New folder
const creating = ref(false);
const newFolderName = ref('');
const createErrors = ref([]);
async function createFolder() {
  createErrors.value = [];
  try {
    const data = await post('/assets/create-folder', { Name: newFolderName.value, ParentID: folderId.value });
    if (data.errors) {
      createErrors.value = data.errors.map((item) => item.value);
      return;
    }
    creating.value = false;
    newFolderName.value = '';
    await load();
    // Like the classic admin: the new folder opens in the editor.
    if (data.record?.id) {
      navigate(filePath(data.record.id));
    }
  } catch (e) {
    createErrors.value = [e.message];
  }
}
async function startCreate() {
  newFolderName.value = '';
  createErrors.value = [];
  creating.value = true;
}

// Bulk actions
const confirmDelete = ref(null);
const moving = ref(false);
const moveTargets = ref([]);
const moveTarget = ref('0');
const busy = ref('');

async function bulk(action, ids, extra = {}) {
  busy.value = action;
  try {
    const data = await post('/assets/bulk', { _action: action, ids, ...extra });
    clearSelection();
    if (action === 'delete' && ids.includes(editId.value)) {
      navigate(folderPath(folderId.value), { force: true });
    }
    await load();
    editor.value?.reload();
    return data;
  } catch (e) {
    showToast(e.message, 'error');
    return null;
  } finally {
    busy.value = '';
  }
}

async function bulkPublish(action) {
  moreOpen.value = false;
  const data = await bulk(action, [...selected.value]);
  if (data) {
    showToast(data.toast, 'success');
  }
}

function askDelete(ids, title = 'Confirm deletion') {
  const list = items.value.filter((item) => ids.includes(item.id));
  confirmDelete.value = {
    ids,
    title,
    folders: list.filter((item) => item.type === 'folder').length,
    files: list.filter((item) => item.type !== 'folder').length,
  };
}
async function doDelete() {
  const { ids } = confirmDelete.value;
  confirmDelete.value = null;
  const data = await bulk('delete', ids);
  if (data) {
    showToast(data.toast, 'success');
  }
}

async function startMove() {
  moving.value = true;
  moveTarget.value = String(folderId.value);
  try {
    const exclude = selected.value;
    moveTargets.value = (await get('/assets/folders')).folders
      .filter((item) => item.canEdit && !exclude.includes(item.id));
  } catch (e) {
    showToast(e.message, 'error');
  }
}
async function doMove() {
  const target = Number(moveTarget.value);
  moving.value = false;
  const data = await bulk('move', [...selected.value], { folderID: target });
  if (data) {
    showToast(data.toast, 'success', [{ label: 'Go to folder', run: () => navigate(folderPath(target)) }]);
  }
}

// Editor events
function onEditorSaved() {
  load();
}
function onEditorDeleted() {
  navigate(folderPath(folderId.value), { force: true });
  load();
}
function closeEditor() {
  navigate(folderPath(folderId.value));
}
function onEditorDelete(record) {
  askDelete([record.id]);
  // The record might not be on this page of the list.
  if (!items.value.some((item) => item.id === record.id)) {
    confirmDelete.value.files = record.type === 'folder' ? 0 : 1;
    confirmDelete.value.folders = record.type === 'folder' ? 1 : 0;
  }
}

const dirty = computed(() => !!editor.value?.dirty);
defineExpose({ dirty });

function sizeLabel(bytes) {
  if (!bytes) return '';
  const units = ['B', 'KB', 'MB', 'GB'];
  let size = bytes;
  let unit = 0;
  while (size >= 1024 && unit < units.length - 1) {
    size /= 1024;
    unit++;
  }
  return `${size.toFixed(unit ? 1 : 0)} ${units[unit]}`;
}
function dateLabel(value) {
  if (!value) return '';
  const date = new Date(value.replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}
function statusOf(item) {
  if (item.type === 'folder') return null;
  if (item.draft) return { key: 'draft', title: 'Draft' };
  if (item.modified) return { key: 'modified', title: 'Modified' };
  return null;
}
</script>

<template>
  <section class="al-files" :class="{ 'has-editor': !!editId }" :aria-busy="loading">
    <div class="al-files__main">
      <header class="al-editor__header al-files__header">
        <!-- "breadcrumb__item(-title)": classes of the classic breadcrumbs (Behat). -->
        <nav class="al-breadcrumbs breadcrumbs-wrapper" aria-label="Breadcrumbs">
          <ol>
            <li v-for="(crumb, index) in crumbs.slice(0, -1)" :key="crumb.id" class="breadcrumb__item">
              <a class="breadcrumb__item-title" :href="adminLink(folderPath(crumb.id))" @click="go(folderPath(crumb.id), $event)">{{ crumb.title }}<span v-if="crumb.restricted" class="al-files__restricted font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden"> (restricted access)</span></span></a>
            </li>
          </ol>
        </nav>
        <div class="al-editor__title">
          <button v-if="folderId" type="button" class="al-btn al-btn--small gallery__back" aria-label="Navigate up a level" title="Navigate up a level" @click="navigate(folderPath(folder?.parentId || 0))">←</button>
          <!-- The current folder ends the breadcrumbs ("breadcrumb__item-title", classic class). -->
          <h1 class="breadcrumb__item-title">{{ crumbs.length ? crumbs[crumbs.length - 1].title : 'Files' }}<span v-if="folder?.hasRestrictedAccess" class="al-files__restricted font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden"> (restricted access)</span></span></h1>
        </div>
        <div class="al-files__toolbar" role="toolbar" aria-label="Files">
          <button v-if="folder?.canCreate" type="button" class="al-btn" @click="startCreate">
            <span class="al-btn__icon font-icon-folder-add" aria-hidden="true"></span>Add new folder
          </button>
          <label v-if="folder?.canUpload" class="al-btn al-btn--primary al-files__upload">
            <span class="al-btn__icon font-icon-upload" aria-hidden="true"></span>Upload
            <!-- "dz-hidden-input dz-input-gallery-container": the classic dropzone input (Behat attaches files to it). -->
            <input ref="fileInput" type="file" multiple class="al-visually-hidden dz-hidden-input dz-input-gallery-container" @change="onPick">
          </label>
          <span class="al-spacer"></span>
          <button v-if="!searchOpen" type="button" class="al-btn" aria-label="Show search" title="Show search" @click="openSearch">
            <span class="al-btn__icon font-icon-search" aria-hidden="true"></span>Search
          </button>
          <label class="al-files__sort gallery__sort">
            <span class="al-visually-hidden">Sort by</span>
            <select class="al-input" :value="sort" @change="setSort($event.target.value)">
              <option value="title,asc">Title A–Z</option>
              <option value="title,desc">Title Z–A</option>
              <option value="lastEdited,desc">Newest first</option>
              <option value="lastEdited,asc">Oldest first</option>
            </select>
          </label>
          <div class="al-segments al-segments--small" role="group" aria-label="View">
            <button type="button" title="Show as tiles" :aria-pressed="view === 'grid'" :class="{ 'is-active': view === 'grid' }" @click="setView('grid')">Tiles</button>
            <button type="button" title="Show as table" :aria-pressed="view === 'table'" :class="{ 'is-active': view === 'table' }" @click="setView('table')">Table</button>
          </div>
        </div>

        <!-- "AssetSearchForm_searchbox", "SearchBox__name", ".search-form": the classic search (Behat). -->
        <form v-if="searchOpen" id="AssetSearchForm_searchbox" class="al-files__search" role="search" @submit.prevent="runSearch">
          <div class="al-files__search-row">
            <label class="al-visually-hidden" for="AssetSearchForm_searchbox_name">Search files</label>
            <input id="AssetSearchForm_searchbox_name" v-model="search.name" name="SearchBox__name" class="al-input" type="search" @keydown.enter.prevent="runSearch" placeholder="Search files and folders">
            <button type="button" class="al-btn" :aria-expanded="advancedOpen" aria-controls="al-files-advanced" @click="advancedOpen = !advancedOpen">Advanced</button>
            <button type="submit" class="al-btn al-btn--primary">Search</button>
            <button type="button" class="al-btn al-btn--quiet" title="Close search" @click="closeSearch">Close</button>
          </div>
          <div v-show="advancedOpen" id="al-files-advanced" class="al-files__advanced search-form">
            <label class="al-field">
              <span class="al-label">File type</span>
              <select v-model="search.appCategory" class="al-input" name="appCategory">
                <option value="">Any</option>
                <option v-for="[key, label] in CATEGORIES" :key="key" :value="key">{{ label }}</option>
              </select>
            </label>
            <label class="al-field">
              <span class="al-label">Last edited from</span>
              <input v-model="search.lastEditedFrom" class="al-input" type="date" name="lastEditedFrom">
            </label>
            <label class="al-field">
              <span class="al-label">Last edited to</span>
              <input v-model="search.lastEditedTo" class="al-input" type="date" name="lastEditedTo">
            </label>
            <label class="al-check">
              <input v-model="search.currentFolderOnly" type="checkbox" name="currentFolderOnly">
              Limit to current folder and its sub-folders?
            </label>
          </div>
        </form>
        <ul v-if="appliedTags.length" class="al-files__tags" aria-label="Search filters">
          <li v-for="[key, label] in appliedTags" :key="key" class="al-chip">
            {{ label }}
            <button type="button" :aria-label="`Remove filter ${label}`" @click="removeTag(key)">×</button>
          </li>
        </ul>
      </header>

      <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>

      <!-- Selection toolbar ("bulk-actions…": classic class names, Behat). -->
      <div v-if="selected.length" class="al-files__bulk bulk-actions" role="toolbar" aria-label="Selected items">
        <button type="button" class="al-btn al-btn--small bulk-actions-counter" title="Clear selection" @click="clearSelection">
          {{ selected.length }} selected <span aria-hidden="true">×</span>
        </button>
        <button v-if="selected.length < items.length" type="button" class="al-btn al-btn--small al-btn--quiet bulk-actions-select-all" @click="selectAll">Select all</button>
        <span class="al-files__bulk-sep" aria-hidden="true"></span>
        <button v-if="selected.length === 1" type="button" class="al-btn al-btn--small bulk-actions__action" value="edit" @click="open(selectedItems[0]?.type === 'folder' ? { ...selectedItems[0], type: 'file' } : selectedItems[0])">Edit</button>
        <button v-if="canMoveSelection" type="button" class="al-btn al-btn--small bulk-actions__action" value="move" @click="startMove">Move</button>
        <button v-if="canDeleteSelection" type="button" class="al-btn al-btn--small al-btn--danger bulk-actions__action" value="delete" :disabled="!!busy" @click="askDelete([...selected])">Delete</button>
        <div v-if="canPublishSelection || canUnpublishSelection" class="al-actions__group">
          <button type="button" class="al-btn al-btn--small" aria-haspopup="true" :aria-expanded="moreOpen" @click="moreOpen = !moreOpen">View actions</button>
          <ul v-if="moreOpen" class="al-actions__menu">
            <li v-if="canPublishSelection"><button type="button" class="al-actions__menuitem bulk-actions__action" value="publish" :disabled="!!busy" @click="bulkPublish('publish')">Publish</button></li>
            <li v-if="canUnpublishSelection"><button type="button" class="al-actions__menuitem bulk-actions__action" value="unpublish" :disabled="!!busy" @click="bulkPublish('unpublish')">Unpublish</button></li>
          </ul>
        </div>
      </div>

      <div
        class="al-files__drop gallery-container"
        :class="{ 'is-dragover': dragOver }"
        @dragover="onDragOver"
        @dragleave.self="dragOver = false"
        @drop.prevent="onDrop"
      >
        <p v-if="dragOver" class="al-files__drop-hint" aria-hidden="true">Drop files here to upload</p>
        <p v-if="loading && !folder" class="al-empty">Loading…</p>
        <p v-else-if="folder && !items.length && !uploads.length" class="al-empty">No items found</p>

        <!-- Tiles -->
        <div v-if="view === 'grid'" class="al-files__grid gallery__main gallery__main-view--tile">
          <div v-if="folders.length" class="al-files__tiles gallery__folders">
            <div
              v-for="item in folders"
              :key="item.id"
              class="gallery-item gallery-item--folder"
              :class="{ 'is-selected': selected.includes(item.id) }"
            >
              <input :id="`item-${item.id}`" type="checkbox" class="gallery-item__checkbox" :checked="selected.includes(item.id)" @change="toggle(item)">
              <label :for="`item-${item.id}`" class="gallery-item__checkbox-label"><span class="al-visually-hidden">Select {{ item.title }}</span></label>
              <button type="button" class="gallery-item__open" :aria-labelledby="`item-title-${item.id}`" @click="open(item)">
                <span class="gallery-item__thumb gallery-item__thumb--folder" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" fill="currentColor"><path d="M10 4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h6z"/></svg></span>
              </button>
              <div :id="`item-title-${item.id}`" class="gallery-item__title" @click="open(item)">{{ item.title }}</div>
              <span v-if="item.hasRestrictedAccess" class="gallery-item__restricted font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden">Restricted access</span></span>
            </div>
          </div>
          <div v-if="files.length || uploads.length" class="al-files__tiles gallery__files">
            <div v-for="entry in uploads" :key="'u' + entry.key" class="gallery-item gallery-item--upload" :class="{ 'gallery-item--error': entry.error }">
              <span class="gallery-item__thumb" aria-hidden="true"></span>
              <div class="gallery-item__title">{{ entry.name }}</div>
              <p v-if="entry.error" class="gallery-item__error" role="alert">{{ entry.error }}</p>
              <p v-else class="gallery-item__progress" role="status">Uploading…</p>
              <button v-if="entry.error" type="button" class="al-btn al-btn--small al-btn--quiet" @click="dismissUpload(entry)">Remove</button>
            </div>
            <div
              v-for="item in files"
              :key="item.id"
              class="gallery-item"
              :class="{ 'is-selected': selected.includes(item.id), 'is-current': item.id === editId, 'gallery-item--error': !item.exists }"
            >
              <input :id="`item-${item.id}`" type="checkbox" class="gallery-item__checkbox" :checked="selected.includes(item.id)" @change="toggle(item)">
              <label :for="`item-${item.id}`" class="gallery-item__checkbox-label"><span class="al-visually-hidden">Select {{ item.title }}</span></label>
              <button type="button" class="gallery-item__open" :aria-labelledby="`item-title-${item.id}`" :aria-current="item.id === editId ? 'true' : null" @click="open(item)">
                <img v-if="item.thumbnail" class="gallery-item__thumb" :src="item.thumbnail" alt="" loading="lazy">
                <span v-else class="gallery-item__thumb gallery-item__thumb--file" aria-hidden="true">{{ (item.extension || '').toUpperCase() }}</span>
                <span v-if="statusOf(item)" class="gallery-item__status file-status-icon" :class="`file-status-icon--${statusOf(item).key}`">{{ statusOf(item).title }}</span>
              </button>
              <span v-if="item.hasRestrictedAccess" class="gallery-item__restricted font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden">Restricted access</span></span>
              <div :id="`item-title-${item.id}`" class="gallery-item__title" @click="open(item)">{{ item.title }}</div>
            </div>
          </div>
        </div>

        <!-- List -->
        <table v-else-if="items.length || uploads.length" class="al-files__table gallery__table">
          <thead>
            <tr>
              <th scope="col" class="al-files__col-select"><span class="al-visually-hidden">Select</span></th>
              <th scope="col"><span class="al-visually-hidden">Preview</span></th>
              <th scope="col">Title</th>
              <th scope="col">Last edited</th>
              <th scope="col">Size</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="entry in uploads" :key="'u' + entry.key" class="gallery__table-row" :class="{ 'gallery__table-row--error': entry.error }">
              <td></td>
              <td><span class="gallery__table-image" :class="{ 'gallery__table-image--error': entry.error }"></span></td>
              <td><div><span>{{ entry.name }}</span></div><p v-if="entry.error" role="alert" class="gallery-item__error">{{ entry.error }}</p></td>
              <td colspan="2"><button v-if="entry.error" type="button" class="al-btn al-btn--small al-btn--quiet" @click="dismissUpload(entry)">Remove</button><span v-else role="status">Uploading…</span></td>
            </tr>
            <tr v-for="item in items" :key="item.id" class="gallery__table-row" :class="{ 'is-selected': selected.includes(item.id), 'is-current': item.id === editId }">
              <td class="al-files__col-select gallery__table-column--select">
                <input :id="`row-${item.id}`" type="checkbox" :checked="selected.includes(item.id)" :aria-label="`Select ${item.title}`" @change="toggle(item)">
              </td>
              <td class="gallery__table-column--image">
                <img v-if="item.smallThumbnail || item.thumbnail" class="gallery__table-image" :src="item.smallThumbnail || item.thumbnail" alt="" loading="lazy">
                <span v-else class="gallery__table-image" aria-hidden="true"><svg v-if="item.type === 'folder'" viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M10 4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h6z"/></svg><template v-else>{{ (item.extension || '').toUpperCase() }}</template></span>
              </td>
              <td class="gallery__table-column--title">
                <div><a :href="adminLink(item.type === 'folder' ? folderPath(item.id) : filePath(item.id))" @click="go(item.type === 'folder' ? folderPath(item.id) : filePath(item.id), $event)"><span>{{ item.title }}</span></a></div>
                <span v-if="statusOf(item)" class="al-badge" :class="`al-badge--${statusOf(item).key}`">{{ statusOf(item).title }}</span>
              </td>
              <td>{{ dateLabel(item.lastEdited) }}</td>
              <td>{{ item.type === 'folder' ? '' : sizeLabel(item.size) }}</td>
            </tr>
          </tbody>
        </table>

        <!-- "paginator-prev/-page/-next": classes of the classic pager (Behat). -->
        <nav v-if="pageCount > 1" class="al-files__pager" aria-label="Pages">
          <span class="paginator-prev"><button v-if="page > 1" type="button" class="al-btn al-btn--small" @click="setPage(page - 1)">Previous</button></span>
          <label class="paginator-page">
            <span>Page</span>
            <select class="al-input" :value="page" @change="setPage(Number($event.target.value))">
              <option v-for="n in pageCount" :key="n" :value="n">{{ n }}</option>
            </select>
            <span>of {{ pageCount }}</span>
          </label>
          <span class="paginator-next"><button v-if="page < pageCount" type="button" class="al-btn al-btn--small" @click="setPage(page + 1)">Next</button></span>
        </nav>
      </div>
    </div>

    <FileEditor
      v-if="editId"
      ref="editor"
      :id="editId"
      @close="closeEditor"
      @saved="onEditorSaved"
      @deleted="onEditorDeleted"
      @delete="onEditorDelete"
    />

    <Modal :open="creating" title="Add new folder" @close="creating = false">
      <form id="Form_folderCreateForm" class="al-form" novalidate @submit.prevent="createFolder">
        <p v-for="message in createErrors" :key="message" class="al-alert al-alert--error" role="alert">{{ message }}</p>
        <div class="al-field">
          <label class="al-label" for="Form_folderCreateForm_Name">Name</label>
          <input id="Form_folderCreateForm_Name" v-model="newFolderName" name="Name" class="al-input" type="text" required>
        </div>
        <div class="al-modal__actions">
          <button type="submit" class="al-btn al-btn--primary" :disabled="!newFolderName.trim()">Create</button>
        </div>
      </form>
    </Modal>

    <Modal :open="!!confirmDelete" :title="confirmDelete?.title || ''" @close="confirmDelete = null">
      <template v-if="confirmDelete">
        <p>You're about to delete {{ confirmDelete.files + confirmDelete.folders }} folder(s)/file(s){{ confirmDelete.folders ? ', including everything inside the folders' : '' }}.</p>
        <p>Ensure files are removed from content areas prior to deleting them, otherwise they will appear as broken links.</p>
      </template>
      <template #actions>
        <button type="button" class="al-btn al-btn--danger" @click="doDelete">Delete</button>
        <button type="button" class="al-btn" @click="confirmDelete = null">Cancel</button>
      </template>
    </Modal>

    <Modal :open="moving" :title="`Move ${selected.length} item(s) to...`" @close="moving = false">
      <form id="Form_moveForm" class="al-form" novalidate @submit.prevent="doMove">
        <div id="Form_moveForm_FolderID_Holder" class="al-field">
          <label class="al-label" for="Form_moveForm_FolderID">Folder</label>
          <select id="Form_moveForm_FolderID" v-model="moveTarget" name="FolderID" class="al-input">
            <option value="0">(Top level)</option>
            <option v-for="item in moveTargets" :key="item.id" :value="String(item.id)">{{ item.path }}</option>
          </select>
        </div>
        <div class="al-modal__actions">
          <button id="Form_moveForm_action_move" type="submit" class="al-btn al-btn--primary" :disabled="Number(moveTarget) === folderId">Move</button>
        </div>
      </form>
    </Modal>
  </section>
</template>
