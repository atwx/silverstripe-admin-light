<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, provide, reactive, ref, watch } from 'vue';
import { boot, draftChanged, get, post, pageLink, showToast, state, withLocale } from '../api.js';
import { createSubforms, provideFormState, useFormState } from '../form-state.js';
import UnsavedNotice from './UnsavedNotice.vue';
import FieldNodes from './FieldNodes.vue';
import HistoryViewer from './HistoryViewer.vue';
import ActionButton from './ActionButton.vue';
import BatchDialog from './BatchDialog.vue';
import { icon } from '../icons.js';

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
// Active tab per tab set of the form; the tab row sets the root tab set's entry.
const activeTabs = reactive({});
// The tab row of the layout profile (PageEditorLayout); null keeps the classic structure.
// Kept while the history is shown (it has no payload of its own).
const layoutTabs = ref(null);
// With a tab row the form's root tab set has no tab bar of its own.
provideFormState(form, activeTabs, computed(() => !!layoutTabs.value));
provide('record', record);
provide('subforms', subforms);
provide('savedAt', savedAt);
// A nested editor changed the record's state on its own (e.g. published a block):
// header and actions follow, the form and its unsaved changes stay.
provide('recordChanged', async () => {
  try {
    const data = await get(`/record/${props.id}`, { form: which.value });
    if (payload.value) {
      payload.value = { ...payload.value, record: data.record, actions: data.actions, moreInfo: data.moreInfo, node: data.node };
      emit('saved', data.node);
    }
  } catch {
    // The state shown stays until the next save.
  }
});

const dirty = computed(() => form.dirty.value || subforms.dirty);
defineExpose({ dirty });

