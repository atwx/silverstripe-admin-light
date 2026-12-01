<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { boot, pageLink, post, showToast, state } from '../api.js';
import PageTree from '../components/PageTree.vue';
import PageEditor from '../components/PageEditor.vue';
import PreviewPane from '../components/PreviewPane.vue';
import AddPageForm from '../components/AddPageForm.vue';
import PageSearch from '../components/PageSearch.vue';
import TreeMenu from '../components/TreeMenu.vue';

// While search results are shown, they replace the tree.
const searching = ref(false);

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

function startAdd() {
  if (!confirmLeave()) {
    return;
  }
  addParent.value = state.currentId;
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
onBeforeUnmount(() => {
  window.removeEventListener('popstate', onPopState);
  window.removeEventListener('admin-light:open', onOpenPage);
});
</script>

<template>
  <div class="al-pages">
    <aside class="al-sidebar" aria-label="Page tree">
      <!-- Classes of the classic toolbar and button (Behat). -->
      <div class="al-tree-toolbar cms-content-toolbar">
        <button type="button" class="al-btn al-btn--primary al-btn--small cms-content-addpage-button" @click="startAdd">Add new</button>
        <span class="al-spacer"></span>
        <PageSearch :current-id="state.currentId" @open="open" @active="(value) => (searching = value)" />
      </div>
      <div id="al-page-search-slot" class="al-page-search__slot"></div>
      <PageTree v-show="!searching" ref="tree" @open="open" @menu="showMenu" />
      <TreeMenu ref="treeMenu" @edit="open" @add="addHere" @duplicate="duplicate" />
    </aside>
    <div class="al-work" :class="'is-preview-' + (state.currentId ? state.preview : 'off')">
      <div class="al-main">
        <AddPageForm v-if="adding" :key="addPreset.errors.length + addPreset.type" :parent-id="addParent" :record-type="addPreset.type" :errors="addPreset.errors" @created="created" @cancel="cancelAdd" />
        <PageEditor v-else-if="state.currentId" ref="editor" :id="state.currentId" @navigate="open" @saved="(node) => tree?.update(node)" />
        <template v-else>
          <h1 class="al-visually-hidden">Pages</h1>
          <p class="al-empty">Select a page in the tree.</p>
        </template>
      </div>
      <PreviewPane v-if="state.currentId && state.preview !== 'off' && state.previewUrl" />
    </div>
  </div>
</template>
