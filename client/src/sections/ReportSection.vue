<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { adminLink, boot, get, navigate } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from '../components/FieldNodes.vue';

/*
 * Reports (ReportAdmin): the list of reports, or one report with its filter
 * fields (filters[...]) and its table. Filters go into the URL query, so a
 * filtered report can be reloaded and shared.
 */
const props = defineProps({
  // "reports" or "reports/show/<Report-Class>"
  path: { type: String, required: true },
});

const payload = ref(null);
const loading = ref(false);
const error = ref('');
const form = useFormState();
provideFormState(form);
const heading = ref(null);

const segment = computed(() => props.path.split('/')[0]);
const isReport = computed(() => props.path.includes('/show/'));

const isFilter = (node) => typeof node.name === 'string' && node.name.startsWith('filters[');
const isFormAction = (node) => String(node.class || '').endsWith('\\FormAction');
const filterNodes = computed(() => form.fields.value.filter(isFilter));
const otherNodes = computed(() => form.fields.value.filter((node) => !isFilter(node) && !isFormAction(node)));

function filtersFromUrl() {
  const params = {};
  new URLSearchParams(window.location.search).forEach((value, key) => {
    if (key.startsWith('filters[')) {
      params[key] = value;
    }
  });
  return params;
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const data = await get('/form', { path: props.path, ...(isReport.value ? filtersFromUrl() : {}) });
    payload.value = data;
    form.apply(data);
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

/** Apply the filters: into the URL, then reload the report. */
async function applyFilters() {
  const url = new URL(window.location.href);
  [...url.searchParams.keys()].filter((key) => key.startsWith('filters[')).forEach((key) => url.searchParams.delete(key));
  filterNodes.value.forEach((node) => {
    const value = form.values[node.name];
    if (value !== null && value !== undefined && value !== '' && !(Array.isArray(value) && !value.length)) {
      url.searchParams.set(node.name, Array.isArray(value) ? value.join(',') : value);
    }
  });
  window.history.replaceState(window.history.state, '', url);
  await load();
}

/** Links to a report (in the list's table) open it here instead of reloading the page. */
function onClick(event) {
  const link = event.target.closest?.('a[href]');
  if (!link || event.metaKey || event.ctrlKey || event.shiftKey || link.target) {
    return;
  }
  const url = new URL(link.href, window.location.href);
  const prefix = `${boot.base}/${segment.value}/show/`;
  if (url.origin === window.location.origin && url.pathname.startsWith(prefix)) {
    event.preventDefault();
    navigate(url.pathname.slice(boot.base.length + 1));
  }
}

function resetFilters() {
  filterNodes.value.forEach((node) => { form.values[node.name] = null; });
  applyFilters();
}

watch(() => props.path, async () => {
  await load();
  await nextTick();
  heading.value?.focus();
}, { immediate: true });
</script>

<template>
  <section class="al-editor al-report" :aria-busy="loading" @click="onClick">
    <header class="al-editor__header">
      <nav class="al-crumbs breadcrumbs-wrapper" aria-label="Breadcrumbs">
        <a v-if="isReport" :href="adminLink(segment)" @click.prevent="navigate(segment)">{{ payload?.section?.title || 'Reports' }}</a>
      </nav>
      <div class="al-editor__title">
        <h1 ref="heading" tabindex="-1">{{ payload?.title || 'Reports' }}</h1>
      </div>
    </header>
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <!-- Not a <form>: the filter submits by button or Enter. -->
    <div v-if="filterNodes.length" class="al-report__filters" role="search" aria-label="Filter report" @keydown.enter="(e) => e.target.matches('input, select') && (e.preventDefault(), applyFilters())">
      <FieldNodes :nodes="filterNodes" />
      <div class="al-report__actions">
        <button type="button" class="al-btn al-btn--primary al-btn--small" @click="applyFilters">Filter</button>
        <button type="button" class="al-btn al-btn--small" @click="resetFilters">Reset</button>
      </div>
    </div>

    <div v-if="payload" :key="JSON.stringify(payload.path) + loading" class="al-form">
      <FieldNodes :nodes="otherNodes" />
    </div>
    <p v-else-if="loading" class="al-empty">Loading…</p>
  </section>
</template>
