<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { boot, pageLink, state } from '../api.js';
import PageTree from '../components/PageTree.vue';
import PageEditor from '../components/PageEditor.vue';
import PreviewPane from '../components/PreviewPane.vue';

const tree = ref(null);
const editor = ref(null);

const dirty = computed(() => !!editor.value?.dirty);
defineExpose({ dirty });

function fromLocation() {
  const match = window.location.pathname.match(/\/pages\/edit\/(?:show\/)?(\d+)/);
  return match ? Number(match[1]) : null;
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
  state.currentId = id;
  window.history.pushState({ id }, '', pageLink(id));
  tree.value?.select(id);
}

function onPopState() {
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
      <PageTree ref="tree" @open="open" />
    </aside>
    <div class="al-work" :class="'is-preview-' + (state.currentId ? state.preview : 'off')">
      <div class="al-main">
        <PageEditor v-if="state.currentId" ref="editor" :id="state.currentId" @navigate="open" @saved="(node) => tree?.update(node)" />
        <template v-else>
          <h1 class="al-visually-hidden">Pages</h1>
          <p class="al-empty">Select a page in the tree.</p>
        </template>
      </div>
      <PreviewPane v-if="state.currentId && state.preview !== 'off' && state.previewUrl" />
    </div>
  </div>
</template>
