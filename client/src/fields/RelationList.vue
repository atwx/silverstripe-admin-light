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

function addItem() {
  const item = { ID: 0 };
  update([...list.value, item]);
  openKeys.value.add(keyOf(item));
}

function toggle(item) {
  const key = keyOf(item);
  openKeys.value.has(key) ? openKeys.value.delete(key) : openKeys.value.add(key);
  openKeys.value = new Set(openKeys.value);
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
  <div v-if="relation === 'has_many'" class="al-rel">
    <RelationItem
      v-for="(item, index) in list"
      :key="keyOf(item)"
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
    />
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