function apply(data) {
  payload.value = data;
  layoutTabs.value = data.layout?.tabs || null;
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

// Popup action (e.g. "Auto Translate") whose dialog is open.
const batchAction = ref(null);

async function runAction(action) {
  moreOpen.value = false;
  const popup = (payload.value?.actions || []).find((a) => a.name === action && a.modal);
  if (popup) {
    batchAction.value = popup;
    return;
  }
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

/** Shows another form (or the history), optionally at one of its root tabs. False when cancelled. */
function switchForm(name, tab = null) {
  if (name === which.value) {
    return true;
  }
  if (dirty.value && !window.confirm('Discard unsaved changes?')) {
    return false;
  }
  which.value = name;
  // The history loads its own data.
  if (name !== 'history') {
    if (tab) {
      // Both forms' root tab sets are called "Root".
      activeTabs[rootSet.value?.name || 'Root'] = tab;
    }
    load();
  }
  return true;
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

// The classic structure (layout profile "classic"): this switch above the form's own tabs.
const CLASSIC_TABS = [
  { key: 'content', title: 'Content', form: 'content', tab: null, menu: false },
  { key: 'settings', title: 'Settings', form: 'settings', tab: null, menu: false },
  { key: 'history', title: 'History', form: 'history', tab: null, menu: false },
];

const allTabs = computed(() => layoutTabs.value || CLASSIC_TABS);

const rootSet = computed(() => {
  const first = payload.value?.fields?.[0];
  return first?.kind === 'tabset' ? first : null;
});

/** The tab of the row that is shown: the form, and in it the root tab set's active tab. */
const activeKey = computed(() => {
  if (!layoutTabs.value || which.value === 'history') {
    return allTabs.value.find((tab) => tab.form === which.value)?.key;
  }
  const set = rootSet.value;
  const name = set && set.tabs.some((tab) => tab.name === activeTabs[set.name]) ? activeTabs[set.name] : set?.tabs[0]?.name;
  const tabs = allTabs.value.filter((tab) => tab.form === which.value);
  return (tabs.find((tab) => tab.tab === name) || tabs[0])?.key;
});

// Menu tabs sit in the row while they are shown.
const rowTabs = computed(() => allTabs.value.filter((tab) => !tab.menu || tab.key === activeKey.value));
const menuTabs = computed(() => allTabs.value.filter((tab) => tab.menu));
const tabMenuOpen = ref(false);
const tabMenuEl = ref(null);

/** "tab-Root_Main" for a form tab (the ID of the classic tab buttons), else by key. */
function tabDomId(tab) {
  return tab?.id ? `tab-${tab.id}` : `al-form-tab-${tab?.key}`;
}

const activeTab = computed(() => allTabs.value.find((tab) => tab.key === activeKey.value));
// The form's own tab panel when the active tab has one, else the editor panel below.
const panelInForm = computed(() => !!layoutTabs.value && !!tabNode(activeTab.value || {}));

function tabNode(tab) {
  return tab.form === which.value ? rootSet.value?.tabs.find((node) => node.name === tab.tab) : null;
}

function hasErrors(nodes) {
  return (nodes || []).some((node) => {
    if (node.tabs) {
      return node.tabs.some((tab) => hasErrors(tab.children));
    }
    if (node.children) {
      return hasErrors(node.children);
    }
    return !!(node.name && form.errors[node.name]);
  });
}

/** Error markers tell a form's tabs apart; a form with one tab needs none (as in the classic admin). */
function tabHasErrors(tab) {
  if (allTabs.value.filter((other) => other.form === tab.form).length < 2) {
    return false;
  }
  const node = tabNode(tab);
  return !!node && hasErrors(node.children);
}

/** Shows a tab of the row: another form loads, a tab of the shown form just switches. */
function selectTab(tab) {
  tabMenuOpen.value = false;
  if (tab.form !== which.value && !switchForm(tab.form, tab.tab)) {
    return;
  }
  if (tab.tab && rootSet.value && tab.form === which.value) {
    activeTabs[rootSet.value.name] = tab.tab;
  }
}

async function selectFromMenu(tab) {
  selectTab(tab);
  await nextTick();
  document.getElementById(tabDomId(tab))?.focus();
}

function onTabMenuOutside(event) {
  if (tabMenuOpen.value && !tabMenuEl.value?.contains(event.target)) {
    tabMenuOpen.value = false;
  }
  if (viewOpen.value && !viewMenuEl.value?.contains(event.target)) {
    viewOpen.value = false;
  }
}

// "View page" menu: the page on the site as draft or published version.
const viewOpen = ref(false);
const viewMenuEl = ref(null);

/** The page link (it may carry ?stage=Stage already) for the given stage. */
function stageLink(link, stage) {
  const url = new URL(link, window.location.origin);
  url.searchParams.set('stage', stage);
  return url.pathname + url.search + url.hash;
}

/** Keyboard model of the tab row (automatic activation). */
async function onFormTabKeydown(event) {
  const keys = { ArrowRight: 1, ArrowLeft: -1, Home: 'first', End: 'last' };
  if (!(event.key in keys)) {
    return;
  }
  event.preventDefault();
  const tabs = rowTabs.value;
  const index = tabs.findIndex((tab) => tab.key === activeKey.value);
  const move = keys[event.key];
  let next;
  if (move === 'first') {
    next = 0;
  } else if (move === 'last') {
    next = tabs.length - 1;
  } else {
    next = (index + move + tabs.length) % tabs.length;
  }
  selectTab(tabs[next]);
  await nextTick();
  document.getElementById(tabDomId(activeTab.value))?.focus();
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
  document.addEventListener('click', onTabMenuOutside);
});
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKey);
  document.removeEventListener('click', onTabMenuOutside);
});
</script>

