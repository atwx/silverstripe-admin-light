<script setup>
import { computed, provide, reactive, ref, watch } from 'vue';
import { adminLink, boot, get, navigate, post, showToast, state } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from '../components/FieldNodes.vue';
import UnsavedNotice from '../components/UnsavedNotice.vue';

/**
 * A ModelAdmin-like section (Security, ModelAdmins): the list form with its
 * data tables, and the record forms of GridFieldDetailForm, nested as deep as
 * the classic admin allows. The path is the classic URL without "admin/":
 *   security/users
 *   security/groups/EditForm/field/groups/item/3
 *   security/groups/EditForm/field/groups/item/3/ItemEditForm/field/Members/item/1
 *
 * Table states (search, sort, page) are kept per GridField name while the
 * section is open and sent with every request, so record navigation
 * (previous/next) follows the list as it is shown.
 */
const props = defineProps({ path: { type: String, required: true } });

const payload = ref(null);
const formEl = ref(null);
const loading = ref(false);
const busy = ref('');
const error = ref('');
const message = ref(null);
const loadKey = ref(0);
// Table states per GridField name. Kept in sessionStorage per section, so a
// search survives leaving the section and browser back/forward (per tab).
// Scoped to the login session (its security token): a new login starts unfiltered.
const storageKey = `al-grid-state:${boot.securityID}:${props.path.split('/')[0]}`;
function readState() {
  try {
    return JSON.parse(window.sessionStorage.getItem(storageKey) || '{}') || {};
  } catch {
    return {};
  }
}
const gridState = reactive(readState());
watch(gridState, (value) => {
  try {
    window.sessionStorage.setItem(storageKey, JSON.stringify(value));
  } catch {
    // Storage unavailable: the state just lives while the section is open.
  }
}, { deep: true });
// Message of the last action, shown by the form we navigate to (e.g. after "Create").
let carryMessage = null;
const form = useFormState();
provideFormState(form);
// The form's main tab bar goes to the header (as in the classic admin).
const headerTabsId = `al-header-tabs-${Math.random().toString(36).slice(2, 8)}`;
provide('headerTabs', `#${headerTabsId}`);

const dirty = computed(() => payload.value?.kind === 'item' && form.dirty.value);
defineExpose({ dirty });

const isItem = computed(() => payload.value?.kind === 'item');
const tabs = computed(() => payload.value?.section?.tabs || []);
const crumbs = computed(() => payload.value?.breadcrumbs || []);
// The list (or parent record) of a record form.
const backPath = computed(() => (isItem.value
  ? payload.value.path.replace(/\/(EditForm|ItemEditForm)\/field\/[\w-]+\/item\/[^/]+$/, '')
  : null));
const formId = computed(() => (isItem.value ? 'Form_ItemEditForm' : 'Form_EditForm'));

function params() {
  return { path: props.path, state: JSON.stringify(gridState) };
}

provide('reloadForm', () => load());

// Data tables read and update their state here and navigate through the shell.
provide('dataTables', {
  state: gridState,
  setState(name, value) {
    gridState[name] = value;
  },
  // A table changed records (row action): the form around it may show them too.
  changed() {},
});

function apply(data) {
  payload.value = data;
  // The list page of the record shown (after previous/next across pages).
  const list = data.nav?.list;
  if (list) {
    gridState[list.grid] = { ...(gridState[list.grid] || {}), page: list.page };
  }
  form.apply(data);
  error.value = form.generalError.value;
  loadKey.value++;
}

let loadNo = 0;
async function load() {
  const no = ++loadNo;
  loading.value = true;
  error.value = '';
  try {
    const data = await get('/form', params());
    if (no !== loadNo) {
      return;
    }
    message.value = data.formMessage || carryMessage;
    carryMessage = null;
    apply(data);
    // Canonical path (e.g. "security" → "security/users"): keep the URL in sync.
    if (data.path && data.path !== props.path.replace(/\/edit$/, '') && props.path.split('/').length < 2) {
      // The payload already is that path's form: no second request for it.
      canonicalPath = data.path;
      navigate(data.path, { force: true, replace: true });
    }
  } catch (e) {
    if (no === loadNo) {
      payload.value = null;
      error.value = e.message;
    }
  } finally {
    if (no === loadNo) {
      loading.value = false;
    }
  }
}

