<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { adminLink, get, navigate, post, readPref, showToast, upload, writePref } from '../api.js';
import Modal from '../components/Modal.vue';
import FileEditor from '../components/FileEditor.vue';
import FileSelectPanel from '../components/FileSelectPanel.vue';
import FolderTree from '../components/FolderTree.vue';
import { icon } from '../icons.js';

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
const props = defineProps({
  path: { type: String, default: 'assets' },
  // "admin": the Files section (URL routing); "select": a file picker (e.g. for
  // an upload field in a modal) that navigates internally and emits "select".
  mode: { type: String, default: 'admin' },
  startFolder: { type: Number, default: 0 },
  // Picker: a file to show in the panel right away.
  startFile: { type: Number, default: 0 },
  // Picker: "image" only lists images (and folders).
  kind: { type: String, default: 'file' },
  // Picker: several files can be checked and inserted at once.
  multiple: { type: Boolean, default: false },
});
const emit = defineEmits(['select']);
const isSelect = props.mode === 'select';
const localPath = ref(props.startFile
  ? `assets/show/${props.startFolder}/edit/${props.startFile}`
  : (props.startFolder ? `assets/show/${props.startFolder}` : 'assets'));
const currentPath = computed(() => (isSelect ? localPath.value : props.path));

const segment = computed(() => currentPath.value.split('/')[0]);
const folderId = computed(() => Number(currentPath.value.match(/\/show\/(\d+)/)?.[1] || 0));
const editId = computed(() => Number(currentPath.value.match(/\/edit\/(\d+)/)?.[1] || 0));

/** Navigation: the shell's (URL) in the section, internal in the picker. */
function goTo(path, options = {}) {
  if (isSelect) {
    localPath.value = path;
  } else {
    navigate(path, options);
  }
}

// Folder tree beside the gallery (not in the picker); it can be collapsed (remembered).
const folderTree = ref(null);
const treeOpen = ref(readPref('folderTree', 'open') !== 'closed');
function toggleTree() {
  treeOpen.value = !treeOpen.value;
  writePref('folderTree', treeOpen.value ? 'open' : 'closed');
}

const folder = ref(null);
const loading = ref(false);
const error = ref('');
const page = ref(1);
const sort = ref('title,asc');
// Tiles or table; in the URL (?view=table) like in the classic admin.
const view = ref(!isSelectMode() && new URLSearchParams(window.location.search).get('view') === 'table' ? 'table' : 'grid');
function isSelectMode() {
  return props.mode === 'select';
}
// Uploads in progress or failed (shown in front of the folder's files).
const uploads = ref([]);
let uploadSeq = 0;
const selected = ref([]);
const dragOver = ref(false);
const editor = ref(null);
// Roving tab stop of the gallery (see the keyboard model below).
const galleryEl = ref(null);
const activeKey = ref(null);
const activeCol = ref(null);


// Search: name and the advanced filters, applied to the whole library
// (or the current folder only).
const searchOpen = ref(false);
const advancedOpen = ref(false);
const search = reactive({ name: '', appCategory: '', lastEditedFrom: '', lastEditedTo: '', currentFolderOnly: false });
const applied = ref(null);
// Keys of AssetAdminOpen's appCategory filter (File.app_categories, upper case).
const CATEGORIES = [
  ['ARCHIVE', 'Archive'],
  ['AUDIO', 'Audio'],
  ['DOCUMENT', 'Document'],
  ['IMAGE', 'Image'],
  ['VIDEO', 'Video'],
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

// Files uploaded here stay in front (as in the classic gallery) while the
// reloaded page doesn't list them, e.g. when they sort onto another page; a
// listed upload takes its sorted place. Reset when the folder, page or sort
// order changes.
const recent = ref([]);
const pinned = computed(() => {
  const nodes = folder.value?.children?.nodes || [];
  const listed = new Set(nodes.map((item) => item.id));
  return recent.value.filter((item) => !listed.has(item.id));
});
const items = computed(() => {
  const nodes = folder.value?.children?.nodes || [];
  return [
    ...nodes.filter((item) => item.type === 'folder'),
    ...pinned.value,
    ...nodes.filter((item) => item.type !== 'folder'),
  ];
});
/** Picker: files the field accepts (an image field only images). */
function selectable(item) {
  return item.type !== 'folder' && (props.kind !== 'image' || item.category === 'image');
}
const folders = computed(() => items.value.filter((item) => item.type === 'folder'));
const files = computed(() => items.value.filter((item) => item.type !== 'folder'));
/**
 * Files in display order, as in the classic gallery: new uploads not listed on
 * this page first, then uploads in progress or failed, then the listed files.
 */
const fileEntries = computed(() => {
  const pinnedIds = new Set(pinned.value.map((item) => item.id));
  return [
    ...pinned.value.map((item) => ({ key: `i${item.id}`, item })),
    ...uploads.value.map((upload) => ({ key: `u${upload.key}`, upload })),
    ...files.value.filter((item) => !pinnedIds.has(item.id)).map((item) => ({ key: `i${item.id}`, item })),
  ];
});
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
watch(() => selected.value.length, () => { moreOpen.value = false; });

function folderPath(id) {
  return id ? `${segment.value}/show/${id}` : segment.value;
}
/** A folder, keeping the file that is open in the editor (as the classic admin does). */
function browsePath(id) {
  return editId.value ? `${segment.value}/show/${id}/edit/${editId.value}` : folderPath(id);
}
function filePath(id, parent = folderId.value) {
  return `${segment.value}/show/${parent}/edit/${id}`;
}

let loadNo = 0;

/**
 * The listing has thumbnails only where they exist already (images uploaded
 * elsewhere have none); generate the missing ones in batches, page by page.
 */
async function fillThumbnails(no) {
  const missing = (folder.value?.children?.nodes || []).filter((item) => item.category === 'image' && !item.thumbnail && item.exists !== false);
  for (let i = 0; i < missing.length && no === loadNo; i += 10) {
    const batch = missing.slice(i, i + 10);
    try {
      const { thumbnails } = await get('/assets/thumbnails', { ids: batch.map((item) => item.id).join(',') });
      if (no !== loadNo) {
        return;
      }
      for (const item of folder.value.children.nodes) {
        const found = thumbnails?.[item.id];
        if (found) {
          item.thumbnail = found.thumbnail || item.thumbnail;
          item.smallThumbnail = found.smallThumbnail || item.smallThumbnail;
        }
      }
    } catch (e) {
      return;
    }
  }
}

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
      fillThumbnails(no);
      // The folder tree follows new, renamed, moved or deleted subfolders.
      if (!applied.value && page.value === 1) {
        folderTree.value?.sync(folderId.value, (data.children?.nodes || []).filter((item) => item.type === 'folder'));
      }
      if (focusGalleryAfterLoad) {
        focusGalleryAfterLoad = false;
        nextTick(focusContainer);
      }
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
    recent.value = [];
    // Opening a folder (also from search results) shows its content.
    applied.value = null;
    resetRoving();
  }
  load();
}, { immediate: true });

