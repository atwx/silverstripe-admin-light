<script setup>
import { computed } from 'vue';
import { mapAdminLink, openPage, pageLink, state, withLocale } from 'admin-light';

const props = defineProps({
  field: { type: Object, required: true },
});

const data = computed(() => props.field.data || {});
const columns = computed(() => data.value.columns || []);

/**
 * Cell HTML comes from the GridField's own formatting and links to the classic
 * admin (often relative). Point those links into the light admin; page links
 * remember their target for the click handler.
 */
function mapCell(html) {
  if (!html.includes('<a')) {
    return html;
  }
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html');
  for (const anchor of doc.body.querySelectorAll('a[href]')) {
    const mapped = mapAdminLink(anchor.getAttribute('href'));
    anchor.setAttribute('href', mapped.href);
    if (mapped.page) {
      anchor.setAttribute('data-page', JSON.stringify(mapped.page));
    }
  }
  return doc.body.innerHTML;
}

const rows = computed(() => {
  // Depends on the locale: mapped links carry it.
  void state.locale;
  return (data.value.rows || []).map((row) => ({ ...row, cells: row.cells.map(mapCell) }));
});
const hasOpen = computed(() => rows.value.some((row) => row.pageId || row.editLink));

function editLink(row) {
  return mapAdminLink(withLocale(row.editLink));
}

function onClick(event, row) {
  if (event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
    return;
  }
  const anchor = event.target.closest('a');
  if (anchor?.dataset.page) {
    event.preventDefault();
    const { id, ...options } = JSON.parse(anchor.dataset.page);
    openPage(id, options);
  } else if (row.pageId && !anchor) {
    openPage(row.pageId);
  }
}
</script>

<template>
  <div class="al-grid">
    <table v-if="rows.length" class="al-grid__table">
      <thead>
        <tr>
          <th v-for="column in columns" :key="column.name" scope="col">{{ column.title }}</th>
          <th v-if="hasOpen" scope="col"><span class="al-visually-hidden">Open</span></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.id" :class="{ 'is-link': row.pageId }" @click="onClick($event, row)">
          <!-- Cell HTML is rendered by the GridField's own column formatting on the server. -->
          <td v-for="(cell, i) in row.cells" :key="columns[i]?.name || i" v-html="cell"></td>
          <td v-if="hasOpen" class="al-grid__open">
            <a v-if="row.pageId" :href="pageLink(row.pageId)" :data-page="JSON.stringify({ id: row.pageId })">Edit</a>
            <a
              v-else-if="row.editLink"
              :href="editLink(row).href"
              :data-page="editLink(row).page ? JSON.stringify(editLink(row).page) : null"
            >Edit</a>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else class="al-hint">No entries.</p>
    <p v-if="data.total > rows.length" class="al-hint">Showing {{ rows.length }} of {{ data.total }}.</p>
  </div>
</template>