// Confirmations as in the classic admin.
const CONFIRM = {
  doDelete: 'Are you sure you want to delete this record?',
  doArchive: 'Are you sure you want to archive this record?',
  doUnpublish: 'Are you sure you want to remove this record from the published site?',
};
const mainActions = computed(() => (payload.value?.actions || []).filter((a) => !a.group));
const actionGroups = computed(() => {
  const groups = {};
  (payload.value?.actions || []).filter((a) => a.group).forEach((a) => { (groups[a.group] ||= []).push(a); });
  return groups;
});
const openGroup = ref(null);

async function submit(action) {
  if (busy.value || !action) {
    return;
  }
  if (CONFIRM[action] && !window.confirm(CONFIRM[action])) {
    return;
  }
  busy.value = action;
  error.value = '';
  message.value = null;
  try {
    const data = await post('/form', form.payload({ _action: action }, formEl.value), params());
    if (data.toast) {
      showToast(data.toast, 'success');
    }
    if (data.redirect) {
      carryMessage = data.message || null;
      apply(data);
      navigate(data.redirect, { force: true, replace: !!data.path?.endsWith('/item/new') });
      return;
    }
    message.value = data.message || null;
    apply(data);
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = '';
  }
}

function go(path, event) {
  if (event && (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0)) {
    return;
  }
  event?.preventDefault();
  navigate(path);
}

const defaultAction = computed(() => (payload.value?.actions || []).find((a) => a.primary && !a.disabled)?.name
  || (payload.value?.actions || []).find((a) => a.name === 'doSave')?.name);

// Path the last load was redirected to (see load()), already loaded.
let canonicalPath = null;
watch(() => [props.path, state.locale], ([path], old) => {
  const same = canonicalPath === path && old && old[1] === state.locale;
  canonicalPath = null;
  if (!same) {
    load();
  }
}, { immediate: true });

// Dropdowns that open another list on change (the archive's content type):
// only a choice that differs from the loaded value navigates.
const navigators = computed(() => form.fields.value.filter((node) => node.navigateOnChange));
watch(() => navigators.value.map((node) => form.values[node.name]), (values) => {
  navigators.value.forEach((node, index) => {
    const value = values[index];
    if (value && String(value) !== String(node.value ?? '')) {
      navigate(node.navigateOnChange.replace(/\/+$/, '') + '/' + String(value).replace(/\\/g, '-'));
    }
  });
});
</script>