function go(path, event) {
  if (!isSelect && event && (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0)) {
    return;
  }
  event?.preventDefault();
  goTo(path);
}

function open(item) {
  if (isSelect && item.type !== 'folder' && !selectable(item)) {
    return;
  }
  if (item.type === 'folder') {
    goTo(browsePath(item.id));
  } else {
    goTo(filePath(item.id, item.parentId ?? folderId.value));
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
  const hadFocus = ['button-view-table', 'button-view-tile'].includes(document.activeElement?.id);
  view.value = value;
  resetRoving();
  // The toggle is replaced by its counterpart: keep the focus on it.
  if (hadFocus) {
    nextTick(() => document.getElementById(value === 'table' ? 'button-view-tile' : 'button-view-table')?.focus());
  }
  if (!isSelect) {
    const url = new URL(window.location.href);
    if (value === 'table') {
      url.searchParams.set('view', 'table');
    } else {
      url.searchParams.delete('view');
    }
    window.history.replaceState(window.history.state, '', url);
  }
}

function sortBy(field) {
  const [current, direction] = sort.value.split(',');
  setSort(`${field},${current === field && direction === 'asc' ? 'desc' : 'asc'}`);
}
function sortState(field) {
  const [current, direction] = sort.value.split(',');
  if (current !== field) {
    return 'none';
  }
  return direction === 'asc' ? 'ascending' : 'descending';
}

function setSort(value) {
  recent.value = [];
  sort.value = value;
  page.value = 1;
  load();
}

async function setPage(value) {
  page.value = Math.min(Math.max(1, value), pageCount.value);
  recent.value = [];
  resetRoving();
  await load();
  // Like the classic gallery: focus moves to the new page's content (the
  // first tile, or the table as a whole).
  await nextTick();
  if (view.value === 'grid') {
    const first = navKeys.value[0];
    if (first) {
      focusKey(first);
    }
  } else {
    galleryEl.value?.focus();
  }
}

// Search
function runSearch() {
  advancedOpen.value = false;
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
    goTo(folderPath(0));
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
      const data = await upload('/assets/upload', formData);
      entry.done = true;
      entry.fileId = data.file?.id || null;
      entry.file = data.file || null;
    } catch (e) {
      entry.error = e.message || 'Failed to upload file';
    }
  }));
  // Uploaded files are now part of the folder; failed ones stay with their error.
  const finished = uploads.value.filter((entry) => entry.done);
  const failed = uploads.value.filter((entry) => entry.error);
  uploads.value = uploads.value.filter((entry) => !entry.done);
  if (target === folderId.value) {
    recent.value = [...finished.map((entry) => entry.file).filter(Boolean).reverse(), ...recent.value];
    await load();
    const last = finished.at(-1);
    // In the table, a single upload opens in the editor; otherwise focus
    // follows the new file (or the failed upload) in the gallery.
    if (view.value === 'table' && list.length === 1 && last?.fileId) {
      goTo(filePath(last.fileId));
    } else if (last?.fileId && items.value.some((item) => item.id === last.fileId)) {
      focusKey(`i${last.fileId}`);
    } else if (failed.length) {
      focusKey(uploadKey(failed.at(-1)));
    }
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
    // Like the classic admin: the new folder opens in the editor. It becomes
    // the gallery's tab stop, without moving focus there.
    if (data.record?.id) {
      activeKey.value = `i${data.record.id}`;
      goTo(filePath(data.record.id));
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
    if (action === 'delete' || action === 'move') {
      recent.value = recent.value.filter((item) => !ids.includes(item.id));
    }
    if (action === 'delete' && ids.includes(editId.value)) {
      goTo(folderPath(folderId.value), { force: true });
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
    showToast(data.toast, 'success', [{ label: 'Go to folder', run: () => goTo(folderPath(target)) }]);
  }
}

// Picker: insert the checked files (and the one shown in the panel).
const pickerSelection = computed(() => items.value.filter((item) => selected.value.includes(item.id) && selectable(item)));
function insertSelection(record = null) {
  // From the selection toolbar: the file open in the panel comes first.
  if (!record && editId.value) {
    record = items.value.find((item) => item.id === editId.value && selectable(item)) || null;
  }
  const list = [...(record ? [record] : []), ...pickerSelection.value.filter((item) => item.id !== record?.id)];
  emit('select', props.multiple ? list : list[0]);
}

// Editor events
function onEditorSaved(record) {
  // Moved to another folder (Location): the gallery follows the file.
  if (record && record.parentId !== undefined && Number(record.parentId) !== folderId.value) {
    goTo(filePath(record.id, Number(record.parentId)), { force: true });
    return;
  }
  load();
}
function onEditorDeleted() {
  goTo(folderPath(folderId.value), { force: true });
  load();
}
function closeEditor() {
  const key = `i${editId.value}`;
  goTo(folderPath(folderId.value), { focus: false });
  // Back to the item the editor was opened from.
  nextTick(() => {
    if (navKeys.value.includes(key)) {
      focusKey(key);
    }
  });
}
function onEditorDelete(record) {
  askDelete([record.id]);
  // The record might not be on this page of the list.
  if (!items.value.some((item) => item.id === record.id)) {
    confirmDelete.value.files = record.type === 'folder' ? 0 : 1;
    confirmDelete.value.folders = record.type === 'folder' ? 1 : 0;
  }
}

// Drag and drop onto a folder (or the back button) moves the dragged item, or
// the whole selection when the dragged item is part of it. Pointer events, so
// it works with mouse, pen and touch; "Move" in the selection toolbar is the
// keyboard way.
const drag = reactive({ active: false, ids: [], x: 0, y: 0, target: null, label: '' });
let dragStart = null;
let suppressClick = false;

function onItemPointerdown(event, item) {
  if (isSelect || event.button !== 0 || !item.canEdit || event.target.closest('.gallery-item__checkbox-label')) {
    return;
  }
  dragStart = { item, x: event.clientX, y: event.clientY };
  window.addEventListener('pointermove', onDragMove);
  window.addEventListener('pointerup', onDragEnd, { once: true });
}
function dropTargetAt(x, y) {
  const el = document.elementFromPoint(x, y)?.closest('[data-drop-folder]');
  if (!el) {
    return null;
  }
  const id = Number(el.dataset.dropFolder);
  return drag.ids.includes(id) || id === folderId.value ? null : id;
}
function onDragMove(event) {
  if (!dragStart) {
    return;
  }
  if (!drag.active) {
    if (Math.hypot(event.clientX - dragStart.x, event.clientY - dragStart.y) < 6) {
      return;
    }
    const { item } = dragStart;
    // The dragged item takes the selection with it.
    drag.ids = [...new Set([...selected.value, item.id])];
    drag.label = drag.ids.length > 1 ? `${drag.ids.length} items` : item.title;
    drag.active = true;
  }
  drag.x = event.clientX;
  drag.y = event.clientY;
  drag.target = dropTargetAt(event.clientX, event.clientY);
}
async function onDragEnd(event) {
  window.removeEventListener('pointermove', onDragMove);
  const wasActive = drag.active;
  const target = wasActive ? dropTargetAt(event.clientX, event.clientY) : null;
  const ids = drag.ids;
  dragStart = null;
  drag.active = false;
  drag.target = null;
  if (!wasActive) {
    return;
  }
  // The click that ends a drag does not open the item.
  suppressClick = true;
  setTimeout(() => { suppressClick = false; }, 0);
  if (target !== null) {
    const data = await bulk('move', ids, { folderID: target });
    if (data) {
      showToast(data.toast, 'success', [{ label: 'Go to folder', run: () => goTo(folderPath(target)) }]);
    }
  }
}
function onItemClick(item) {
  if (!suppressClick) {
    open(item);
  }
}

// Rubber band selection: dragging on free space of the tile view selects the
// tiles the frame touches (with Ctrl, Cmd or Shift added to the selection).
// Pointer only; the keyboard selects with Space.
const band = reactive({ active: false, left: 0, top: 0, width: 0, height: 0 });
let bandStart = null;

function onBandPointerdown(event) {
  if (view.value !== 'grid' || event.button !== 0 || (isSelect && !props.multiple)
    || event.target.closest('.gallery-item, button, a, input, select, textarea, label, form')) {
    return;
  }
  const additive = event.ctrlKey || event.metaKey || event.shiftKey;
  bandStart = { x: event.clientX, y: event.clientY, base: additive ? [...selected.value] : [], box: event.currentTarget };
  event.preventDefault();
  window.addEventListener('pointermove', onBandMove);
  window.addEventListener('pointerup', onBandEnd, { once: true });
}
function onBandMove(event) {
  if (!bandStart) {
    return;
  }
  const { x, y, base, box } = bandStart;
  if (!band.active && Math.hypot(event.clientX - x, event.clientY - y) < 5) {
    return;
  }
  band.active = true;
  const frame = {
    left: Math.min(x, event.clientX),
    right: Math.max(x, event.clientX),
    top: Math.min(y, event.clientY),
    bottom: Math.max(y, event.clientY),
  };
  const origin = box.getBoundingClientRect();
  Object.assign(band, { left: frame.left - origin.left, top: frame.top - origin.top, width: frame.right - frame.left, height: frame.bottom - frame.top });
  const hits = items.value.filter((item) => {
    if (isSelect && !selectable(item)) {
      return false;
    }
    const rect = elFor(keyOf(item))?.getBoundingClientRect();
    return rect && rect.left < frame.right && rect.right > frame.left && rect.top < frame.bottom && rect.bottom > frame.top;
  }).map((item) => item.id);
  selected.value = [...new Set([...base, ...hits])];
}
function onBandEnd() {
  window.removeEventListener('pointermove', onBandMove);
  bandStart = null;
  band.active = false;
}
onBeforeUnmount(() => {
  window.removeEventListener('pointermove', onBandMove);
  window.removeEventListener('pointerup', onBandEnd);
});

// Keyboard model of the gallery: one tab stop (roving tabindex), arrow keys
// move by the visual layout, Home/End within the row, Ctrl+Home/End to the
// first/last item, Enter opens, Space selects. In the table, Left/Right also
// move through the cells of a row (Title, Status, Size, Modified).
const TABLE_COLS = ['title', 'status', 'size', 'modified'];
const keyOf = (item) => `i${item.id}`;
const uploadKey = (entry) => `u${entry.key}`;
const navKeys = computed(() => [...folders.value.map(keyOf), ...fileEntries.value.map((entry) => entry.key)]);
const tabKey = computed(() => (navKeys.value.includes(activeKey.value) ? activeKey.value : navKeys.value[0]));

function itemTabindex(key) {
  return key === tabKey.value && !activeCol.value ? 0 : -1;
}
function cellTabindex(key, col) {
  return key === tabKey.value && activeCol.value === col ? 0 : -1;
}
function elFor(key) {
  return galleryEl.value?.querySelector(`[data-key="${key}"]`) || null;
}
function focusKey(key, col = null) {
  activeKey.value = key;
  activeCol.value = col;
  nextTick(() => {
    const el = elFor(key);
    (col ? el?.querySelector(`[data-col="${col}"]`) : el)?.focus();
  });
}
function resetRoving() {
  activeKey.value = null;
  activeCol.value = null;
}

/** Items grouped into visual rows (by their top edge), left to right. */
function visualRows() {
  const boxes = navKeys.value.map((key) => {
    const rect = elFor(key)?.getBoundingClientRect();
    return rect ? { key, top: rect.top, left: rect.left } : null;
  }).filter(Boolean).sort((a, b) => a.top - b.top || a.left - b.left);
  const rows = [];
  boxes.forEach((box) => {
    const row = rows[rows.length - 1];
    if (row && Math.abs(row[0].top - box.top) < 4) {
      row.push(box);
    } else {
      rows.push([box]);
    }
  });
  return rows;
}
function vertical(key, direction) {
  const rows = visualRows();
  const index = rows.findIndex((row) => row.some((box) => box.key === key));
  const target = rows[index + direction];
  if (!target) {
    return null;
  }
  const me = rows[index].find((box) => box.key === key);
  // The same column, or the row's last item when it has none there.
  return (target.find((box) => Math.abs(box.left - me.left) < 4) || target[target.length - 1]).key;
}
function rowKeys(key) {
  return (visualRows().find((row) => row.some((box) => box.key === key)) || []).map((box) => box.key);
}

function entryFor(key) {
  return key.startsWith('u') ? uploads.value.find((entry) => uploadKey(entry) === key) : null;
}
function itemFor(key) {
  return key.startsWith('i') ? items.value.find((item) => keyOf(item) === key) : null;
}
function activate(key) {
  const entry = entryFor(key);
  if (entry) {
    if (entry.error) {
      // A failed upload goes away; focus moves to what takes its place.
      const index = navKeys.value.indexOf(key);
      dismissUpload(entry);
      nextTick(() => {
        const next = navKeys.value[Math.min(index, navKeys.value.length - 1)];
        if (next) {
          focusKey(next);
        } else {
          focusContainer();
        }
      });
    }
    return;
  }
  const item = itemFor(key);
  if (item?.type === 'folder') {
    // Into a folder: focus goes to its content (as in the classic gallery).
    focusGalleryAfterLoad = true;
    goTo(browsePath(item.id), { focus: false });
  } else if (item) {
    open(item);
  }
}
let focusGalleryAfterLoad = false;
/** The gallery as a whole, or the empty-folder notice. */
function focusContainer() {
  (galleryEl.value || document.querySelector('.gallery__no-item-notice'))?.focus();
}

function onGalleryKeydown(event) {
  const itemEl = event.target.closest('[data-key]');
  if (!itemEl || event.altKey || event.metaKey) {
    return;
  }
  const key = itemEl.dataset.key;
  const keys = navKeys.value;
  const index = keys.indexOf(key);
  const col = event.target.dataset.col || null;
  let next;
  let nextCol = col;
  if (view.value === 'table') {
    switch (event.key) {
      case 'ArrowUp': next = keys[index - 1]; break;
      case 'ArrowDown': next = keys[index + 1]; break;
      case 'ArrowLeft':
        next = key;
        nextCol = col ? TABLE_COLS[TABLE_COLS.indexOf(col) - 1] || null : null;
        break;
      case 'ArrowRight':
        next = key;
        nextCol = col ? TABLE_COLS[Math.min(TABLE_COLS.indexOf(col) + 1, TABLE_COLS.length - 1)] : TABLE_COLS[0];
        break;
      case 'Home':
        next = col ? key : keys[0];
        nextCol = col ? TABLE_COLS[0] : null;
        break;
      case 'End':
        next = col ? key : keys[keys.length - 1];
        nextCol = col ? TABLE_COLS[TABLE_COLS.length - 1] : null;
        break;
      case 'Enter':
      case ' ':
        event.preventDefault();
        // Only on the row; a cell does nothing.
        if (!col) {
          event.key === 'Enter' ? activate(key) : toggleKey(key);
        }
        return;
      default:
        return;
    }
  } else {
    switch (event.key) {
      case 'ArrowLeft': next = keys[index - 1]; break;
      case 'ArrowRight': next = keys[index + 1]; break;
      case 'ArrowUp': next = vertical(key, -1); break;
      case 'ArrowDown': next = vertical(key, 1); break;
      case 'Home': next = event.ctrlKey ? keys[0] : rowKeys(key)[0]; break;
      case 'End': next = event.ctrlKey ? keys[keys.length - 1] : rowKeys(key).at(-1); break;
      case 'Enter': event.preventDefault(); activate(key); return;
      case ' ': event.preventDefault(); toggleKey(key); return;
      default: return;
    }
  }
  event.preventDefault();
  if (next) {
    focusKey(next, nextCol);
  }
}
function toggleKey(key) {
  const item = itemFor(key);
  if (isSelect && (!props.multiple || item?.type === 'folder')) {
    return;
  }
  if (item) {
    toggle(item);
  }
}
function onGalleryFocusin(event) {
  const itemEl = event.target.closest('[data-key]');
  if (itemEl) {
    activeKey.value = itemEl.dataset.key;
    activeCol.value = event.target.dataset.col || null;
  }
}

const dirty = computed(() => !isSelect && !!editor.value?.dirty);
defineExpose({ dirty });

function sizeLabel(bytes) {
  if (!bytes) return '';
  // AssetAdmin sends the size already formatted ("12 KB").
  if (typeof bytes === 'string' && !/^\d+$/.test(bytes)) return bytes;
  bytes = Number(bytes);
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
  <!-- "cms-content AssetAdmin", "breadcrumb__container": classic classes of the files section (Behat). -->
  <section class="al-files" :class="{ 'has-editor': !!editId, 'al-files--select': isSelect, 'cms-content AssetAdmin': !isSelect }" :aria-busy="loading">
    <aside v-if="!isSelect" class="al-files__tree" :class="{ 'is-collapsed': !treeOpen }" aria-label="Folders">
      <div class="al-files__tree-head">
        <h2 v-show="treeOpen" class="al-files__tree-title">Folders</h2>
        <button type="button" class="al-btn al-btn--small al-btn--quiet al-btn--icon-only" :aria-expanded="treeOpen" aria-controls="al-files-folder-tree" :title="treeOpen ? 'Hide folders' : 'Show folders'" @click="toggleTree">
          <span class="al-icon-wrap" aria-hidden="true" v-html="icon(treeOpen ? 'panel-left-close' : 'panel-left-open')"></span>
          <span class="al-visually-hidden">{{ treeOpen ? 'Hide folders' : 'Show folders' }}</span>
        </button>
      </div>
      <div v-show="treeOpen" id="al-files-folder-tree" class="al-files__tree-body">
        <FolderTree ref="folderTree" :current="folderId" @open="(id) => goTo(browsePath(id))" />
      </div>
    </aside>
    <div class="al-files__main">
      <header class="al-editor__header al-files__header breadcrumb__container">
        <!-- "breadcrumb__item(-title)": classes of the classic breadcrumbs (Behat). -->
        <nav class="al-breadcrumbs breadcrumbs-wrapper" aria-label="Breadcrumbs">
          <ol>
            <li v-for="(crumb, index) in crumbs.slice(0, -1)" :key="crumb.id" class="breadcrumb__item">
              <a class="breadcrumb__item-title" :href="adminLink(folderPath(crumb.id))" @click="go(browsePath(crumb.id), $event)">{{ crumb.title }}<span v-if="crumb.restricted" class="al-files__restricted file-status-icon__icon font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden"> (restricted access)</span></span></a>
            </li>
          </ol>
        </nav>
        <!-- "breadcrumb__item--last": the current folder (classic class, Behat). -->
        <div class="al-editor__title breadcrumb__item--last">
          <!-- Also a drop target: dragging items here moves them up a level. -->
          <span v-if="folderId" class="gallery__back-container">
          <button type="button" class="al-btn al-btn--small gallery__back gallery-item__droppable" :class="{ 'is-drop-target': drag.target === (folder?.parentId || 0) }" :data-drop-folder="folder?.parentId || 0" aria-label="Back" title="Navigate up a level" @click="goTo(browsePath(folder?.parentId || 0))">←</button>
          </span>
          <!-- The current folder ends the breadcrumbs ("breadcrumb__item-title", classic class). -->
          <h1 class="breadcrumb__item-title">{{ crumbs.length ? crumbs[crumbs.length - 1].title : 'Files' }}<span v-if="folder?.hasRestrictedAccess" class="al-files__restricted file-status-icon__icon font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden"> (restricted access)</span></span></h1>
        </div>
        <div class="al-files__toolbar" role="toolbar" aria-label="Files">
          <button v-if="folder?.canCreate" id="add-folder-button" type="button" class="al-btn" @click="startCreate">
            <span class="al-btn__icon font-icon-folder-add" aria-hidden="true" v-html="icon('folder-plus')"></span>Add new folder
          </button>
          <label v-if="folder?.canUpload" class="al-btn al-btn--primary al-files__upload">
            <span class="al-btn__icon font-icon-upload" aria-hidden="true" v-html="icon('upload')"></span>Upload
            <!-- "dz-hidden-input dz-input-gallery-container": the classic dropzone input (Behat attaches files to it). -->
            <input ref="fileInput" type="file" multiple class="al-visually-hidden dz-hidden-input dz-input-gallery-container" @change="onPick">
          </label>
          <span class="al-spacer"></span>
          <button v-if="!searchOpen" type="button" class="al-btn" aria-label="Show search" title="Show search" @click="openSearch">
            <span class="al-btn__icon font-icon-search" aria-hidden="true" v-html="icon('search')"></span>Search
          </button>
          <label class="al-files__sort gallery__sort">
            <span class="al-visually-hidden">Sort by</span>
            <select class="al-input" :value="sort" @change="setSort($event.target.value)">
              <option value="title,asc">Title A-Z</option>
              <option value="title,desc">Title Z-A</option>
              <option value="lastEdited,desc">Newest</option>
              <option value="lastEdited,asc">Oldest</option>
            </select>
          </label>
          <!-- One button that switches to the other view (ids of the classic buttons, Behat). -->
          <button v-if="view === 'grid'" id="button-view-table" type="button" class="al-btn" title="Show as table" @click="setView('table')">
            <span class="al-btn__icon font-icon-list" aria-hidden="true" v-html="icon('list')"></span>Table view
          </button>
          <button v-else id="button-view-tile" type="button" class="al-btn" title="Show as tiles" @click="setView('grid')">
            <span class="al-btn__icon font-icon-thumbnails" aria-hidden="true" v-html="icon('layout-grid')"></span>Tile view
          </button>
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


      <div
        class="al-files__drop gallery-container"
        :class="{ 'is-dragover': dragOver }"
        @dragover="onDragOver"
        @dragleave.self="dragOver = false"
        @drop.prevent="onDrop"
        @pointerdown="onBandPointerdown"
      >
        <p v-if="dragOver" class="al-files__drop-hint" aria-hidden="true">Drop files here to upload</p>
        <div v-if="band.active" class="al-files__band" aria-hidden="true" :style="{ left: `${band.left}px`, top: `${band.top}px`, width: `${band.width}px`, height: `${band.height}px` }"></div>
        <p v-if="loading && !folder" class="al-empty">Loading…</p>
        <!-- Focusable, so keyboard focus has a place in an empty folder ("gallery__no-item-notice": classic class). -->
        <p v-else-if="folder && !items.length && !uploads.length" class="al-empty gallery__no-item-notice" tabindex="-1">No items found</p>

        <p id="al-files-keys" class="al-visually-hidden">Arrow keys move, Enter opens, Space selects.</p>
        <!-- Tiles: a listbox with one tab stop; folders and files as groups. -->
        <div
          v-if="view === 'grid'"
          ref="galleryEl"
          class="al-files__grid gallery__main gallery__main-view--tile"
          role="listbox"
          tabindex="-1"
          aria-multiselectable="true"
          :aria-label="crumbs.length ? `Content of ${crumbs[crumbs.length - 1].title}` : 'Files'"
          aria-describedby="al-files-keys"
          @keydown="onGalleryKeydown"
          @focusin="onGalleryFocusin"
        >
          <div v-if="folders.length" class="al-files__tiles gallery__folders" role="group" aria-label="Folders">
            <div
              v-for="item in folders"
              :id="`item-${item.id}`"
              :key="item.id"
              :data-key="keyOf(item)"
              class="gallery-item gallery-item--folder gallery-item__droppable"
              :class="{ 'is-selected': selected.includes(item.id), 'gallery-item__draggable': item.canEdit && !isSelect, 'is-drop-target': drag.target === item.id }"
              :data-drop-folder="item.id"
              role="option"
              :aria-selected="selected.includes(item.id)"
              :aria-labelledby="`item-title-${item.id}`"
              :tabindex="itemTabindex(keyOf(item))"
              @pointerdown="onItemPointerdown($event, item)"
              @dragstart.prevent
              @click="onItemClick(item)"
            >
              <!-- Not a form control: the option carries the selection (Space). -->
              <span class="gallery-item__thumb gallery-item__thumb--folder" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" fill="currentColor"><path d="M10 4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h6z"/></svg></span>
              <!-- The selection box sits in the title, as in the classic gallery (Behat finds it there). -->
              <div :id="`item-title-${item.id}`" class="gallery-item__title"><label v-if="!isSelect" :for="`item-${item.id}`" class="gallery-item__checkbox-label" aria-hidden="true" @click.stop.prevent="toggle(item); focusKey(keyOf(item))"></label>{{ item.title }}<span v-if="item.hasRestrictedAccess" class="al-visually-hidden"> (restricted access)</span></div>
              <span v-if="item.hasRestrictedAccess" class="gallery-item__restricted file-status-icon__icon font-icon-user-lock" title="Restricted access" aria-hidden="true"></span>
            </div>
          </div>
          <div v-if="files.length || uploads.length" class="al-files__tiles gallery__files" role="group" aria-label="Files">
            <template v-for="row in fileEntries" :key="row.key">
            <div
              v-for="entry in (row.upload ? [row.upload] : [])"
              :key="'u' + entry.key"
              :data-key="uploadKey(entry)"
              class="gallery-item gallery-item--upload"
              :class="{ 'gallery-item--error': entry.error }"
              role="option"
              aria-selected="false"
              :aria-labelledby="`upload-title-${entry.key} upload-state-${entry.key}`"
              :tabindex="itemTabindex(uploadKey(entry))"
            >
              <span class="gallery-item__thumb" aria-hidden="true"></span>
              <div :id="`upload-title-${entry.key}`" class="gallery-item__title">{{ entry.name }}</div>
              <p v-if="entry.error" :id="`upload-state-${entry.key}`" class="gallery-item__error">{{ entry.error }} <span class="al-visually-hidden">(Enter removes it)</span></p>
              <p v-else :id="`upload-state-${entry.key}`" class="gallery-item__progress">Uploading…</p>
              <span v-if="entry.error" class="al-btn al-btn--small al-btn--quiet" aria-hidden="true" @click="dismissUpload(entry)">Remove</span>
            </div>
            <div
              v-for="item in (row.item ? [row.item] : [])"
              :id="`item-${item.id}`"
              :key="item.id"
              :data-key="keyOf(item)"
              class="gallery-item"
              :class="{ 'is-selected': selected.includes(item.id), 'is-current': item.id === editId, 'gallery-item--error': !item.exists, 'gallery-item__draggable': item.canEdit && !isSelect, 'is-dragging': drag.active && drag.ids.includes(item.id), 'gallery-item--selectable': isSelect && selectable(item), 'is-unselectable': isSelect && !selectable(item) }"
              role="option"
              :aria-selected="selected.includes(item.id)"
              :aria-current="item.id === editId ? 'true' : null"
              :aria-labelledby="`item-title-${item.id}`"
              :tabindex="itemTabindex(keyOf(item))"
              @pointerdown="onItemPointerdown($event, item)"
              @dragstart.prevent
              @click="onItemClick(item)"
            >
              <span class="gallery-item__preview">
                <img v-if="item.thumbnail" class="gallery-item__thumb" draggable="false" :src="item.thumbnail" alt="" loading="lazy">
                <span v-else class="gallery-item__thumb gallery-item__thumb--file" aria-hidden="true">{{ (item.extension || '').toUpperCase() }}</span>
                <span v-if="statusOf(item)" class="gallery-item__status file-status-icon" :class="`file-status-icon--${statusOf(item).key}`" aria-hidden="true">{{ statusOf(item).title }}</span>
              </span>
              <span v-if="item.hasRestrictedAccess" class="gallery-item__restricted file-status-icon__icon font-icon-user-lock" title="Restricted access" aria-hidden="true"></span>
              <div :id="`item-title-${item.id}`" class="gallery-item__title"><label v-if="!isSelect || multiple" :for="`item-${item.id}`" class="gallery-item__checkbox-label" aria-hidden="true" @click.stop.prevent="toggle(item); focusKey(keyOf(item))"></label>{{ item.title }}<span v-if="statusOf(item)" class="al-visually-hidden"> ({{ statusOf(item).title }})</span><span v-if="item.hasRestrictedAccess" class="al-visually-hidden"> (restricted access)</span></div>
            </div>
            </template>
          </div>
        </div>

        <!-- Table: a grid; rows are the tab stop, Left/Right reach their cells. -->
        <table
          v-else-if="items.length || uploads.length"
          ref="galleryEl"
          class="al-files__table gallery__table"
          tabindex="-1"
          role="grid"
          aria-multiselectable="true"
          :aria-label="crumbs.length ? `Content of ${crumbs[crumbs.length - 1].title}` : 'Files'"
          aria-describedby="al-files-keys"
          @keydown="onGalleryKeydown"
          @focusin="onGalleryFocusin"
        >
          <thead>
            <tr>
              <th scope="col" class="al-files__col-select"><span class="al-visually-hidden">Selected</span></th>
              <th scope="col"><span class="al-visually-hidden">Preview</span></th>
              <th scope="col" class="gallery__table-column--title" :aria-sort="sortState('title')">
                <button type="button" class="al-files__sort-button gallery__table-column__sort-button" @click="sortBy('title')">Title</button>
              </th>
              <th scope="col">Status</th>
              <th scope="col">Size</th>
              <th scope="col" class="gallery__table-column--modified" :aria-sort="sortState('lastEdited')">
                <button type="button" class="al-files__sort-button gallery__table-column__sort-button" @click="sortBy('lastEdited')">Modified</button>
              </th>
            </tr>
          </thead>
          <tbody>
            <template v-for="row in [...folders.map((item) => ({ key: keyOf(item), item })), ...fileEntries]" :key="row.key">
            <tr
              v-for="entry in (row.upload ? [row.upload] : [])"
              :key="'u' + entry.key"
              :data-key="uploadKey(entry)"
              class="gallery__table-row"
              :class="{ 'gallery__table-row--error': entry.error }"
              :tabindex="itemTabindex(uploadKey(entry))"
            >
              <td></td>
              <td><span class="gallery__table-image" :class="{ 'gallery__table-image--error': entry.error }"></span></td>
              <td class="gallery__table-column--title" data-col="title" :tabindex="cellTabindex(uploadKey(entry), 'title')"><div><span>{{ entry.name }}</span></div></td>
              <td class="gallery__table-column--status" data-col="status" :tabindex="cellTabindex(uploadKey(entry), 'status')">{{ entry.error || 'Uploading…' }}</td>
              <td class="gallery__table-column--size" data-col="size" :tabindex="cellTabindex(uploadKey(entry), 'size')"></td>
              <td class="gallery__table-column--modified" data-col="modified" :tabindex="cellTabindex(uploadKey(entry), 'modified')"></td>
            </tr>
            <tr
              v-for="item in (row.item ? [row.item] : [])"
              :key="item.id"
              :data-key="keyOf(item)"
              class="gallery__table-row"
              :class="{ 'is-selected': selected.includes(item.id), 'is-current': item.id === editId }"
              :aria-selected="selected.includes(item.id)"
              :tabindex="itemTabindex(keyOf(item))"
              @click="open(item)"
            >
              <td class="al-files__col-select gallery__table-column--select" @click.stop="toggle(item)">
                <span class="al-files__check" :class="{ 'is-checked': selected.includes(item.id) }" aria-hidden="true"></span>
              </td>
              <td class="gallery__table-column--image">
                <img v-if="item.smallThumbnail || item.thumbnail" class="gallery__table-image" :src="item.smallThumbnail || item.thumbnail" alt="" loading="lazy">
                <span v-else class="gallery__table-image" aria-hidden="true"><svg v-if="item.type === 'folder'" viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M10 4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h6z"/></svg><template v-else>{{ (item.extension || '').toUpperCase() }}</template></span>
              </td>
              <td class="gallery__table-column--title" data-col="title" :tabindex="cellTabindex(keyOf(item), 'title')">
                <div><span>{{ item.title }}</span><span v-if="item.type === 'folder'" class="al-visually-hidden"> (folder)</span></div>
              </td>
              <td class="gallery__table-column--status" data-col="status" :tabindex="cellTabindex(keyOf(item), 'status')">
                <span v-if="statusOf(item)" class="al-badge" :class="`al-badge--${statusOf(item).key}`">{{ statusOf(item).title }}</span>
                <span v-if="item.hasRestrictedAccess" class="al-files__restricted file-status-icon__icon font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden">Restricted access</span></span>
              </td>
              <td class="gallery__table-column--size" data-col="size" :tabindex="cellTabindex(keyOf(item), 'size')">{{ item.type === 'folder' ? '' : sizeLabel(item.size) }}</td>
              <td class="gallery__table-column--modified" data-col="modified" :tabindex="cellTabindex(keyOf(item), 'modified')">{{ dateLabel(item.lastEdited) }}</td>
            </tr>
            </template>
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

      <!-- Selection toolbar ("bulk-actions…": classic class names, Behat): after the
           items, kept at the bottom of the view while they scroll. -->
      <div v-if="selected.length && isSelect" class="al-files__bulk" role="toolbar" aria-label="Selected files">
        <button type="button" class="al-btn al-btn--small" title="Clear selection" @click="clearSelection">{{ selected.length }} selected <span aria-hidden="true">×</span></button>
        <button type="button" class="al-btn al-btn--small al-btn--primary" @click="insertSelection()">Insert</button>
      </div>
      <div v-if="selected.length && !isSelect" class="al-files__bulk bulk-actions" role="toolbar" aria-label="Selected items">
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
    </div>

    <div v-if="drag.active" class="al-files__ghost" :style="{ left: `${drag.x + 12}px`, top: `${drag.y + 12}px` }" aria-hidden="true">{{ drag.label }}</div>

    <FileSelectPanel
      v-if="editId && isSelect"
      :id="editId"
      @insert="insertSelection($event)"
      @saved="onEditorSaved"
      @close="closeEditor"
    />
    <FileEditor
      v-else-if="editId"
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
          <input id="Form_folderCreateForm_Name" v-model="newFolderName" name="Name" class="al-input" type="text" required autofocus>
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
          <button id="Form_moveForm_action_move" type="submit" class="al-btn al-btn--primary" :disabled="Number(moveTarget) === folderId"><span>Move</span></button>
        </div>
      </form>
    </Modal>
  </section>
</template>
