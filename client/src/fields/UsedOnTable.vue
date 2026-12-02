<script setup>
import { onMounted, ref } from 'vue';
import { mapAdminLink } from '../api.js';

/**
 * Where a record is used (UsedOnTable, e.g. the file editor's "Used on" tab):
 * read from the field's classic usage endpoint, links open in the light admin.
 */
const props = defineProps({ field: { type: Object, required: true } });
const rows = ref(null);
const error = ref('');

onMounted(async () => {
  const endpoint = props.field.data?.readUsageEndpoint?.url;
  if (!endpoint) {
    rows.value = [];
    return;
  }
  try {
    const response = await fetch(new URL(endpoint, `${window.location.origin}/`), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!response.ok) {
      throw new Error(`${response.status} ${response.statusText}`);
    }
    rows.value = (await response.json()).usage || [];
  } catch (e) {
    error.value = e.message;
    rows.value = [];
  }
});

function link(href) {
  return mapAdminLink(href);
}

</script>

<template>
  <div class="al-usedon">
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>
    <p v-if="rows === null" class="al-empty">Loading…</p>
    <p v-else-if="!rows.length" class="al-empty">Not used anywhere</p>
    <table v-else class="al-usedon__table">
      <thead>
        <tr><th scope="col">Title</th><th scope="col">Type</th></tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.type + row.id">
          <td>
            <template v-for="ancestor in row.ancestors" :key="ancestor.link">
              <a v-if="ancestor.link" :href="link(ancestor.link).href">{{ ancestor.title }}</a>
              <span v-else>{{ ancestor.title }}</span>
              <span aria-hidden="true"> › </span>
            </template>
            <a v-if="row.link" :href="link(row.link).href">{{ row.title }}</a>
            <span v-else>{{ row.title }}</span>
            <span v-if="row.state" class="al-badge">{{ row.state }}</span>
          </td>
          <td>{{ row.type }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
