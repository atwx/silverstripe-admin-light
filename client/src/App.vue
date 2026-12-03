<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { adminLink, boot, dismissToast, pageLink, state, toasts, withLocale, writePref } from './api.js';
import PagesSection from './sections/PagesSection.vue';
import FormSection from './sections/FormSection.vue';
import ModelSection from './sections/ModelSection.vue';
import ReportSection from './sections/ReportSection.vue';
import FilesSection from './sections/FilesSection.vue';
import LoginDialog from './components/LoginDialog.vue';

const section = ref(null);
// Path below the admin base, e.g. "security/users/EditForm/field/users/item/3".
const route = ref('');
const current = ref(fromLocation());

const menuItem = computed(() => boot.menu?.find((item) => item.segment === current.value && item.kind !== 'external')
  // Sections without a menu item (my profile)
  || (boot.sections?.[current.value] ? { segment: current.value, kind: boot.sections[current.value], link: `${boot.base}/${current.value}` } : null));

/** Section segment from the URL: /admin/settings → "settings". */
function fromLocation() {
  const locale = new URLSearchParams(window.location.search).get('l');
  if (locale && boot.locales?.some((item) => item.code === locale)) {
    state.locale = locale;
  }
  const rest = window.location.pathname.slice(boot.base.length).replace(/^\/+/, '').replace(/\/+$/, '');
  route.value = rest;
  return rest.split('/')[0] || null;
}

// Same wording as the classic admin (its Behat features check the text).
const LEAVE_MESSAGE = 'Are you sure you want to navigate away from this page?\n\n'
  + 'WARNING: Your changes have not been saved.\n\n'
  + 'Press OK to continue, or Cancel to stay on the current page.';

function confirmLeave() {
  return !section.value?.dirty || window.confirm(LEAVE_MESSAGE);
}

function focusContent() {
  requestAnimationFrame(() => document.getElementById('al-content')?.focus());
}

