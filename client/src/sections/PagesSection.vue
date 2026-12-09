<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { boot, get, pageLink, post, readPref, showToast, state, writePref } from '../api.js';
import PageTree from '../components/PageTree.vue';
import PageEditor from '../components/PageEditor.vue';
import PreviewPane from '../components/PreviewPane.vue';
import PreviewModeSwitch from '../components/PreviewModeSwitch.vue';
import AddPageForm from '../components/AddPageForm.vue';
import PageSearch from '../components/PageSearch.vue';
import TreeMenu from '../components/TreeMenu.vue';
import PageList from '../components/PageList.vue';
import { icon } from '../icons.js';

// While search results are shown, they replace the tree.
const searching = ref(false);

// Tree or list view; the list shows one level (trail of parents) in the work area.
const VIEW_KEY = 'al-pages-view';
function storedView() {
  try {
    return window.sessionStorage.getItem(VIEW_KEY) === 'list' ? 'list' : 'tree';
  } catch {
    return 'tree';
  }
}
const view = ref(storedView());
const listTrail = ref([]);

function setView(name) {
  if (name === view.value) {
    return;
  }
  if (name === 'list' && !confirmLeave()) {
    return;
  }
  view.value = name;
  try {
    window.sessionStorage.setItem(VIEW_KEY, name);
  } catch {
    // Not stored: the view resets on reload.
  }
  if (name === 'list' && state.currentId) {
    // The list replaces the editor; back to /admin/pages.
    adding.value = false;
    state.currentId = null;
    window.history.pushState({}, '', `${boot.base}/pages`);
  }
}

/** Back from a page to the list it was opened from. */
function backToList() {
  if (!confirmLeave()) {
    return;
  }
  adding.value = false;
  state.currentId = null;
  window.history.pushState({}, '', `${boot.base}/pages`);
}

const tree = ref(null);
const editor = ref(null);

const dirty = computed(() => !!editor.value?.dirty);
defineExpose({ dirty });

function fromLocation() {
  const match = window.location.pathname.match(/\/pages\/edit\/(?:show\/)?(\d+)/);
  return match ? Number(match[1]) : null;
}

// "Add new" form in the work area (URL /admin/pages/add, like the classic admin).
const adding = ref(/\/pages\/add$/.test(window.location.pathname));
const addParent = ref(null);
// Preset of the add form after a failed "Add new page here".
const addPreset = ref({ type: '', errors: [] });
const treeMenu = ref(null);

// Batch actions on the pages checked in the tree (CMSBatchActionHandler).
const batch = ref(false);
const batchActions = ref([]);
const batchAction = ref('');
const selectedCount = ref(0);
const batchBusy = ref(false);

async function toggleBatch() {
  batch.value = !batch.value;
  tree.value?.setBatch(batch.value);
  if (batch.value && !batchActions.value.length) {
    try {
      batchActions.value = (await get('/batch-action')).actions;
    } catch (e) {
      showToast(e.message, 'error');
    }
  }
}

async function runBatch() {
  const ids = tree.value?.selectedIds() || [];
  const action = batchActions.value.find((item) => item.value === batchAction.value);
  if (!action || !ids.length || batchBusy.value) {
    return;
  }
  // Confirmation like the classic batch actions.
  if (!window.confirm(`You have ${ids.length} page(s) selected.\n\nDo you really want to ${action.title.toLowerCase()}?`)) {
    return;
  }
  batchBusy.value = true;
  try {
    const result = await post('/batch-action', { action: action.value, ids });
    showToast(result.toast, 'success');
    await tree.value?.reloadTo(state.currentId);
    tree.value?.setBatch(true);
    selectedCount.value = 0;
  } catch (e) {
    showToast(e.message, 'error');
  } finally {
    batchBusy.value = false;
  }
}

function startAdd() {
  if (!confirmLeave()) {
    return;
  }
  // In the list view, new pages go to the level that is shown.
  addParent.value = view.value === 'list' && !state.currentId
    ? listTrail.value[listTrail.value.length - 1]?.id || null
    : state.currentId;
  addPreset.value = { type: '', errors: [] };
  adding.value = true;
  state.currentId = null;
  window.history.pushState({ add: true }, '', `${boot.base}/pages/add`);
}

