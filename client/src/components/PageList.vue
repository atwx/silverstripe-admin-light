<script setup>
import { nextTick, ref, watch } from 'vue';
import { get, pageLink, state } from '../api.js';

/*
 * List view of the pages section: the pages of one level as a table, with
 * links down to subpages and breadcrumbs back up. The trail is kept by the
 * parent (PagesSection), so "Add new" can use the level that is shown.
 */
const props = defineProps({
  // [{ id, title }] from the top level down to the shown parent.
  trail: { type: Array, required: true },
});
const emit = defineEmits(['open', 'browse']);

const nodes = ref([]);
const loading = ref(false);
const error = ref('');
const heading = ref(null);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const parent = props.trail[props.trail.length - 1];
    const data = await get('/tree', { ParentID: parent ? parent.id : 0 });
    nodes.value = data.nodes || [];
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function down(node) {
  emit('browse', [...props.trail, { id: Number(node.key), title: node.title }]);
  await nextTick();
  heading.value?.focus();
}

function up(index) {
  emit('browse', props.trail.slice(0, index));
}

watch(() => [props.trail.map((item) => item.id).join('/'), state.locale], load, { immediate: true });
</script>

<template>
  <section class="al-editor al-page-list" :aria-busy="loading">
    <header class="al-editor__header">
      <nav class="al-crumbs" aria-label="Breadcrumbs">
        <template v-if="trail.length">
          <button type="button" class="al-crumbs__button" @click="up(0)">Pages</button>
          <template v-for="(item, i) in trail.slice(0, -1)" :key="item.id">
            <span aria-hidden="true">/</span>
            <button type="button" class="al-crumbs__button" @click="up(i + 1)">{{ item.title }}</button>
          </template>
        </template>
      </nav>
      <div class="al-editor__title">
        <h1 ref="heading" tabindex="-1">{{ trail.length ? trail[trail.length - 1].title : 'Pages' }}</h1>
      </div>
    </header>
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>
    <div class="al-page-list__body">
      <table v-if="nodes.length" class="al-page-list__table">
        <thead>
          <tr>
            <th scope="col">Title</th>
            <th scope="col">Type</th>
            <th scope="col">Status</th>
            <th scope="col"><span class="al-visually-hidden">Subpages</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="node in nodes" :key="node.key">
            <td>
              <a :href="pageLink(Number(node.key))" class="al-link" @click.prevent="emit('open', Number(node.key))">{{ node.title }}</a>
            </td>
            <td>{{ node.type }}</td>
            <td>
              <span v-for="badge in (node.badges || []).filter((b) => b.text)" :key="badge.text" class="al-badge" :class="'al-badge--' + String(badge.class).replace(/^status-/, '')" :title="badge.title">{{ badge.text }}</span>
            </td>
            <td>
              <!-- "list-children-link": class of the classic list view (Behat steps click it). -->
              <button v-if="node.lazy" type="button" class="al-btn al-btn--small list-children-link" @click="down(node)">
                Subpages<span class="al-visually-hidden"> of {{ node.title }}</span>
              </button>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else-if="!loading" class="al-empty">No pages on this level.</p>
    </div>
  </section>
</template>
