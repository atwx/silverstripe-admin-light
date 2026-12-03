<script setup>
import { computed, inject, nextTick, ref, watch } from 'vue';
import { adminLink, apiUrl, boot, get, mapAdminLink, navigate, post, upload, showToast, useFormState, provideFormState, FieldNodes, Modal } from 'admin-light';
import SearchableDropdown from './SearchableDropdown.vue';

/**
 * Data table for a GridField of a section or record form (see
 * GridFieldData / DataTableExtension): search and filter, sortable columns,
 * paging, row links to the record form, row action menus and "add".
 *
 * Markup notes for the upstream Behat steps: the wrapper carries the
 * GridField's ID and data-name, row actions sit in a menu opened by
 * ".action-menu__toggle", buttons are found by text or title.
 */
const props = defineProps({
  field: { type: Object, required: true },
});

const tables = inject('dataTables', null);
const data = ref(props.field.data);
// Extra parameters of every table request (report filters), fixed for this table.
const gridParams = props.field.data?.params || {};

/** Export/print link with the current filter and sort. */
function exportUrl(format) {
  return apiUrl('/grid-export', { ...gridParams, path: data.value.path, state: JSON.stringify(tables?.state || {}), format });
}
watch(() => props.field.data, (value) => { data.value = value; });

const loading = ref(false);
const error = ref('');
const openMenu = ref(null);
const headingId = computed(() => `${data.value.id}__title`);
const pages = computed(() => (data.value.perPage ? Math.max(1, Math.ceil(data.value.total / data.value.perPage)) : 1));

// Search form: own form state, so its fields do not mix with the record form.
const searchForm = useFormState();
provideFormState(searchForm);
const search = computed(() => data.value.search);
const hasFilter = computed(() => Object.keys(search.value?.filters || {}).length > 0);
const filterCount = computed(() => Object.keys(search.value?.filters || {}).length);

/** Active filters as "Title: value" tags (field titles from the search form). */
const filterTags = computed(() => {
  const titles = {};
  const walkNodes = (nodes) => (nodes || []).forEach((node) => {
    if (node.children) {
      walkNodes(node.children);
    }
    if (node.name) {
      titles[node.name] = node.title || node.name;
    }
  });
  walkNodes(search.value?.fields);
  return Object.entries(search.value?.filters || {}).map(([name, value]) => {
    const title = name === search.value.generalField ? '' : String(titles[name] || name).replace(/<[^>]+>/g, '');
    const text = Array.isArray(value) ? value.join(', ') : String(value);
    return { name, title, value: text, label: title ? `${title}: ${text}` : text };
  });
});

function removeFilter(name) {
  searchForm.values[name] = null;
  runSearch();
}

const searchboxId = computed(() => `${data.value.name}Search_searchbox`);
const pageRange = computed(() => {
  const { page, perPage, total } = data.value;
  if (!total) {
    return '';
  }
  const from = perPage ? (page - 1) * perPage + 1 : 1;
  const to = perPage ? Math.min(total, page * perPage) : total;
  return `View ${from}–${to} of ${total}`;
});
const pageInput = ref(null);
function onPageInput(event) {
  const page = Math.min(Math.max(1, parseInt(event.target.value, 10) || 1), pages.value);
  if (page !== data.value.page) {
    goTo(page);
  } else {
    event.target.value = page;
  }
}
// The filter panel shows all filter fields at once. Open/closed is kept with
// the table state while the section is open.
const searchOpen = ref(tables?.state[props.field.data.name]?.filtersOpen ?? hasFilter.value);
watch(searchOpen, (open) => {
  tables?.setState(data.value.name, { ...(tables.state[data.value.name] || {}), filtersOpen: open });
});

function resetSearchForm() {
  if (search.value) {
    searchForm.apply({ fields: search.value.fields });
    Object.entries(search.value.filters || {}).forEach(([name, value]) => { searchForm.values[name] = value; });
  }
}
resetSearchForm();

