<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { get, pageLink } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from './FieldNodes.vue';
import { icon } from '../icons.js';

/**
 * Page search in the sidebar: a filter panel with all fields of CMSMain's
 * search form, results as a list instead of the tree. A result opens the page;
 * the list stays until the search is closed.
 */
const emit = defineEmits(['open', 'active']);
const props = defineProps({ currentId: { type: Number, default: null } });

const open = ref(false);
const loading = ref(false);
const error = ref('');
const schema = ref(null);
const results = ref(null);
const form = useFormState();
provideFormState(form);

const general = computed(() => schema.value?.generalField || 'Search__q');

async function ensureSchema() {
  if (!schema.value) {
    schema.value = await get('/page-search');
    form.apply({ fields: schema.value.fields });
  }
}

async function toggle() {
  open.value = !open.value;
  if (open.value) {
    try {
      await ensureSchema();
    } catch (e) {
      error.value = e.message;
    }
    await nextTick();
    document.getElementById('al-page-search')?.focus();
  }
}

async function search() {
  const params = {};
  Object.entries(form.values).forEach(([name, value]) => {
    if (value !== null && value !== '' && !(Array.isArray(value) && !value.length)) {
      params[`q[${name}]`] = value;
    }
  });
  loading.value = true;
  error.value = '';
  try {
    // Without any filter the search lists all pages.
    results.value = await get('/page-search', { ...params, all: 1 });
    emit('active', true);
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

function close() {
  open.value = false;
  results.value = null;
  Object.keys(form.values).forEach((name) => { form.values[name] = null; });
  emit('active', false);
}

function onEnter(event) {
  if (event.target.matches('input:not([type=checkbox]):not([type=radio]), select')) {
    event.preventDefault();
    search();
  }
}

// Opening another page (in the tree) closes a panel that has no results yet.
watch(() => props.currentId, () => {
  if (open.value && !results.value) {
    open.value = false;
  }
});

defineExpose({ toggle, open });
</script>

<template>
  <div class="al-page-search">
    <button
      type="button"
      class="al-btn al-btn--small al-btn--icon-only"
      :class="{ 'is-active': open }"
      :title="open ? 'Hide search and filter' : 'Open search and filter'"
      :aria-expanded="open"
      aria-controls="al-page-search-panel"
      @click="toggle"
    ><span class="al-icon-wrap" aria-hidden="true" v-html="icon('filter')"></span><span class="al-visually-hidden">Filter</span></button>
    <Teleport defer to="#al-page-search-slot">
      <div v-show="open" id="al-page-search-panel" class="al-page-search__panel" role="search" aria-label="Search pages" @keydown.enter="onEnter">
        <div class="al-field al-field--stacked">
          <label class="al-label" for="al-page-search">Search</label>
          <input id="al-page-search" v-model="form.values[general]" class="al-input" type="search" :name="general.replace(/^Search__/, 'SearchBox__')">
        </div>
        <FieldNodes v-if="schema" :nodes="form.fields.value.filter((node) => node.name !== general)" />
        <div class="al-page-search__actions">
          <button type="button" class="al-btn al-btn--primary al-btn--small" @click="search">Search</button>
          <button type="button" class="al-btn al-btn--small search-box__cancel" title="Close" aria-label="Clear and close search" @click="close">Close</button>
        </div>
        <p v-if="error" class="al-message al-message--error" role="alert">{{ error }}</p>
      </div>
      <!-- "cms-lists"/"cms-list": classes of the classic search results (Behat). -->
      <div v-if="results" class="al-page-results cms-lists" :aria-busy="loading">
        <p class="al-hint" role="status">{{ results.total }} {{ results.total === 1 ? 'page' : 'pages' }} found</p>
        <ul class="cms-list">
          <li v-for="row in results.rows" :key="row.id" :class="{ 'is-current': row.id === props.currentId }">
            <a :href="pageLink(row.id)" :aria-current="row.id === props.currentId ? 'page' : null" @click.prevent="emit('open', row.id)">
              <span class="al-page-results__title">{{ row.title }}</span>
              <span v-if="row.flags" class="al-flags" v-html="row.flags"></span>
              <span class="al-page-results__meta">{{ row.type }} · {{ row.lastEdited }}</span>
              <span v-if="row.path.length" class="al-page-results__path">{{ row.path.join(' / ') }}</span>
            </a>
          </li>
        </ul>
      </div>
    </Teleport>
  </div>
</template>
