<script setup>
import { computed, ref } from 'vue';
import { Unsupported } from 'admin-light';
import RelationItem from './RelationItem.vue';

const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const data = props.field.data || {};
const relation = data.relation;
const list = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []));
const openKeys = ref(new Set());
let newKey = 0;

function update(next) {
  emit('update:modelValue', next);
}

function move(index, delta) {
  const next = [...list.value];
  const [item] = next.splice(index, 1);
  next.splice(index + delta, 0, item);
  update(next);
}

function remove(index) {
  update(list.value.filter((_, i) => i !== index));
}

// has_many
function keyOf(item) {
  if (!item._key) {
    // Stable key for new rows (not sent: underscore fields are ignored by the server form).
    Object.defineProperty(item, '_key', { value: item.ID ? `id-${item.ID}` : `new-${++newKey}`, enumerable: false });
  }
  return item._key;
}

// "grid": tiles with the items' images (galleries); one item open below them.
const grid = data.layout === 'grid';
const thumbs = data.thumbs || {};

function addItem() {
  const item = { ID: 0 };
  update([...list.value, item]);
  if (grid) {
    openKeys.value = new Set();
  }
  openKeys.value.add(keyOf(item));
}

function toggle(item) {
  const key = keyOf(item);
  const wasOpen = openKeys.value.has(key);
  if (grid) {
    openKeys.value = new Set(wasOpen ? [] : [key]);
    return;
  }
  wasOpen ? openKeys.value.delete(key) : openKeys.value.add(key);
  openKeys.value = new Set(openKeys.value);
}

/** Title of an item: first filled text value, else what the server sent. */
function labelOf(item) {
  const first = Object.entries(item).find(([key, value]) => key !== 'ID' && typeof value === 'string' && value.trim());
  return first ? first[1] : (data.titles?.[item.ID] || `New ${data.itemName || 'item'}`);
}

const openItem = computed(() => list.value.find((item) => openKeys.value.has(keyOf(item))) || null);
const openIndex = computed(() => list.value.indexOf(openItem.value));

// Drag and drop (sortable lists): rows by their grip, tiles as a whole.
const dragFrom = ref(-1);
const dropAt = ref(-1);
const armed = ref(null);

function dragStart(event, index) {
  dragFrom.value = index;
  event.dataTransfer.effectAllowed = 'move';
  // Firefox starts a drag only with data.
  event.dataTransfer.setData('text/plain', String(index));
}

function dragOver(event, index) {
  if (dragFrom.value < 0) {
    return;
  }
  event.preventDefault();
  event.dataTransfer.dropEffect = 'move';
  dropAt.value = index;
}

function drop(event, index) {
  event.preventDefault();
  const from = dragFrom.value;
  dragEnd();
  if (from >= 0 && from !== index) {
    move(from, index - from);
  }
}

function dragEnd() {
  dragFrom.value = -1;
  dropAt.value = -1;
  armed.value = null;
}

// many_many
const options = data.options || [];
const titleOf = (id) => options.find((option) => option.id === Number(id))?.title || `#${id}`;
const available = computed(() => options.filter((option) => !list.value.map(Number).includes(option.id)));
function addOption(event) {
  if (event.target.value) {
    update([...list.value, Number(event.target.value)]);
    event.target.value = '';
  }
}
</script>