function currentState() {
  return tables?.state[data.value.name] || {};
}

async function reload(change = {}) {
  const next = { ...currentState(), ...change };
  tables?.setState(data.value.name, next);
  loading.value = true;
  error.value = '';
  try {
    data.value = await get('/grid', { ...gridParams, path: data.value.path, state: JSON.stringify(tables?.state || { [data.value.name]: next }) });
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

function runSearch() {
  const filter = {};
  Object.entries(searchForm.values).forEach(([name, value]) => {
    if (value !== null && value !== '' && !(Array.isArray(value) && !value.length)) {
      filter[name] = value;
    }
  });
  reload({ filter, page: 1 });
}

function onSearchEnter(event) {
  if (event.target.matches('input:not([type=checkbox]):not([type=radio]), select')) {
    event.preventDefault();
    runSearch();
  }
}

async function resetSearch() {
  Object.keys(searchForm.values).forEach((name) => { searchForm.values[name] = null; });
  if (hasFilter.value) {
    await reload({ filter: {}, page: 1 });
  }
}

/** Like the classic admin: closing the search also clears it. */
async function closeSearch() {
  searchOpen.value = false;
  await resetSearch();
  document.getElementById(`${data.value.id}__filtertoggle`)?.focus();
}

async function toggleSearch() {
  searchOpen.value = !searchOpen.value;
  if (searchOpen.value) {
    await nextTick();
    document.getElementById(`${data.value.id}__search`)?.focus();
  }
}

function sortBy(column) {
  const sort = data.value.sort || {};
  const dir = sort.column === column.name && sort.dir === 'asc' ? 'desc' : 'asc';
  reload({ sort: column.name, dir });
}

function ariaSort(column) {
  if (data.value.sort?.column !== column.name) {
    return column.sortable ? 'none' : null;
  }
  return data.value.sort.dir === 'desc' ? 'descending' : 'ascending';
}

function goTo(page) {
  reload({ page });
}

/** Server-rendered cell HTML: admin links point into the light admin. */
function mapCell(html) {
  if (!html || !html.includes('<a')) {
    return html;
  }
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
  for (const anchor of doc.body.querySelectorAll('a[href]')) {
    anchor.setAttribute('href', mapAdminLink(anchor.getAttribute('href')).href);
  }
  return doc.body.innerHTML;
}

function open(row, event) {
  if (!row.link || event.defaultPrevented) {
    return;
  }
  if (event.target.closest('a[href], button, input, select, textarea, .al-dt__actions')) {
    return;
  }
  if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) {
    return;
  }
  event.preventDefault();
  navigate(row.link);
}

// Wording of the classic admin for destructive row actions.
const ROW_CONFIRM = [
  ['action--archive', 'Are you sure you want to archive this record?', 'Archived'],
  ['action--unlink', 'Are you sure you want to unlink this record?', 'Unlinked'],
  ['gridfield-button-unlink', 'Are you sure you want to unlink this record?', 'Unlinked'],
  ['action--delete', 'Are you sure you want to delete this record?', 'Deleted'],
  ['gridfield-button-delete', 'Are you sure you want to delete this record?', 'Deleted'],
];

// Drag and drop sorting (GridFieldOrderableRows): rows by their grip; the
// buttons next to it move by one for the keyboard.
const dragFrom = ref(-1);
const dropAt = ref(-1);
const armed = ref(null);

async function reorder(from, to) {
  if (from === to || from < 0 || to < 0 || to >= rows.value.length || loading.value) {
    return;
  }
  const ids = rows.value.map((row) => row.id);
  const [moved] = ids.splice(from, 1);
  ids.splice(to, 0, moved);
  loading.value = true;
  error.value = '';
  try {
    const result = await post('/grid-action', {
      ...gridParams,
      path: data.value.path,
      state: JSON.stringify(tables?.state || {}),
      action: 'reorder',
      ids,
    });
    data.value = result;
    showToast(result.toast || 'Records reordered.', 'success');
    tables?.changed(data.value.name);
  } catch (e) {
    error.value = e.message;
    showToast(e.message, 'error');
  } finally {
    loading.value = false;
  }
}

function rowDragStart(event, index) {
  dragFrom.value = index;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', String(index));
}

function rowDragOver(event, index) {
  if (dragFrom.value < 0) {
    return;
  }
  event.preventDefault();
  dropAt.value = index;
}

function rowDrop(event, index) {
  event.preventDefault();
  const from = dragFrom.value;
  rowDragEnd();
  reorder(from, index);
}

function rowDragEnd() {
  dragFrom.value = -1;
  dropAt.value = -1;
  armed.value = null;
}

async function runAction(row, action) {
  openMenu.value = null;
  if (action.type === 'edit') {
    navigate(action.link);
    return;
  }
  if (action.type === 'url') {
    window.location.href = mapAdminLink(action.url).href;
    return;
  }
  const rule = ROW_CONFIRM.find(([cls]) => (action.classes || '').split(/\s+/).includes(cls));
  if (rule && !window.confirm(rule[1])) {
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    const result = await post('/grid-action', {
      ...gridParams,
      path: data.value.path,
      state: JSON.stringify(tables?.state || {}),
      action: action.name,
    });
    data.value = result;
    showToast(result.toast || rule?.[2] || action.title, 'success');
    tables?.changed(data.value.name);
  } catch (e) {
    error.value = e.message;
    showToast(e.message, 'error');
  } finally {
    loading.value = false;
  }
}

function toggleMenu(row) {
  openMenu.value = openMenu.value === row.id ? null : row.id;
  if (openMenu.value !== null) {
    nextTick(() => document.querySelector(`#${CSS.escape(menuId(row))} button, #${CSS.escape(menuId(row))} a`)?.focus());
  }
}

function menuId(row) {
  return `${data.value.id}__actions-${row.id}`;
}

function onMenuKeydown(event, row) {
  if (event.key === 'Escape') {
    openMenu.value = null;
    document.getElementById(`${menuId(row)}__toggle`)?.focus();
  }
}

// "Link existing" (GridFieldAddExistingAutocompleter): pick a record, then link it.
const linkChoice = ref(null);
const linkField = computed(() => ({
  id: `${data.value.id}__link`,
  name: `${data.value.name}__link`,
  title: data.value.linkExisting?.placeholder,
  placeholder: data.value.linkExisting?.placeholder,
  schemaType: 'SingleSelect',
  lazyLoad: true,
  optionUrl: `${boot.api}/grid-search?path=${encodeURIComponent(data.value.path)}`,
}));

async function linkExisting() {
  const id = linkChoice.value?.value;
  if (!id) {
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    data.value = await post('/grid-action', { ...gridParams, path: data.value.path, state: JSON.stringify(tables?.state || {}), action: 'link', id });
    showToast(`Linked "${linkChoice.value.label}"`, 'success');
    linkChoice.value = null;
    tables?.changed(data.value.name);
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

// CSV import (ModelAdmin's ImportForm) in a dialog.
const importOpen = ref(false);
const importInfo = ref(null);
const importMessage = ref(null);
const importBusy = ref(false);
const importFile = ref(null);
const importReplace = ref(false);
const listPath = computed(() => data.value.path.replace(/\/EditForm\/field\/[^/]+$/, ''));

async function openImport() {
  importOpen.value = true;
  importMessage.value = null;
  if (!importInfo.value) {
    try {
      importInfo.value = await get('/import', { path: listPath.value });
    } catch (e) {
      importMessage.value = { text: e.message, type: 'error' };
    }
  }
}

async function runImport() {
  const file = importFile.value?.files?.[0];
  importBusy.value = true;
  importMessage.value = null;
  try {
    const formData = new FormData();
    if (file) {
      formData.append('_CsvFile', file);
    }
    if (importReplace.value) {
      formData.append('EmptyBeforeImport', '1');
    }
    const result = await upload('/import', formData, { path: listPath.value });
    importMessage.value = result.message || (result.error ? { text: result.error, type: 'error' } : null);
    await reload();
  } catch (e) {
    importMessage.value = { text: e.message, type: 'error' };
  } finally {
    importBusy.value = false;
  }
}

const hasActions = computed(() => data.value.rows.some((row) => row.link || row.actions.length));

/** Text of the first cell, for "Edit …" and menu labels. */
function rowLabel(row) {
  const div = document.createElement('div');
  div.innerHTML = row.cells[0] || '';
  return div.textContent.trim() || `#${row.id}`;
}
const rows = computed(() => data.value.rows.map((row) => ({ ...row, cells: row.cells.map(mapCell) })));
</script>

<template>
  <!-- ID and data-name of the GridField: Behat steps address tables by them. -->
  <section :id="data.id" class="al-dt" :class="{ 'is-loading': loading }" :data-name="data.name" :aria-labelledby="data.title ? headingId : null" :aria-busy="loading">
    <div class="al-dt__toolbar">
      <h2 v-if="data.title" :id="headingId" class="al-dt__title">{{ data.title }}</h2>
      <button
        v-if="data.add"
        type="button"
        class="al-btn al-btn--primary"
        @click="navigate(data.add.link)"
      >{{ data.add.title }}</button>
      <div v-if="data.linkExisting" class="al-dt__link">
        <label :id="`${linkField.id}-label`" class="al-visually-hidden">{{ data.linkExisting.placeholder }}</label>
        <SearchableDropdown v-model="linkChoice" :field="linkField" />
        <button type="button" class="al-btn" :disabled="!linkChoice" @click="linkExisting">{{ data.linkExisting.title }}</button>
      </div>
      <button v-if="data.import" type="button" class="al-btn" @click="openImport">{{ data.import.title }}</button>
      <!-- Export and print with the table's current filter and sort. -->
      <a v-if="data.export" class="al-btn" :href="exportUrl('csv')" download>{{ data.export }}</a>
      <a v-if="data.print" class="al-btn" :href="exportUrl('print')" target="_blank" rel="noopener">{{ data.print }}<span class="al-visually-hidden"> (opens in a new window)</span></a>
      <span class="al-spacer"></span>
      <button
        v-if="search"
        :id="`${data.id}__filtertoggle`"
        type="button"
        class="al-btn"
        :class="{ 'is-active': searchOpen }"
        :title="searchOpen ? 'Hide search and filter' : 'Open search and filter'"
        :aria-expanded="searchOpen"
        :aria-controls="`${data.id}__searchbar`"
        @click="toggleSearch"
      >Filter<span v-if="filterCount" class="al-dt__badge"> ({{ filterCount }} active)</span></button>
    </div>
    <!-- "search-box__tags": class of the classic filter tags. -->
    <ul v-if="filterTags.length" class="al-dt__tags search-box__tags" aria-label="Active filters">
      <li v-for="tag in filterTags" :key="tag.name" class="al-dt__tag">
        <!-- Title in its own element: a click on a record's name must not hit its filter tag. -->
        <span class="al-dt__taglabel"><span v-if="tag.title">{{ tag.title }}: </span>{{ tag.value }}</span>
        <button type="button" :aria-label="`Remove filter ${tag.label}`" @click="removeFilter(tag.name)">×</button>
      </li>
    </ul>

    <!-- Not a <form>: tables sit inside the section/record form. Enter in a field searches. -->
    <div v-if="search" v-show="searchOpen" :id="`${data.id}__searchbar`" class="al-dt__search" role="search" :aria-label="`Search and filter ${data.title || data.name}`" @keydown.enter="onSearchEnter">
      <div class="al-dt__filters">
        <div :id="searchboxId" class="al-dt__general">
          <label class="al-label" :for="`${data.id}__search`">Search</label>
          <input
            :id="`${data.id}__search`"
            v-model="searchForm.values[search.generalField]"
            class="al-input"
            type="search"
            :name="search.generalField.replace(/^Search__/, 'SearchBox__')"
            :value.attr="searchForm.values[search.generalField] || ''"
            :placeholder="search.placeholder"
          >
        </div>
        <FieldNodes :nodes="searchForm.fields.value.filter((node) => node.name !== search.generalField)" />
      </div>
      <div class="al-dt__searchactions">
        <button type="button" class="al-btn al-btn--primary" @click="runSearch">Search</button>
        <button type="button" class="al-btn" :disabled="!hasFilter" @click="resetSearch">Reset</button>
        <button type="button" class="al-btn search-box__cancel" title="Close" aria-label="Clear and close search" @click="closeSearch">Close</button>
      </div>
    </div>

    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <div class="al-dt__scroll">
      <!-- "grid-field__table": class of the classic GridField table (Behat). -->
      <table class="al-dt__table grid-field__table">
        <caption v-if="data.title" class="al-visually-hidden">{{ data.title }}</caption>
        <thead>
          <tr>
            <th v-if="data.orderable" scope="col" class="al-dt__order-col"><span class="al-visually-hidden">Order</span></th>
            <th
              v-for="column in data.columns"
              :key="column.name"
              scope="col"
              :class="column.sortable ? `col-action_SetOrder${column.name}` : null"
              :aria-sort="ariaSort(column)"
            >
              <!-- IDs/classes of the classic GridField (Behat steps use them). -->
              <button v-if="column.sortable" :id="`action_SetOrder${column.name}`" type="button" class="al-dt__sort" @click="sortBy(column)">
                {{ column.title }}<span class="al-dt__sorticon" aria-hidden="true">{{ data.sort?.column === column.name ? (data.sort.dir === 'desc' ? '▼' : '▲') : '' }}</span>
              </button>
              <template v-else>{{ column.title }}</template>
            </th>
            <th v-if="hasActions" scope="col" class="al-dt__actions-col"><span class="al-visually-hidden">Actions</span></th>
          </tr>
        </thead>
        <tbody class="ss-gridfield-items">
          <tr
            v-for="(row, index) in rows"
            :key="row.id"
            class="ss-gridfield-item"
            :class="{ 'is-link': row.link, first: index === 0, last: index === rows.length - 1, 'is-dragging': dragFrom === index, 'is-drop-target': dropAt === index && dragFrom !== index }"
            :draggable="data.orderable && armed === row.id ? 'true' : null"
            @click="open(row, $event)"
            @dragstart="rowDragStart($event, index)"
            @dragover="rowDragOver($event, index)"
            @drop="rowDrop($event, index)"
            @dragend="rowDragEnd"
          >
            <td v-if="data.orderable" class="al-dt__order" @click.stop>
              <span class="al-dt__grip" aria-hidden="true" title="Drag to sort" @mousedown="armed = row.id" @mouseup="armed = null">⋮⋮</span>
              <button type="button" class="al-dt__move" :disabled="index === 0 || loading" :aria-label="`Move up ${rowLabel(row)}`" @click="reorder(index, index - 1)">↑</button>
              <button type="button" class="al-dt__move" :disabled="index === rows.length - 1 || loading" :aria-label="`Move down ${rowLabel(row)}`" @click="reorder(index, index + 1)">↓</button>
            </td>
            <!-- Cell HTML straight in the cell, as in the classic GridField (Behat steps
                 find a row by the element holding its text and look for buttons next to it). -->
            <td v-for="(cell, index) in row.cells" :key="data.columns[index]?.name || index" :class="`col-${(data.columns[index]?.name || '').replace(/\./g, '-')}`" v-html="cell"></td>
            <td v-if="hasActions" class="al-dt__actions">
              <!-- Rows open on click; this link is the way in for keyboard and screen readers. -->
              <a v-if="row.link" class="al-btn al-btn--small al-dt__open" :href="adminLink(row.link)" :aria-label="`${row.openLabel || 'Edit'} ${rowLabel(row)}`" @click.prevent="navigate(row.link)">{{ row.openLabel || 'Edit' }}</a>
              <template v-if="row.actions.some((action) => action.type !== 'edit')">
                <button
                  :id="`${menuId(row)}__toggle`"
                  type="button"
                  class="al-btn al-btn--small action-menu__toggle"
                  title="View actions"
                  aria-haspopup="true"
                  :aria-expanded="openMenu === row.id"
                  :aria-controls="menuId(row)"
                  @click="toggleMenu(row)"
                >⋯</button>
                <ul v-show="openMenu === row.id" :id="menuId(row)" class="al-dt__menu" @keydown="onMenuKeydown($event, row)">
                  <li v-for="action in row.actions.filter((item) => item.type !== 'edit')" :key="action.name || action.title">
                    <button type="button" class="al-dt__menuitem" @click="runAction(row, action)">{{ action.title }}</button>
                  </li>
                </ul>
              </template>
            </td>
          </tr>
          <!-- Wording of the classic GridField for an empty list. -->
          <tr v-if="!rows.length" class="ss-gridfield-item ss-gridfield-no-items">
            <td :colspan="data.columns.length + (hasActions ? 1 : 0) + (data.orderable ? 1 : 0)" class="al-hint">No items found</td>
          </tr>
        </tbody>
      </table>
    </div>

    <nav v-if="data.perPage && data.total" class="al-dt__pager" :aria-label="`Pages of ${data.title || data.name}`">
      <button id="action_pagination_prev" type="button" class="al-btn al-btn--small" :disabled="data.page <= 1" title="Previous page" @click="goTo(data.page - 1)">‹</button>
      <span class="pagination-page-number">
        <label :for="`${data.id}__page`">Page</label>
        <input :id="`${data.id}__page`" ref="pageInput" class="al-input al-dt__pageinput" type="number" min="1" :max="pages" :value="data.page" @change="onPageInput">
        of {{ pages }}
      </span>
      <button id="action_pagination_next" type="button" class="al-btn al-btn--small" :disabled="data.page >= pages" title="Next page" @click="goTo(data.page + 1)">›</button>
      <span class="pagination-records-number" aria-live="polite">{{ pageRange }}</span>
    </nav>
    <Modal :open="importOpen" :title="data.import?.title || 'Import CSV'" @close="importOpen = false">
      <!-- ID of the classic import form (Behat steps look for it). -->
      <form id="Form_ImportForm" class="al-import" novalidate @submit.prevent="runImport">
        <div v-if="importMessage" class="message al-alert" :class="[importMessage.type, importMessage.type === 'good' ? 'al-alert--ok' : 'al-alert--error']" role="status">{{ importMessage.text }}</div>
        <div class="al-field al-field--wide">
          <label class="al-label" :for="`${data.id}__csv`">CSV file</label>
          <input :id="`${data.id}__csv`" ref="importFile" type="file" name="_CsvFile" accept=".csv,text/csv">
        </div>
        <label class="al-check"><input v-model="importReplace" type="checkbox" name="EmptyBeforeImport"> {{ importInfo?.replaceTitle || 'Replace data' }}</label>
        <details v-if="importInfo?.spec" class="al-import__spec">
          <summary>Columns</summary>
          <div v-html="importInfo.spec"></div>
        </details>
        <div class="al-actions-inline">
          <button type="submit" class="al-btn al-btn--primary" :disabled="importBusy">Import from CSV</button>
        </div>
      </form>
    </Modal>
  </section>
</template>
