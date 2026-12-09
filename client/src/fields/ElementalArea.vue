<script setup>
import { inject, onMounted, ref, watch } from 'vue';
import { classIcon, draftChanged, get, post, state } from 'admin-light';
import ElementBlock from './ElementBlock.vue';

const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});

const areaId = props.field.data?.areaId;
const readOnly = !!props.field.readOnly;
const elements = ref([]);
const types = ref(props.field.data?.types || []);
const loading = ref(true);
const error = ref('');
const menuAt = ref(null); // insert position of the open "add block" menu
const openId = ref(null); // block to expand (just added)
const dragId = ref(null);
const dropIndex = ref(null);

async function load() {
  if (!areaId) {
    error.value = 'Save the page once to add blocks.';
    loading.value = false;
    return;
  }
  try {
    const data = await get(`/area/${areaId}`);
    // An archived page's area answers without blocks.
    elements.value = data.elements || [];
    types.value = data.types || [];
    error.value = '';
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function add(type, position) {
  menuAt.value = null;
  try {
    const data = await post(`/area/${areaId}/add`, { ClassName: type.class, Position: position });
    elements.value = data.elements;
    openId.value = data.added;
    draftChanged();
  } catch (e) {
    error.value = e.message;
  }
}

function updated(summary) {
  const index = elements.value.findIndex((element) => element.id === summary.id);
  if (index !== -1) {
    elements.value[index] = summary;
  }
}

function removed(id) {
  elements.value = elements.value.filter((element) => element.id !== id);
  draftChanged();
}

async function duplicated(id) {
  openId.value = id;
  await load();
  draftChanged();
}

// Drag & drop by the block handle.
function dragStart(event, id) {
  dragId.value = id;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('text/plain', String(id));
}

function dragOver(event, index) {
  if (dragId.value === null) {
    return;
  }
  event.preventDefault();
  const rect = event.currentTarget.getBoundingClientRect();
  dropIndex.value = event.clientY < rect.top + rect.height / 2 ? index : index + 1;
}

async function drop() {
  const from = elements.value.findIndex((element) => element.id === dragId.value);
  let to = dropIndex.value;
  dragId.value = null;
  dropIndex.value = null;
  if (from === -1 || to === null || to === from || to === from + 1) {
    return;
  }
  const list = [...elements.value];
  const [moved] = list.splice(from, 1);
  list.splice(to > from ? to - 1 : to, 0, moved);
  elements.value = list;
  try {
    elements.value = (await post(`/area/${areaId}/sort`, { IDs: list.map((element) => element.id) })).elements;
    draftChanged();
  } catch (e) {
    error.value = e.message;
    load();
  }
}

function dragEnd() {
  dragId.value = null;
  dropIndex.value = null;
}

// After the page was saved (and published) block states change.
watch(inject('savedAt', ref(0)), load);
watch(() => state.locale, load);
onMounted(load);
</script>

<template>
  <div class="al-area" :class="{ 'is-dragging': dragId !== null }" @dragend="dragEnd">
    <p v-if="error" class="al-alert al-alert--error">{{ error }}</p>
    <p v-else-if="loading" class="al-hint">Loading blocks…</p>

    <template v-for="(element, index) in elements" :key="element.id">
      <div v-if="!readOnly" class="al-area__gap" :class="{ 'is-drop': dropIndex === index }">
        <button type="button" class="al-area__add" :aria-expanded="menuAt === index" :title="'Add block here'" @click="menuAt = menuAt === index ? null : index">+</button>
        <div v-if="menuAt === index" class="al-area__menu" role="menu">
          <button v-for="type in types" :key="type.class" type="button" role="menuitem" @click="add(type, index)">
            <span class="al-area__typeicon" aria-hidden="true" v-html="classIcon(type.icon, { map: {}, fallback: 'layout-dashboard', tag: 'span' })"></span>{{ type.title }}
          </button>
        </div>
      </div>
      <ElementBlock
        :element="element"
        :read-only="readOnly"
        :open="openId === element.id"
        @dragover="dragOver($event, index)"
        @drop.prevent="drop"
        @dragstart-handle="dragStart($event, element.id)"
        @updated="updated"
        @removed="removed"
        @duplicated="duplicated"
      />
    </template>

    <div v-if="!readOnly && !loading && !error" class="al-area__gap al-area__gap--end" :class="{ 'is-drop': dropIndex === elements.length }">
      <button type="button" class="al-btn al-btn--small" :aria-expanded="menuAt === elements.length" @click="menuAt = menuAt === elements.length ? null : elements.length">+ Add block</button>
      <div v-if="menuAt === elements.length" class="al-area__menu" role="menu">
        <button v-for="type in types" :key="type.class" type="button" role="menuitem" @click="add(type, elements.length)">
          <span class="al-area__typeicon" aria-hidden="true" v-html="classIcon(type.icon, { map: {}, fallback: 'layout-dashboard', tag: 'span' })"></span>{{ type.title }}
        </button>
      </div>
    </div>
  </div>
</template>
