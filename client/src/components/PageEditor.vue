<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { boot, draftChanged, get, post, pageLink, showToast, state, withLocale } from '../api.js';
import { createSubforms, provideFormState, useFormState } from '../form-state.js';
import UnsavedNotice from './UnsavedNotice.vue';
import FieldNodes from './FieldNodes.vue';
import HistoryViewer from './HistoryViewer.vue';

const props = defineProps({ id: { type: Number, required: true } });
const emit = defineEmits(['saved', 'navigate']);

const payload = ref(null);
const formEl = ref(null);
const which = ref('content');
const loading = ref(false);
const busy = ref('');
const error = ref('');
const notice = ref('');
const form = useFormState();
const subforms = createSubforms();
// Bumped after every successful save; nested editors refresh their state.
const savedAt = ref(0);
// Changes when another record, locale or form is loaded (not after a save):
// field components read their server data once, so they are rebuilt then.
const loadKey = ref(0);

const record = computed(() => payload.value?.record || null);
provideFormState(form);
provide('record', record);
provide('subforms', subforms);
provide('savedAt', savedAt);

const dirty = computed(() => form.dirty.value || subforms.dirty);
defineExpose({ dirty });

function apply(data) {
  payload.value = data;
  state.previewUrl = data.record?.previewLink || null;
  form.apply(data);
  error.value = form.generalError.value;
}

