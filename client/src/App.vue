<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { boot, pageLink, state, withLocale } from './api.js';
import PageTree from './components/PageTree.vue';
import PageEditor from './components/PageEditor.vue';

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

function onPopState() {
  state.currentId = fromLocation();
  tree.value?.select(state.currentId);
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
});
onBeforeUnmount(() => {
  window.removeEventListener('popstate', onPopState);
  window.removeEventListener('beforeunload', onBeforeUnload);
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
      <a class="al-link" :href="withLocale(boot.classicAdmin)">Classic admin</a>
      <span v-if="boot.member" class="al-member">{{ boot.member }}</span>
    </header>
    <aside class="al-sidebar" aria-label="Pages">
      <PageTree ref="tree" @open="open" />
    </aside>
    <main class="al-main">
      <PageEditor v-if="state.currentId" ref="editor" :id="state.currentId" @navigate="open" @saved="(node) => tree?.update(node)" />
      <p v-else class="al-empty">Select a page in the tree.</p>
    </main>
  </div>
</template>
