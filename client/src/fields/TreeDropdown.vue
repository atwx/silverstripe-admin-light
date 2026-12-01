<script setup>
import { computed, onBeforeUnmount, ref } from 'vue';
import { PagePicker } from 'admin-light';

const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const data = props.field.data || {};
const multiple = !!data.multiple;
const open = ref(false);
const root = ref(null);

// Titles of selected pages; starts with what the server sent.
const titles = ref(Object.fromEntries((data.selected || []).map((item) => [String(item.id), item])));

const ids = computed(() => {
  const value = props.modelValue;
  const list = Array.isArray(value) ? value : String(value ?? '').split(',');
  return list.map(String).filter((id) => id && id !== '0');
});

function choose(page) {
  const id = String(page.id);
  titles.value[id] = page;
  emit('update:modelValue', multiple ? [...new Set([...ids.value, id])] : id);
  if (!multiple) {
    close();
  }
}

function remove(id) {
  emit('update:modelValue', multiple ? ids.value.filter((item) => item !== id) : '');
}

function toggle() {
  if (open.value) {
    close();
    return;
  }
  open.value = true;
  document.addEventListener('pointerdown', outside, true);
}

function close() {
  open.value = false;
  document.removeEventListener('pointerdown', outside, true);
}

function outside(event) {
  if (!root.value?.contains(event.target)) {
    close();
  }
}

onBeforeUnmount(close);

// Non-page sources (groups, folders...): plain select with the options sent inline.
const options = data.source === 'options' ? data.options || [] : null;
function onSelect(event) {
  emit('update:modelValue', multiple ? [...event.target.selectedOptions].map((option) => option.value) : event.target.value);
}
</script>

<template>
  <select v-if="options" :id="field.id" class="al-input" :multiple="multiple" :disabled="field.disabled || field.readOnly" @change="onSelect">
    <option v-if="!multiple" value="">{{ data.emptyString || '' }}</option>
    <option v-for="option in options" :key="option.id" :value="String(option.id)" :selected="ids.includes(String(option.id))">{{ option.title }}</option>
  </select>

  <div v-else ref="root" class="al-treedd">
    <!-- "treedropdownfield__value-container": class of the classic field (Behat steps read it). -->
    <div class="al-treedd__value treedropdownfield__value-container">
      <span v-for="id in ids" :key="id" class="al-treedd__chip">
        <span>{{ titles[id]?.title || '#' + id }}</span>
        <span v-if="!multiple && titles[id]?.path?.length > 1" class="al-treedd__path">{{ titles[id].path.slice(0, -1).join(' / ') }}</span>
        <button v-if="multiple || data.hasEmptyDefault" type="button" :aria-label="'Remove ' + (titles[id]?.title || id)" @click="remove(id)">×</button>
      </span>
      <span v-if="!ids.length" class="al-treedd__path">{{ data.emptyString || 'None' }}</span>
      <button :id="field.id" type="button" class="al-btn al-btn--small treedropdownfield__dropdown-indicator" :aria-expanded="open" :disabled="field.disabled || field.readOnly" @click="toggle">
        {{ ids.length && !multiple ? 'Change…' : 'Choose…' }}
      </button>
    </div>
    <div v-if="open" class="al-treedd__panel">
      <PagePicker class="al-treedd__tree" :selected-id="ids[0]" @select="choose" @close="close" />
    </div>
  </div>
</template>