async function load() {
  loading.value = true;
  error.value = '';
  notice.value = '';
  try {
    apply(await get(`/record/${props.id}`, { form: which.value }));
    loadKey.value++;
  } catch (e) {
    payload.value = null;
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

// Confirmations of the classic page actions.
const CONFIRM = {
  unpublish: 'Are you sure you want to remove your page from the published site?\n\nThis page will remain on the draft site.',
  archive: 'Are you sure you want to archive this page and all of its children pages?\n\nThis page and all of its children pages will be unpublished and sent to the archive.',
  restore: 'Are you sure you want to restore this page from archive?',
  rollback: 'Are you sure you want to roll back to this version?',
};
const mainActions = computed(() => (payload.value?.actions || []).filter((a) => !a.group));
const moreActions = computed(() => (payload.value?.actions || []).filter((a) => a.group));
const moreOpen = ref(false);

/** "Saved"/"Published" describe a clean page; with changes they become verbs. */
function actionLabel(action) {
  if (dirty.value && action.title === 'Saved') {
    return 'Save';
  }
  if (dirty.value && action.title === 'Published') {
    return 'Publish';
  }
  return action.title;
}

async function runAction(action) {
  moreOpen.value = false;
  if (action === 'save' || action === 'publish') {
    submit(action);
    return;
  }
  const confirmKey = Object.keys(CONFIRM).find((key) => action === key || action.startsWith(key));
  if (confirmKey && !window.confirm(CONFIRM[confirmKey])) {
    return;
  }
  busy.value = action;
  error.value = '';
  try {
    const data = await post(`/record/${props.id}`, { _action: action, form: which.value });
    showToast(data.toast, 'success');
    if (data.deleted) {
      payload.value = null;
      emit('saved', null);
      return;
    }
    apply(data);
    loadKey.value++;
    draftChanged();
    emit('saved', data.node);
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = '';
  }
}

async function submit(action) {
  if (busy.value) {
    return;
  }
  busy.value = action;
  notice.value = '';
  error.value = '';
  try {
    // Blocks first: publishing the page publishes what they saved.
    if (!(await subforms.saveAll())) {
      error.value = 'A block could not be saved, please check it.';
      return;
    }
    const data = await post(`/record/${props.id}`, form.payload({ _action: action, form: which.value }, formEl.value));
    apply(data);
    if (!data.errors) {
      notice.value = data.message || '';
      showToast(data.toast, 'success');
      savedAt.value = Date.now();
      draftChanged();
      emit('saved', data.node);
    }
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = '';
  }
}

function switchForm(name) {
  if (name === which.value) {
    return;
  }
  if (dirty.value && !window.confirm('Discard unsaved changes?')) {
    return;
  }
  which.value = name;
  // The history loads its own data.
  if (name !== 'history') {
    load();
  }
}

/**
 * After a revert the history stays open (with its message); the header (title,
 * state) and the content form follow the reverted draft.
 */
async function onReverted() {
  try {
    apply(await get(`/record/${props.id}`, { form: 'content' }));
    loadKey.value++;
  } catch (e) {
    error.value = e.message;
  }
}

const FORM_TABS = [
  { name: 'content', title: 'Content' },
  { name: 'settings', title: 'Settings' },
  { name: 'history', title: 'History' },
];

/** Keyboard model of the Content/Settings tabs (automatic activation). */
async function onFormTabKeydown(event) {
  const keys = { ArrowRight: 1, ArrowLeft: -1, Home: 'first', End: 'last' };
  if (!(event.key in keys)) {
    return;
  }
  event.preventDefault();
  const index = FORM_TABS.findIndex((tab) => tab.name === which.value);
  const move = keys[event.key];
  let next;
  if (move === 'first') {
    next = 0;
  } else if (move === 'last') {
    next = FORM_TABS.length - 1;
  } else {
    next = (index + move + FORM_TABS.length) % FORM_TABS.length;
  }
  switchForm(FORM_TABS[next].name);
  await nextTick();
  document.getElementById(`al-form-tab-${which.value}`)?.focus();
}

function onKey(event) {
  if ((event.ctrlKey || event.metaKey) && event.key === 's') {
    event.preventDefault();
    if (record.value?.canEdit && which.value !== 'history') {
      submit('save');
    }
  }
}

watch(() => [props.id, state.locale], load);
onMounted(() => {
  load();
  window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
  <section class="al-editor" :aria-busy="loading">
    <header v-if="record" class="al-editor__header">
      <nav class="al-crumbs" aria-label="Breadcrumbs">
        <template v-for="(item, i) in record.path.slice(0, -1)" :key="item.id">
          <a :href="pageLink(item.id)" @click.prevent="emit('navigate', item.id)">{{ item.title }}</a>
          <span v-if="i < record.path.length - 2" aria-hidden="true"> / </span>
        </template>
      </nav>
      <div class="al-editor__title">
        <h1>{{ record.title }}</h1>
        <span class="al-type">{{ record.type }}</span>
        <span v-for="flag in record.flags" :key="flag.key" class="al-badge" :class="'al-badge--' + flag.key" :title="flag.title">{{ flag.text }}</span>
        <!-- Before the Content/Settings tabs, so these sit right above the form in the focus order. -->
        <span class="al-editor__links">
          <a class="al-link" :href="record.link" target="_blank" rel="noopener">View page</a>
          <!-- With take_over_admin the classic page editor is no longer reachable. -->
          <a v-if="!boot.takeover" class="al-link" :href="withLocale(record.classicLink)">Classic admin</a>
        </span>
      </div>
      <div class="al-editor__switch">
        <!-- "cms-content-header-tabs": the classic Content/Settings switch (Behat). -->
        <!-- ARIA tabs: arrow keys, Home and End switch; only the active one is in the tab order.
             "cms-tabset-nav-primary"/"nav-item": classes of the classic primary tabs (Behat). -->
        <div class="al-segments cms-content-header-tabs cms-tabset-nav-primary" role="tablist" aria-label="Page editor" @keydown="onFormTabKeydown">
          <button
            v-for="tab in FORM_TABS"
            :key="tab.name"
            :id="`al-form-tab-${tab.name}`"
            type="button"
            role="tab"
            class="nav-item"
            aria-controls="al-form-panel"
            :aria-selected="which === tab.name"
            :tabindex="which === tab.name ? 0 : -1"
            :class="{ 'is-active': which === tab.name, active: which === tab.name }"
            @click="switchForm(tab.name)"
          >{{ tab.title }}</button>
        </div>
      </div>
    </header>

    <!-- ID of the classic form error message (Behat). -->
    <p v-if="error" :id="'Form_EditForm_error'" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <!-- The panel of the tabs above: it holds the form or the history, so the
         tabs' aria-controls always points to an element that exists. -->
    <div id="al-form-panel" class="al-editor__panel" role="tabpanel" :aria-labelledby="`al-form-tab-${which}`">
      <HistoryViewer v-if="which === 'history'" :id="props.id" @reverted="onReverted" />
      <form v-else-if="payload" ref="formEl" id="Form_EditForm" class="al-form" :class="{ 'is-loading': loading, changed: dirty }" novalidate @submit.prevent="submit('save')">
        <FieldNodes :key="loadKey" :nodes="form.fields.value" />
      </form>
      <p v-else-if="loading" class="al-empty">Loading…</p>
    </div>

    <footer v-if="record && which !== 'history'" class="al-actions btn-toolbar">
      <button
        v-for="action in mainActions"
        :id="`Form_EditForm_action_${action.name}`"
        :key="action.name"
        type="button"
        class="al-btn"
        :class="{ 'al-btn--primary': action.primary }"
        :disabled="!!busy || action.disabled"
        :readonly="action.readonly || null"
        @click="runAction(action.name)"
      >{{ busy === action.name ? `${actionLabel(action)}…` : actionLabel(action) }}</button>
      <div v-if="moreActions.length || payload.moreInfo" class="al-actions__group">
        <button type="button" class="al-btn" title="More options" aria-haspopup="true" :aria-expanded="moreOpen" aria-controls="ActionMenus_MoreOptions" @click="moreOpen = !moreOpen">More options</button>
        <!-- ID of the classic menu (Behat); notes such as the publish state first. -->
        <div v-show="moreOpen" id="ActionMenus_MoreOptions" class="al-actions__menu">
          <div v-if="payload.moreInfo" class="al-actions__info" v-html="payload.moreInfo"></div>
          <button
            v-for="action in moreActions"
            :id="`Form_EditForm_action_${action.name}`"
            :key="action.name"
            type="button"
            class="al-actions__menuitem"
            :disabled="!!busy || action.disabled"
            @click="runAction(action.name)"
          >{{ action.title }}</button>
        </div>
      </div>
      <span v-if="!record.canEdit" class="al-hint">Read only</span>
      <UnsavedNotice :dirty="dirty" />
      <!-- Always rendered, so screen readers announce the message when it appears. -->
      <!-- Announced by the toast; this is the visual note next to the buttons. -->
      <span class="al-notice">{{ dirty ? '' : notice }}</span>
    </footer>
  </section>
</template>