<template>
  <section class="al-editor al-page-editor" :aria-busy="loading">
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
          <!-- The page on the site: draft (Stage) or published (Live), opened in a new tab. -->
          <span ref="viewMenuEl" class="al-viewmenu" @keydown.esc="viewOpen = false">
            <button type="button" class="al-link al-viewmenu__toggle" :aria-expanded="viewOpen" aria-controls="al-viewmenu-list" @click="viewOpen = !viewOpen">
              View page<span class="al-icon-wrap" aria-hidden="true" v-html="icon('chevron-down')"></span>
            </button>
            <ul v-show="viewOpen" id="al-viewmenu-list" class="al-viewmenu__list">
              <li><a :href="stageLink(record.link, 'Stage')" target="_blank" rel="noopener" @click="viewOpen = false">Stage</a></li>
              <li v-if="record.isPublished"><a :href="stageLink(record.link, 'Live')" target="_blank" rel="noopener" @click="viewOpen = false">Live</a></li>
            </ul>
          </span>
          <!-- With take_over_admin the classic page editor is no longer reachable. -->
          <a v-if="!boot.takeover" class="al-link" :href="withLocale(record.classicLink)">Classic admin</a>
        </span>
      </div>
      <div class="al-editor__switch">
        <!-- "cms-content-header-tabs": the classic Content/Settings switch (Behat). -->
        <!-- ARIA tabs: arrow keys, Home and End switch; only the active one is in the tab order.
             "cms-tabset-nav-primary"/"nav-item": classes of the classic primary tabs (Behat). -->
        <div class="al-segments cms-content-header-tabs cms-tabset-nav-primary" :class="{ 'al-segments--row': layoutTabs }">
          <div class="al-segments__tabs" role="tablist" aria-label="Page editor" @keydown="onFormTabKeydown">
            <!-- data-title: Silverstripe's own title of a renamed tab (the Behat layer finds it by either). -->
            <button
              v-for="tab in rowTabs"
              :key="tab.key"
              :id="tabDomId(tab)"
              type="button"
              role="tab"
              class="nav-item"
              :data-title="tab.sourceTitle || null"
              :aria-controls="tabNode(tab) ? tab.id : (tab.form === 'history' || !layoutTabs ? 'al-form-panel' : null)"
              :aria-selected="activeKey === tab.key"
              :tabindex="activeKey === tab.key ? 0 : -1"
              :class="[tab.extraClass, { 'is-active': activeKey === tab.key, active: activeKey === tab.key, 'is-menu-tab': tab.menu }]"
              @click="selectTab(tab)"
            >
              {{ tab.title }}
              <template v-if="tabHasErrors(tab)">
                <span class="al-tab__error" aria-hidden="true">!</span>
                <span class="al-visually-hidden"> (contains errors)</span>
              </template>
            </button>
          </div>
          <!-- The tabs the profile puts into a menu (history, dependent pages …); outside the
               tablist, which may only hold tabs. A chosen one joins the row while it is shown. -->
          <div v-if="menuTabs.length" ref="tabMenuEl" class="al-tabmenu" @keydown.esc="tabMenuOpen = false">
            <button
              type="button"
              class="al-tabmenu__toggle"
              :aria-expanded="tabMenuOpen"
              aria-controls="al-tabmenu-list"
              @click="tabMenuOpen = !tabMenuOpen"
            ><span aria-hidden="true">⋯</span><span class="al-visually-hidden">More tabs</span></button>
            <ul v-show="tabMenuOpen" id="al-tabmenu-list" class="al-tabmenu__list">
              <li v-for="tab in menuTabs" :key="tab.key">
                <button
                  type="button"
                  class="al-tabmenu__item"
                  :data-title="tab.sourceTitle || null"
                  :aria-current="activeKey === tab.key ? 'true' : null"
                  @click="selectFromMenu(tab)"
                >{{ tab.title }}</button>
              </li>
            </ul>
          </div>
        </div>
      </div>
    </header>

    <!-- ID of the classic form error message (Behat). -->
    <p v-if="error" :id="'Form_EditForm_error'" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <!-- The panel of the tabs above: it holds the form or the history, so the
         tabs' aria-controls always points to an element that exists. -->
    <div id="al-form-panel" class="al-editor__panel" :role="panelInForm ? null : 'tabpanel'" :aria-labelledby="panelInForm ? null : tabDomId(activeTab)">
      <HistoryViewer v-if="which === 'history'" :id="props.id" @reverted="onReverted" />
      <form v-else-if="payload" ref="formEl" id="Form_EditForm" class="al-form" :class="{ 'is-loading': loading, changed: dirty }" novalidate @submit.prevent="submit('save')">
        <FieldNodes :key="loadKey" :nodes="form.fields.value" />
      </form>
      <p v-else-if="loading" class="al-empty">Loading…</p>
    </div>

    <!-- In the bottom bar of the work area (PagesSection): full width under editor
         and preview, so the buttons keep their place when the preview opens. -->
    <Teleport defer to="#al-workbar-actions">
    <footer v-if="record && which !== 'history'" class="al-actions btn-toolbar">
      <ActionButton v-for="action in mainActions" :key="action.name" :action="action" id-prefix="Form_EditForm" :dirty="dirty" :busy="busy" @run="runAction" />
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
    </Teleport>
    <BatchDialog :action="batchAction" @close="batchAction = null" @done="load(); draftChanged()" />
  </section>
</template>