function cancelAdd() {
  adding.value = false;
  window.history.back();
}

async function created(id, push = false) {
  const wasAdding = adding.value;
  adding.value = false;
  state.currentId = id;
  // The add form has its own history entry (/pages/add); replace it.
  window.history[wasAdding && !push ? 'replaceState' : 'pushState']({ id }, '', pageLink(id));
  await tree.value?.reloadTo(id);
  tree.value?.select(id);
}

function showMenu({ id, x, y, returnFocus }) {
  treeMenu.value?.open(id, x, y, returnFocus);
}

/** "Add new page here": creates the page right away, like the classic tree menu. */
async function addHere(parentId, type) {
  if (!confirmLeave()) {
    return;
  }
  try {
    const result = await post('/add-page', { ParentModeField: 'child', ParentID: parentId, RecordType: type });
    if (result.errors) {
      // Show the add form with the choice and the messages.
      addParent.value = parentId;
      addPreset.value = { type, errors: result.errors };
      adding.value = true;
      state.currentId = null;
      window.history.pushState({ add: true }, '', `${boot.base}/pages/add`);
      return;
    }
    showToast(result.toast, 'success');
    await created(result.id, true);
  } catch (e) {
    showToast(e.message, 'error');
  }
}

async function duplicate(id, children) {
  if (!confirmLeave()) {
    return;
  }
  try {
    const result = await post(`/duplicate-page/${id}`, { children: children ? 1 : 0 });
    showToast(result.toast, 'success');
    await created(result.id, true);
    if (children) {
      await tree.value?.expand(result.id);
    }
  } catch (e) {
    showToast(e.message, 'error');
  }
}

function confirmLeave() {
  return !dirty.value || window.confirm('Discard unsaved changes?');
}

function open(id) {
  if (id === state.currentId) {
    return;
  }
  if (!confirmLeave()) {
    tree.value?.select(state.currentId);
    return;
  }
  adding.value = false;
  state.currentId = id;
  window.history.pushState({ id }, '', pageLink(id));
  tree.value?.select(id);
}

function onPopState() {
  adding.value = /\/pages\/add$/.test(window.location.pathname);
  state.currentId = fromLocation();
  tree.value?.select(state.currentId);
}

function onOpenPage(event) {
  const { id, locale, block } = event.detail;
  const switchLocale = !!locale && locale !== state.locale;
  if ((switchLocale || id !== state.currentId) && !confirmLeave()) {
    return;
  }
  if (switchLocale) {
    state.locale = locale;
  }
  if (id !== state.currentId) {
    state.currentId = id;
    window.history.pushState({ id }, '', pageLink(id));
    tree.value?.select(id);
  } else if (switchLocale) {
    window.history.replaceState({ id }, '', pageLink(id));
  }
  if (block) {
    // Same signal as a click in the preview: the block opens once it is rendered.
    state.blockFromPreview = { id: block, at: Date.now() };
  }
}

state.currentId = fromLocation();
onMounted(() => {
  window.addEventListener('popstate', onPopState);
  window.addEventListener('admin-light:open', onOpenPage);
});
// Page tree width, set with the handle on its right edge (pointer or arrow
// keys), remembered: long page titles need more room on some sites.
const TREE_DEFAULT = 320;
const TREE_MIN = 280;
const TREE_MAX = 640;
const treeWidth = ref(clampTree(Number(readPref('tree-width', TREE_DEFAULT))));
const treeResizing = ref(false);

function clampTree(value) {
  return Number.isFinite(value) ? Math.round(Math.min(TREE_MAX, Math.max(TREE_MIN, value))) : TREE_DEFAULT;
}
function setTreeWidth(value) {
  treeWidth.value = clampTree(value);
  writePref('tree-width', String(treeWidth.value));
}
function onTreePointerdown(event) {
  if (event.button !== 0) {
    return;
  }
  event.preventDefault();
  const handle = event.currentTarget;
  const left = handle.parentElement.getBoundingClientRect().left;
  handle.setPointerCapture(event.pointerId);
  treeResizing.value = true;
  const move = (e) => { treeWidth.value = clampTree(e.clientX - left); };
  const up = () => {
    handle.removeEventListener('pointermove', move);
    treeResizing.value = false;
    setTreeWidth(treeWidth.value);
  };
  handle.addEventListener('pointermove', move);
  handle.addEventListener('pointerup', up, { once: true });
  handle.addEventListener('pointercancel', up, { once: true });
}
function onTreeKeydown(event) {
  const step = event.shiftKey ? 80 : 20;
  const next = { ArrowLeft: treeWidth.value - step, ArrowRight: treeWidth.value + step, Home: TREE_MIN, End: TREE_MAX }[event.key];
  if (next !== undefined) {
    event.preventDefault();
    setTreeWidth(next);
  }
}