<template>
  <div v-if="relation === 'has_many' && grid" class="al-rel al-rel--grid">
    <ol class="al-rel__tiles">
      <li
        v-for="(item, index) in list"
        :key="keyOf(item)"
        class="al-rel__tile"
        :class="{ 'is-open': openKeys.has(keyOf(item)), 'is-dragging': dragFrom === index, 'is-drop-target': dropAt === index && dragFrom !== index }"
        :draggable="data.sortable ? 'true' : null"
        @dragstart="dragStart($event, index)"
        @dragover="dragOver($event, index)"
        @drop="drop($event, index)"
        @dragend="dragEnd"
      >
        <button type="button" class="al-rel__tile-open" :aria-expanded="openKeys.has(keyOf(item))" :aria-controls="`${field.id}__item`" @click="toggle(item)">
          <img v-if="thumbs[item.ID]" :src="thumbs[item.ID]" alt="" class="al-rel__tile-image" draggable="false">
          <span v-else class="al-rel__tile-image al-rel__tile-image--empty" aria-hidden="true">{{ item.ID ? '' : 'New' }}</span>
          <span class="al-rel__tile-caption"><span class="al-rel__num">{{ index + 1 }}.</span> {{ labelOf(item) }}</span>
        </button>
        <span class="al-rel__tools al-rel__tile-tools">
          <button v-if="data.sortable" type="button" :disabled="index === 0" :aria-label="`Move ${labelOf(item)} back`" @click="move(index, -1)">←</button>
          <button v-if="data.sortable" type="button" :disabled="index === list.length - 1" :aria-label="`Move ${labelOf(item)} forward`" @click="move(index, 1)">→</button>
          <button type="button" :aria-label="`Remove ${labelOf(item)}`" @click="remove(index)">×</button>
        </span>
      </li>
    </ol>
    <p v-if="!list.length" class="al-hint">No {{ data.itemName || 'items' }} yet.</p>
    <!-- The open item's fields, below the tiles. -->
    <div v-if="openItem" :id="`${field.id}__item`" class="al-rel__panel">
      <RelationItem
        :key="keyOf(openItem)"
        :item="openItem"
        :index="openIndex"
        :count="list.length"
        :fields="data.fields"
        :title="data.titles?.[openItem.ID]"
        :item-name="data.itemName"
        :sortable="false"
        :open="true"
        @toggle="toggle(openItem)"
        @remove="remove(openIndex)"
        @change="update([...list])"
      />
    </div>
    <button type="button" class="al-btn al-btn--small" @click="addItem">+ Add {{ data.itemName || 'item' }}</button>
  </div>

  <div v-else-if="relation === 'has_many'" class="al-rel">
    <div
      v-for="(item, index) in list"
      :key="keyOf(item)"
      class="al-rel__drag"
      :class="{ 'is-dragging': dragFrom === index, 'is-drop-target': dropAt === index && dragFrom !== index }"
      :draggable="armed === keyOf(item) ? 'true' : null"
      @dragstart="dragStart($event, index)"
      @dragover="dragOver($event, index)"
      @drop="drop($event, index)"
      @dragend="dragEnd"
    >
      <RelationItem
        :item="item"
        :index="index"
        :count="list.length"
        :fields="data.fields"
        :title="data.titles?.[item.ID]"
        :item-name="data.itemName"
        :sortable="data.sortable"
        :open="openKeys.has(keyOf(item))"
        @toggle="toggle(item)"
        @move="(delta) => move(index, delta)"
        @remove="remove(index)"
        @change="update([...list])"
        @grab="(on) => (armed = on ? keyOf(item) : null)"
      />
    </div>
    <p v-if="!list.length" class="al-hint">No {{ data.itemName || 'items' }} yet.</p>
    <button type="button" class="al-btn al-btn--small" @click="addItem">+ Add {{ data.itemName || 'item' }}</button>
  </div>

  <div v-else-if="relation === 'many_many'" class="al-rel">
    <ol class="al-rel__chosen">
      <li v-for="(id, index) in list" :key="id" class="al-rel__choice">
        <span class="al-rel__title">{{ titleOf(id) }}</span>
        <span class="al-rel__tools">
          <button v-if="data.sortable" type="button" :disabled="index === 0" :aria-label="'Move up ' + titleOf(id)" @click="move(index, -1)">↑</button>
          <button v-if="data.sortable" type="button" :disabled="index === list.length - 1" :aria-label="'Move down ' + titleOf(id)" @click="move(index, 1)">↓</button>
          <button type="button" :aria-label="'Remove ' + titleOf(id)" @click="remove(index)">×</button>
        </span>
      </li>
    </ol>
    <select v-if="available.length" class="al-input al-rel__add" :aria-label="'Add to ' + (field.title || field.name)" @change="addOption">
      <option value="">+ Add…</option>
      <option v-for="option in available" :key="option.id" :value="option.id">{{ option.title }}</option>
    </select>
  </div>

  <Unsupported v-else :field="field" />
</template>
