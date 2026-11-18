<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { boot, pageLink, state, withLocale, writePref } from './api.js';
import PageTree from './components/PageTree.vue';
import PageEditor from './components/PageEditor.vue';
import PreviewPane from './components/PreviewPane.vue';

const tree = ref(null);
const editor = ref(null);

function fromLocation() {
  const match = window.location.pathname.match(/\/pages\/edit\/(\d+)/);
  const locale = new URLSearchParams(window.location.search).get('l');
  if (locale && boot.locales?.some((item) => item.code === locale)) {
    state.locale = locale;
  }
  return match ? Number(match[1]) : null;
}

function confirmLeave() {
  return !editor.value?.dirty || window.confirm('Discard unsaved changes?');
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

function changeLocale(event) {
  if (!confirmLeave()) {
    event.target.value = state.locale;
    return;
  }
  state.locale = event.target.value;
  window.history.replaceState({ id: state.currentId }, '', state.currentId ? pageLink(state.currentId) : `${boot.base}?l=${state.locale}`);
}

function setPreview(mode) {
  state.preview = mode;
  writePref('preview', mode);
}

function setDevice(device) {
  state.device = device;
  writePref('device', device);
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

function onBeforeUnload(event) {
  if (editor.value?.dirty) {
    event.preventDefault();
  }
}

state.currentId = fromLocation();
onMounted(() => {
  window.addEventListener('popstate', onPopState);
  window.addEventListener('beforeunload', onBeforeUnload);
  window.addEventListener('admin-light:open', onOpenPage);
});
onBeforeUnmount(() => {
  window.removeEventListener('popstate', onPopState);
  window.removeEventListener('beforeunload', onBeforeUnload);
  window.removeEventListener('admin-light:open', onOpenPage);
});
</script>

<template>
  <div class="al-app">
    <header class="al-topbar">
      <strong class="al-brand">{{ boot.siteTitle }}</strong>
      <span class="al-brand__sub">Admin Light</span>
      <span class="al-spacer"></span>
      <label v-if="boot.locales?.length" class="al-locale">
        <span class="al-visually-hidden">Locale</span>
        <select :value="state.locale" @change="changeLocale">
          <option v-for="locale in boot.locales" :key="locale.code" :value="locale.code">{{ locale.title }}</option>
        </select>
      </label>
      <div class="al-segments al-segments--small" role="group" aria-label="Preview">
        <button v-for="[mode, label] in [['off', 'Editor'], ['split', 'Split'], ['only', 'Preview']]" :key="mode" type="button" :aria-pressed="state.preview === mode" :class="{ 'is-active': state.preview === mode }" @click="setPreview(mode)">{{ label }}</button>
      </div>
      <div v-if="state.preview !== 'off'" class="al-segments al-segments--small" role="group" aria-label="Device width">
        <button v-for="[device, label] in [['desktop', 'Desktop'], ['tablet', 'Tablet'], ['mobile', 'Mobile']]" :key="device" type="button" :aria-pressed="state.device === device" :class="{ 'is-active': state.device === device }" @click="setDevice(device)">{{ label }}</button>
      </div>
      <a class="al-link" :href="withLocale(boot.classicAdmin)">Classic admin</a>
      <span v-if="boot.member" class="al-member">{{ boot.member }}</span>
    </header>
    <aside class="al-sidebar" aria-label="Pages">
      <PageTree ref="tree" @open="open" />
    </aside>
    <div class="al-work" :class="'is-preview-' + (state.currentId ? state.preview : 'off')">
      <main class="al-main">
        <PageEditor v-if="state.currentId" ref="editor" :id="state.currentId" @navigate="open" @saved="(node) => tree?.update(node)" />
        <p v-else class="al-empty">Select a page in the tree.</p>
      </main>
      <PreviewPane v-if="state.currentId && state.preview !== 'off' && state.previewUrl" />
    </div>
  </div>
</template>