// Split: the editor's share of the width, set with the handle between editor
// and preview (pointer, or arrow keys on the focused handle), remembered.
const SPLIT_DEFAULT = 60;
const SPLIT_MIN = 25;
const SPLIT_MAX = 80;
const panes = ref(null);
const split = ref(clampSplit(Number(readPref('split', SPLIT_DEFAULT))));
const resizing = ref(false);

function clampSplit(value) {
  return Number.isFinite(value) ? Math.round(Math.min(SPLIT_MAX, Math.max(SPLIT_MIN, value))) : SPLIT_DEFAULT;
}
function setSplit(value) {
  split.value = clampSplit(value);
  writePref('split', String(split.value));
}
function onSplitPointerdown(event) {
  if (event.button !== 0) {
    return;
  }
  event.preventDefault();
  const handle = event.currentTarget;
  handle.setPointerCapture(event.pointerId);
  resizing.value = true;
  const move = (e) => {
    const rect = panes.value.getBoundingClientRect();
    split.value = clampSplit(((e.clientX - rect.left) / rect.width) * 100);
  };
  const up = () => {
    handle.removeEventListener('pointermove', move);
    resizing.value = false;
    setSplit(split.value);
  };
  handle.addEventListener('pointermove', move);
  handle.addEventListener('pointerup', up, { once: true });
  handle.addEventListener('pointercancel', up, { once: true });
}
function onSplitKeydown(event) {
  const step = event.shiftKey ? 10 : 2;
  const next = { ArrowLeft: split.value - step, ArrowRight: split.value + step, Home: SPLIT_MIN, End: SPLIT_MAX }[event.key];
  if (next !== undefined) {
    event.preventDefault();
    setSplit(next);
  }
}

onBeforeUnmount(() => {
  window.removeEventListener('popstate', onPopState);
  window.removeEventListener('admin-light:open', onOpenPage);
});
</script>