<template>
  <section class="al-editor al-model" :aria-busy="loading">
    <header v-if="payload" class="al-editor__header al-model__header">
      <!-- "breadcrumbs-wrapper": the class of the classic breadcrumbs (Behat steps use it). -->
      <nav v-if="isItem && crumbs.length" class="al-breadcrumbs breadcrumbs-wrapper" aria-label="Breadcrumbs">
        <ol>
          <li v-for="(crumb, index) in crumbs" :key="index">
            <a v-if="crumb.path && index < crumbs.length - 1" :href="adminLink(crumb.path)" @click="go(crumb.path, $event)">{{ crumb.title }}</a>
            <span v-else aria-current="page">{{ crumb.title }}</span>
            <!-- Status flags of the record (server markup: badge status-*). -->
            <span v-if="crumb.flags" class="al-flags" v-html="crumb.flags"></span>
          </li>
        </ol>
      </nav>
      <div class="al-editor__title">
        <a v-if="backPath" :href="adminLink(backPath)" class="al-btn al-btn--small toolbar__back-button" aria-label="Back to the list" title="Back to the list" @click="go(backPath, $event)">←</a>
        <h1>{{ isItem ? payload.title : payload.section.title }}</h1>
        <!-- Classes/IDs of the classic record navigation (Behat steps use them). -->
        <nav v-if="isItem && payload.nav" id="Form_ItemEditForm_PreviousAndNextGroup_Holder" class="al-record-nav" aria-label="Records">
          <component
            :is="payload.nav.prev ? 'a' : 'span'"
            :href="payload.nav.prev ? adminLink(payload.nav.prev) : null"
            class="al-btn al-btn--small action--previous"
            :class="{ disabled: !payload.nav.prev }"
            :aria-disabled="payload.nav.prev ? null : 'true'"
            aria-label="Go to previous record"
            title="Go to previous record"
            @click="payload.nav.prev && go(payload.nav.prev, $event)"
          >‹</component>
          <component
            :is="payload.nav.next ? 'a' : 'span'"
            :href="payload.nav.next ? adminLink(payload.nav.next) : null"
            class="al-btn al-btn--small action--next"
            :class="{ disabled: !payload.nav.next }"
            :aria-disabled="payload.nav.next ? null : 'true'"
            aria-label="Go to next record"
            title="Go to next record"
            @click="payload.nav.next && go(payload.nav.next, $event)"
          >›</component>
          <a v-if="payload.nav.add" :href="adminLink(payload.nav.add)" class="al-btn al-btn--small action--new" aria-label="Add new record" title="Add new record" @click="go(payload.nav.add, $event)">+</a>
        </nav>
      </div>
      <div :id="headerTabsId" class="al-header-tabs cms-content-header-tabs"></div>
      <nav v-if="!isItem && tabs.length" class="al-model-tabs ui-tabs-nav" aria-label="Models">
        <a
          v-for="tab in tabs"
          :key="tab.path"
          :href="adminLink(tab.path)"
          :class="['al-model-tabs__link', `tab-${tab.path.split('/').pop()}`, { 'is-active': tab.current }]"
          :aria-current="tab.current ? 'page' : null"
          @click="go(tab.path, $event)"
        >{{ tab.title }}</a>
      </nav>
    </header>

    <!-- ID of the classic form error message (Behat). -->
    <p v-if="error" :id="`${formId}_error`" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <form
      ref="formEl"
      v-if="payload"
      :id="formId"
      class="al-form"
      :class="{ 'is-loading': loading, changed: dirty }"
      novalidate
      @submit.prevent="submit(defaultAction)"
    >
      <!-- "message": the class of classic form messages (Behat: I should see a "…" message);
           inside the form like there, outside its fieldset. -->
      <div v-if="message" class="message al-alert" :class="[message.type, message.type === 'good' ? 'al-alert--ok' : 'al-alert--error']" role="status" v-html="message.text"></div>
      <fieldset class="al-form__fields">
        <FieldNodes :key="loadKey" :nodes="form.fields.value" />
      </fieldset>
    </form>
    <p v-else-if="loading" class="al-empty">Loading…</p>

    <footer v-if="payload && payload.actions.length" class="al-actions btn-toolbar">
      <button
        v-for="action in mainActions"
        :id="`${formId}_action_${action.name}`"
        :key="action.name"
        type="button"
        class="al-btn"
        :class="{ 'al-btn--primary': action.primary, 'al-btn--danger': action.name === 'doDelete' }"
        :disabled="!!busy || action.disabled"
        :readonly="action.readonly || null"
        @click="submit(action.name)"
      >
        <!-- Classic icons: tick while saved, save while there are changes. -->
        <span v-if="action.name === 'doSave'" class="al-btn__icon" :class="dirty ? 'font-icon-save' : 'font-icon-tick'" aria-hidden="true"></span>
        <!-- The server says "Saved" for a clean record; with changes it is "Save". -->
        {{ action.name === 'doSave' && dirty && action.title === 'Saved' ? 'Save' : action.title }}
      </button>
      <!-- Secondary actions ("More options": unpublish, archive …) in a menu. -->
      <div v-for="(group, title) in actionGroups" :key="title" class="al-actions__group">
        <button
          type="button"
          class="al-btn"
          :title="title"
          aria-haspopup="true"
          :aria-expanded="openGroup === title"
          @click="openGroup = openGroup === title ? null : title"
        >{{ title }}</button>
        <ul v-show="openGroup === title" class="al-actions__menu">
          <li v-for="action in group" :key="action.name">
            <button
              :id="`${formId}_action_${action.name}`"
              type="button"
              class="al-actions__menuitem"
              :disabled="!!busy || action.disabled"
        :readonly="action.readonly || null"
              @click="openGroup = null; submit(action.name)"
            >{{ action.title }}</button>
          </li>
        </ul>
      </div>
      <UnsavedNotice :dirty="dirty" />
    </footer>
  </section>
</template>