/** Navigation requested by a section or field module (see navigate() in api.js). */
function onNavigate(event) {
  const { path, force, replace } = event.detail;
  if (!force && !confirmLeave()) {
    return;
  }
  const clean = String(path).replace(/^\/+/, '').replace(/\/+$/, '');
  window.history[replace ? 'replaceState' : 'pushState']({}, '', adminLink(clean));
  route.value = clean;
  current.value = clean.split('/')[0] || null;
  // A replaced entry is the same view (e.g. canonical URL): keep the focus.
  // "focus: false": the section moves the focus itself.
  if (!replace && event.detail.focus !== false) {
    focusContent();
  }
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
  route.value = item.segment;
  window.history.pushState({}, '', withLocale(item.link));
  // Move focus to the new content like a page load would (screen readers, keyboard).
  focusContent();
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

// Also as the legacy property: some browsers only prompt for it.
window.onbeforeunload = () => (section.value?.dirty ? 'You have unsaved changes.' : undefined);

function onBeforeUnload(event) {
  if (section.value?.dirty) {
    event.preventDefault();
    // A non-empty returnValue is what makes some browsers prompt.
    event.returnValue = 'You have unsaved changes.';
  }
}

onMounted(() => {
  window.addEventListener('popstate', onPopState);
  window.addEventListener('beforeunload', onBeforeUnload);
  window.addEventListener('admin-light:navigate', onNavigate);
});
onBeforeUnmount(() => {
  window.removeEventListener('admin-light:navigate', onNavigate);
  window.removeEventListener('popstate', onPopState);
  window.removeEventListener('beforeunload', onBeforeUnload);
});
</script>

<template>
  <!-- "cms": the class Silverstripe's Behat steps look for ("I should see the CMS"). -->
  <div class="al-app cms">
    <!-- Class names of the classic skip link and target (Behat accessibility steps). -->
    <a class="al-skip cms-container-skip-link" href="#al-content">Skip main navigation</a>
    <header class="al-topbar">
      <a class="al-brand cms-sitename__title" :href="withLocale(boot.base)">{{ boot.siteTitle }}</a>
      <span class="al-spacer"></span>


      <a v-if="!boot.takeover" class="al-link" :href="withLocale(boot.classicAdmin)">Classic admin</a>
      <a v-if="boot.member && boot.profile" class="al-link al-member cms-login-status__profile-link" :href="withLocale(boot.profile)" :aria-current="current === 'myprofile' ? 'page' : null" @click="go({ segment: 'myprofile', kind: 'form', link: boot.profile }, $event)">{{ boot.member }}</a>
      <span v-else-if="boot.member" class="al-member">{{ boot.member }}</span>
      <a v-if="boot.logout" class="al-link cms-login-status__logout-link" :href="boot.logout">Log out</a>
      <template v-if="menuItem?.kind === 'pages'">
        <div class="al-segments al-segments--small" role="group" aria-label="Preview">
          <button v-for="[mode, label] in [['off', 'Editor'], ['split', 'Split'], ['only', 'Preview']]" :key="mode" type="button" :aria-pressed="state.preview === mode" :class="{ 'is-active': state.preview === mode }" @click="setPreview(mode)">{{ label }}</button>
        </div>
        <div v-if="state.preview !== 'off'" class="al-segments al-segments--small" role="group" aria-label="Device width">
          <button v-for="[device, label] in [['desktop', 'Desktop'], ['tablet', 'Tablet'], ['mobile', 'Mobile']]" :key="device" type="button" :aria-pressed="state.device === device" :class="{ 'is-active': state.device === device }" @click="setDevice(device)">{{ label }}</button>
        </div>
      </template>
      <label v-if="boot.locales?.length" class="al-locale">
        <span class="al-visually-hidden">Locale</span>
        <select :value="state.locale" @change="changeLocale">
          <option v-for="locale in boot.locales" :key="locale.code" :value="locale.code">{{ locale.title }}</option>
        </select>
      </label>
    </header>
    <!-- "cms-menu": ID of the classic menu (Behat: I should see the admin menu). -->
    <nav id="cms-menu" class="al-nav" aria-label="Main menu">
      <ul>
        <li v-for="item in boot.menu" :key="item.code">
          <a
            :href="withLocale(item.link)"
            class="al-nav__link"
            :title="item.title"
            :class="{ 'is-active': item.segment === current && item.kind !== 'external' }"
            :aria-current="item.segment === current && item.kind !== 'external' ? 'page' : null"
            @click="go(item, $event)"
          >
            <img v-if="item.iconUrl && !item.icon" class="al-nav__icon al-nav__icon--image" :src="item.iconUrl" alt="">
            <span v-else class="al-nav__icon" :class="item.icon || 'font-icon-circle-star'" aria-hidden="true"></span>
            <span class="al-nav__title">{{ item.title }}</span>
          </a>
        </li>
      </ul>
    </nav>
    <main id="al-content" class="al-content cms-container-skip-link-target" tabindex="-1">
      <PagesSection v-if="menuItem?.kind === 'pages'" ref="section" />
      <FormSection v-else-if="menuItem?.kind === 'form'" :key="menuItem.segment" ref="section" :segment="menuItem.segment" />
      <ModelSection v-else-if="menuItem?.kind === 'model'" :key="menuItem.segment" ref="section" :path="route" />
      <FilesSection v-else-if="menuItem?.kind === 'files'" :key="menuItem.segment" ref="section" :path="route" />
      <ReportSection v-else-if="menuItem?.kind === 'report'" :key="menuItem.segment" ref="section" :path="route" />
      <p v-else class="al-empty">This section is not available.</p>
    </main>
    <!-- Class names of the classic admin's toasts (Behat steps look for them). -->
    <div class="toasts al-toasts" role="status" aria-live="polite">
      <div v-for="toast in toasts" :key="toast.id" class="toast" :class="`toast--${toast.type}`">
        <span class="toast__content">{{ toast.text }}</span>
        <!-- "toast__actions/toast__action": classes of the classic toast buttons (Behat). -->
        <span v-if="toast.actions?.length" class="toast__actions">
          <button v-for="action in toast.actions" :key="action.label" type="button" class="toast__action" @click="dismissToast(toast.id); action.run()">{{ action.label }}</button>
        </span>
        <button type="button" class="toast__close" aria-label="Close" @click="dismissToast(toast.id)">×</button>
      </div>
    </div>
    <LoginDialog />
  </div>
</template>