<template>
  <div class="al-pages" :class="{ 'is-resizing': treeResizing }" :style="{ '--al-tree': treeWidth + 'px' }">
    <aside class="al-sidebar" aria-label="Page tree">
      <div
        class="al-tree-handle"
        role="separator"
        tabindex="0"
        aria-orientation="vertical"
        aria-label="Width of the page tree"
        :aria-valuenow="treeWidth"
        :aria-valuemin="TREE_MIN"
        :aria-valuemax="TREE_MAX"
        :aria-valuetext="`${treeWidth} pixels`"
        title="Drag to resize, double-click to reset"
        @pointerdown="onTreePointerdown"
        @keydown="onTreeKeydown"
        @dblclick="setTreeWidth(TREE_DEFAULT)"
      ></div>
      <!-- Classes of the classic toolbar and button (Behat). -->
      <div class="al-tree-toolbar cms-content-toolbar">
        <button type="button" class="al-btn al-btn--primary al-btn--small cms-content-addpage-button" @click="startAdd"><span class="al-btn__icon" aria-hidden="true" v-html="icon('plus')"></span>Add new</button>
        <!-- "page-view-link" with data-view: the classic view switch (Behat steps click it). -->
        <div class="al-segments al-segments--small al-segments--icons al-view-switch" role="group" aria-label="View">
          <button type="button" class="page-view-link" data-view="treeview" :aria-pressed="view === 'tree'" :class="{ 'is-active': view === 'tree' }" title="Tree" @click="setView('tree')"><span class="al-icon-wrap" aria-hidden="true" v-html="icon('network')"></span><span class="al-visually-hidden">Tree</span></button>
          <button type="button" class="page-view-link" data-view="listview" :aria-pressed="view === 'list'" :class="{ 'is-active': view === 'list' }" title="List" @click="setView('list')"><span class="al-icon-wrap" aria-hidden="true" v-html="icon('list')"></span><span class="al-visually-hidden">List</span></button>
        </div>
        <span class="al-spacer"></span>
        <PageSearch :current-id="state.currentId" @open="open" @active="(value) => (searching = value)" />
      </div>
      <div class="al-batch-toggle">
        <button type="button" class="al-btn al-btn--small" :aria-pressed="batch" :class="{ 'is-active': batch }" @click="toggleBatch">Batch actions</button>
      </div>
      <!-- IDs of the classic batch actions form (Behat steps use them). -->
      <div v-if="batch" class="al-batch" role="group" aria-label="Batch actions">
        <label class="al-visually-hidden" for="Form_BatchActionsForm_Action">Action</label>
        <select id="Form_BatchActionsForm_Action" v-model="batchAction" class="al-input" name="Action">
          <option value="">Choose an action…</option>
          <option v-for="action in batchActions" :key="action.value" :value="action.value">{{ action.title }}</option>
        </select>
        <button id="Form_BatchActionsForm_action_submit" type="button" class="al-btn al-btn--small al-btn--primary" :disabled="!batchAction || !selectedCount || batchBusy" @click="runBatch">Go</button>
        <span class="al-hint" role="status">{{ selectedCount }} selected</span>
      </div>
      <div id="al-page-search-slot" class="al-page-search__slot"></div>
      <PageTree v-show="!searching && view === 'tree'" ref="tree" @open="open" @menu="showMenu" @selection="(count) => (selectedCount = count)" />
      <div v-if="view === 'list' && !searching" class="al-list-back">
        <button v-if="state.currentId || adding" type="button" class="al-btn al-btn--small" @click="backToList">← Back to list</button>
        <p v-else class="al-hint">The list of pages is shown on the right.</p>
      </div>
      <TreeMenu ref="treeMenu" @edit="open" @add="addHere" @duplicate="duplicate" @move="(id, direction) => tree?.moveBy(id, direction)" />
    </aside>
    <div class="al-work" :class="'is-preview-' + (state.currentId ? state.preview : 'off')">
      <div ref="panes" class="al-work__panes" :class="{ 'is-resizing': resizing }" :style="{ '--al-split': split + '%' }">
      <div class="al-main">
        <AddPageForm v-if="adding" :key="addPreset.errors.length + addPreset.type" :parent-id="addParent" :record-type="addPreset.type" :errors="addPreset.errors" @created="created" @cancel="cancelAdd" />
        <PageEditor v-else-if="state.currentId" ref="editor" :id="state.currentId" @navigate="open" @saved="(node) => tree?.update(node)" />
        <PageList v-else-if="view === 'list'" :trail="listTrail" @open="open" @browse="(trail) => (listTrail = trail)" />
        <template v-else>
          <h1 class="al-visually-hidden">Pages</h1>
          <p class="al-empty">Select a page in the tree.</p>
        </template>
      </div>
      <div
        v-if="state.currentId && state.preview === 'split' && state.previewUrl"
        class="al-split-handle"
        role="separator"
        tabindex="0"
        aria-orientation="vertical"
        aria-label="Width of editor and preview"
        :aria-valuenow="split"
        :aria-valuemin="SPLIT_MIN"
        :aria-valuemax="SPLIT_MAX"
        :aria-valuetext="`Editor ${split} %`"
        title="Drag to resize, double-click to reset"
        @pointerdown="onSplitPointerdown"
        @keydown="onSplitKeydown"
        @dblclick="setSplit(SPLIT_DEFAULT)"
      ></div>
      <PreviewPane v-if="state.currentId && state.preview !== 'off' && state.previewUrl" />
      </div>
      <!-- One bar under editor and preview: the page actions (PageEditor), the
           preview's version switch (PreviewPane) and the preview modes. -->
      <div v-show="state.currentId && !adding" class="al-workbar">
        <div id="al-workbar-actions" class="al-workbar__actions"></div>
        <div id="al-workbar-preview" class="al-workbar__preview"></div>
        <PreviewModeSwitch />
      </div>
    </div>
  </div>
</template>
