<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { boot, pageLink, state, withLocale, writePref } from './api.js';
import PagesSection from './sections/PagesSection.vue';
import FormSection from './sections/FormSection.vue';

const section = ref(null);
const current = ref(fromLocation());

const menuItem = computed(() => boot.menu?.find((item) => item.segment === current.value && item.kind !== 'external') || null);

/** Section segment from the URL: /admin/settings → "settings". */
function fromLocation() {
  const locale = new URLSearchParams(window.location.search).get('l');
  if (locale && boot.locales?.some((item) => item.code === locale)) {
    state.locale = locale;
  }
  const rest = window.location.pathname.slice(boot.base.length).replace(/^\/+/, '');
  return rest.split('/')[0] || null;
}

function confirmLeave() {
  return !section.value?.dirty || window.confirm('Discard unsaved changes?');
}

function go(item, event) {
  if (item.kind === 'external' || event.metaKey || event.ctrlKey || event.shiftKey) {
    return;
  }
  event.preventDefault();
  if (item.segment === current.value || !confirmLeave()) {
    return;
  }
  state.currentId = null;
  current.value = item.segment;
  window.history.pushState({}, '', withLocale(item.link));
  // Move focus to the new content like a page load would (screen readers, keyboard).
  requestAnimationFrame(() => document.getElementById('al-content')?.focus());
}

function changeLocale(event) {
  if (!confirmLeave()) {
    event.target.value = state.locale;
    return;
  }
  state.locale = event.target.value;
  const url = state.currentId ? pageLink(state.currentId) : withLocale(window.location.pathname);
  window.history.replaceState(window.history.state, '', url);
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
  current.value = fromLocation();
}

function onBeforeUnload(event) {
  if (section.value?.dirty) {
    event.preventDefault();
  }
}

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
  <!-- "cms": the class Silverstripe's Behat steps look for ("I should see the CMS"). -->
  <div class="al-app cms">
    <a class="al-skip" href="#al-content">Skip to main content</a>
    <header class="al-topbar">
      <strong class="al-brand">{{ boot.siteTitle }}</strong>
      <span class="al-spacer"></span>
      <label v-if="boot.locales?.length" class="al-locale">
        <span class="al-visually-hidden">Locale</span>
        <select :value="state.locale" @change="changeLocale">
          <option v-for="locale in boot.locales" :key="locale.code" :value="locale.code">{{ locale.title }}</option>
        </select>
      </label>
      <template v-if="menuItem?.kind === 'pages'">
        <div class="al-segments al-segments--small" role="group" aria-label="Preview">
          <button v-for="[mode, label] in [['off', 'Editor'], ['split', 'Split'], ['only', 'Preview']]" :key="mode" type="button" :aria-pressed="state.preview === mode" :class="{ 'is-active': state.preview === mode }" @click="setPreview(mode)">{{ label }}</button>
        </div>
        <div v-if="state.preview !== 'off'" class="al-segments al-segments--small" role="group" aria-label="Device width">
          <button v-for="[device, label] in [['desktop', 'Desktop'], ['tablet', 'Tablet'], ['mobile', 'Mobile']]" :key="device" type="button" :aria-pressed="state.device === device" :class="{ 'is-active': state.device === device }" @click="setDevice(device)">{{ label }}</button>
        </div>
      </template>
      <a v-if="!boot.takeover" class="al-link" :href="withLocale(boot.classicAdmin)">Classic admin</a>
      <span v-if="boot.member" class="al-member">{{ boot.member }}</span>
      <a v-if="boot.logout" class="al-link" :href="boot.logout">Log out</a>
    </header>
    <nav class="al-nav" aria-label="Main menu">
      <ul>
        <li v-for="item in boot.menu" :key="item.code">
          <a
            :href="withLocale(item.link)"
            class="al-nav__link"
            :class="{ 'is-active': item.segment === current && item.kind !== 'external' }"
            :aria-current="item.segment === current && item.kind !== 'external' ? 'page' : null"
            @click="go(item, $event)"
          >
            <span class="al-nav__icon" :class="item.icon" aria-hidden="true"></span>
            <span class="al-nav__title">{{ item.title }}</span>
          </a>
        </li>
      </ul>
    </nav>
    <main id="al-content" class="al-content" tabindex="-1">
      <PagesSection v-if="menuItem?.kind === 'pages'" ref="section" />
      <FormSection v-else-if="menuItem?.kind === 'form'" :key="menuItem.segment" ref="section" :segment="menuItem.segment" />
      <p v-else class="al-empty">This section is not available.</p>
    </main>
  </div>
</template>
