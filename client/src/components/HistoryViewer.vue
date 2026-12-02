<script setup>
import { computed, nextTick, onBeforeUnmount, provide, ref, watch } from 'vue';
import { get, post, showToast } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from './FieldNodes.vue';

/*
 * History of a versioned record (the classic history viewer): its versions,
 * newest first. A version opens with its fields (readonly) and the draft can be
 * reverted to it; in compare mode two versions are selected and their
 * differences shown (<del>/<ins>).
 *
 * Class names follow the classic viewer ("history-viewer__…"): the upstream
 * Behat steps find versions, columns and the compare notice by them.
 */
const props = defineProps({
  id: { type: Number, required: true },
  // Versioned DataObject class; empty for pages.
  recordClass: { type: String, default: '' },
});
const emit = defineEmits(['reverted']);

const versions = ref([]);
const canRevert = ref(false);
const loading = ref(false);
const error = ref('');
const message = ref('');
const busy = ref(false);

// Detail view of one version.
const shown = ref(null);
// Compare mode: the selected version numbers (at most two).
const compare = ref(false);
const selected = ref([]);
const formId = ref('');
const hasForm = ref(false);

const menuOpen = ref(false);
const menuButton = ref(null);
const compareCheckbox = ref(null);
const detailHeading = ref(null);
const listEl = ref(null);
let returnFocus = null;

const form = useFormState();
provideFormState(form);
// Readonly values as readonly inputs (like the classic version form).
provide('alReadonlyInputs', true);

const classParam = computed(() => (props.recordClass ? { class: props.recordClass.replace(/\\/g, '-') } : {}));

const locale = document.documentElement.lang || 'en-US';
const dateFormat = new Intl.DateTimeFormat(locale, { year: 'numeric', month: '2-digit', day: '2-digit' });
const timeFormat = new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit' });

/** Date and time like the classic viewer ("01/01/2100 12:00 AM"). */
function formatDate(value) {
  const date = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(date.getTime()) ? value : `${dateFormat.format(date)} ${timeFormat.format(date)}`;
}

/** The state of a version, in the words of the classic viewer. */
function stateLabel(version) {
  if (version.version === 1) {
    return 'Created';
  }
  if (version.published) {
    if (version.deleted) {
      return version.draft ? 'Archived' : 'Unpublished';
    }
    return 'Published';
  }
  return 'Saved';
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const data = await get(`/history/${props.id}`, classParam.value);
    versions.value = data.versions;
    canRevert.value = data.canRevert;
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function loadForm(params) {
  loading.value = true;
  error.value = '';
  try {
    const data = await get(`/history/${props.id}`, { ...classParam.value, ...params });
    form.apply(data);
    formId.value = data.formId;
    hasForm.value = true;
  } catch (e) {
    error.value = e.message;
    hasForm.value = false;
  } finally {
    loading.value = false;
  }
}

function clearForm() {
  hasForm.value = false;
  formId.value = '';
}

/** A version row was activated: open it, or (compare mode) select it. */
async function choose(version, event) {
  if (compare.value) {
    const list = selected.value.filter((no) => no !== version.version);
    if (list.length === selected.value.length) {
      list.push(version.version);
    }
    // Two versions at most: a third one replaces the second.
    selected.value = list.length > 2 ? [list[0], list[2]] : list;
    if (selected.value.length === 2) {
      await loadForm({ From: selected.value[0], To: selected.value[1] });
    } else {
      clearForm();
    }
    return;
  }
  returnFocus = event?.currentTarget?.querySelector('button') || null;
  message.value = '';
  await loadForm({ Version: version.version });
  if (hasForm.value) {
    shown.value = version;
    await nextTick();
    detailHeading.value?.focus();
  }
}

async function back() {
  shown.value = null;
  clearForm();
  await nextTick();
  (returnFocus?.isConnected ? returnFocus : listEl.value?.querySelector('button'))?.focus();
}

async function setCompare(on, preselect = []) {
  compare.value = on;
  selected.value = on ? preselect : [];
  shown.value = null;
  clearForm();
}

/** "Compare" in the detail view: compare mode with this version selected. */
async function compareFromDetail() {
  await setCompare(true, [shown.value.version]);
  await nextTick();
  listEl.value?.querySelector('.history-viewer__row--comparison-selected button')?.focus();
}

async function exitCompare() {
  await setCompare(false);
  await nextTick();
  menuButton.value?.focus();
}

// Actions menu ("Compare two versions"), a disclosure in the table header.
async function toggleMenu() {
  menuOpen.value = !menuOpen.value;
  if (menuOpen.value) {
    await nextTick();
    compareCheckbox.value?.focus();
  }
}

function closeMenu(focus = true) {
  if (!menuOpen.value) {
    return;
  }
  menuOpen.value = false;
  if (focus) {
    menuButton.value?.focus();
  }
}

function onDocumentClick(event) {
  if (menuOpen.value && !event.target.closest?.('.history-viewer__actions-dropdown')) {
    closeMenu(false);
  }
}
document.addEventListener('click', onDocumentClick);
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick));

const isLatest = computed(() => shown.value && shown.value.version === versions.value[0]?.version);

async function revert() {
  if (!shown.value || busy.value || isLatest.value) {
    return;
  }
  busy.value = true;
  const version = shown.value.version;
  try {
    const result = await post(`/history/${props.id}`, { Version: version }, classParam.value);
    shown.value = null;
    clearForm();
    await load();
    message.value = result.message;
    emit('reverted', version);
  } catch (e) {
    showToast(e.message, 'error');
  } finally {
    busy.value = false;
  }
}

watch(() => [props.id, props.recordClass], () => {
  shown.value = null;
  compare.value = false;
  selected.value = [];
  message.value = '';
  clearForm();
  load();
}, { immediate: true });
</script>

<template>
  <section class="history-viewer al-history" :aria-busy="loading">
    <div class="history-viewer__messages" role="status">
      <p v-if="message" class="al-alert al-alert--success">{{ message }}</p>
    </div>
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <div v-if="shown" class="history-viewer__version-detail">
      <div class="al-history__bar">
        <button type="button" class="al-btn al-btn--small" @click="back">← All versions</button>
        <h2 ref="detailHeading" tabindex="-1">Version #{{ shown.version }}</h2>
        <span class="al-hint">{{ stateLabel(shown) }} {{ formatDate(shown.lastEdited) }}<template v-if="shown.author"> · {{ shown.author }}</template></span>
        <span class="al-spacer"></span>
        <button type="button" class="al-btn al-btn--small history-viewer__compare-button" @click="compareFromDetail">Compare</button>
        <template v-if="canRevert">
          <span v-if="isLatest" id="history-viewer-revert-note" class="al-hint">Unavailable for the current version</span>
          <button
            type="button"
            class="al-btn al-btn--small al-btn--primary"
            :disabled="busy || isLatest"
            :aria-describedby="isLatest ? 'history-viewer-revert-note' : null"
            @click="revert"
          >{{ busy ? 'Revert in progress...' : 'Revert to this version' }}</button>
        </template>
      </div>
      <div v-if="hasForm" :id="formId" class="al-form">
        <FieldNodes :nodes="form.fields.value" />
      </div>
    </div>

    <template v-else>
      <div v-if="compare" class="history-viewer__compare-notice al-alert al-alert--info">
        <span class="notice-message"><strong>Compare mode</strong>: Select two versions</span>
        <button type="button" class="dismiss-button al-btn al-btn--small" @click="exitCompare">Exit</button>
      </div>

      <div v-if="versions.length" ref="listEl" class="history-viewer__list">
        <table class="history-viewer__table al-page-list__table" :class="{ 'history-viewer__table--compare': compare }">
          <caption class="al-visually-hidden">Versions</caption>
          <thead>
            <tr class="history-viewer__heading">
              <th scope="col" class="history-viewer__version-no">#</th>
              <th scope="col" class="history-viewer__version-state">Record</th>
              <th scope="col" class="history-viewer__author">Author</th>
              <th scope="col" class="history-viewer__actions">
                <span class="al-visually-hidden">Actions</span>
                <div class="history-viewer__actions-dropdown" @keydown.esc.stop="closeMenu()">
                  <button
                    ref="menuButton"
                    type="button"
                    class="btn al-btn al-btn--small al-btn--icon"
                    title="Compare mode"
                    aria-label="Compare mode"
                    :aria-expanded="menuOpen"
                    aria-controls="history-viewer-actions-menu"
                    @click="toggleMenu"
                  >
                    <svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="M2 4h7M12 4h2M2 12h2M7 12h7M10.5 2v4M5.5 10v4" stroke="currentColor" stroke-width="1.6" fill="none" stroke-linecap="round" /></svg>
                  </button>
                  <div v-if="menuOpen" id="history-viewer-actions-menu" class="history-viewer__actions-menu">
                    <label class="al-check">
                      <input id="history-viewer-compare-two" ref="compareCheckbox" type="checkbox" :checked="compare" @change="setCompare($event.target.checked)">
                      Compare two versions
                    </label>
                  </div>
                </div>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="version in versions"
              :key="version.version"
              class="history-viewer__row"
              :class="{ 'history-viewer__row--comparison-selected': selected.includes(version.version) }"
              @click="choose(version, $event)"
            >
              <td class="history-viewer__version-no">
                <button
                  type="button"
                  class="history-viewer__version-link"
                  :aria-label="compare ? `Select version ${version.version}` : `Go to version ${version.version}`"
                  :aria-pressed="compare ? selected.includes(version.version) : null"
                >{{ version.version }}</button>
              </td>
              <td class="history-viewer__version-state">
                {{ stateLabel(version) }} <small class="text-muted">{{ formatDate(version.lastEdited) }}</small>
                <span v-if="version.liveVersion" class="badge al-badge al-badge--published">Live</span>
              </td>
              <td class="history-viewer__author">{{ version.author || '—' }}</td>
              <td></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else-if="!loading" class="al-empty">No versions.</p>

      <div v-if="compare && hasForm" class="history-viewer__version-detail history-viewer__version-detail--compare">
        <h2 class="al-history__compare-title">Changes from version {{ Math.min(...selected) }} to {{ Math.max(...selected) }}</h2>
        <div :id="formId" class="al-form">
          <FieldNodes :nodes="form.fields.value" />
        </div>
      </div>
    </template>
  </section>
</template>
