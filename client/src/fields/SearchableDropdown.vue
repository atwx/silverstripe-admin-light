<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { boot } from 'admin-light';

/**
 * Combobox (ARIA 1.2 pattern) for Silverstripe's searchable dropdowns. Options
 * come from the schema, or, for lazy loaded fields, from the field's own
 * "search" endpoint (served by the form's controller).
 *
 * Value: {value, label} or a list of them, posted as X[value] / X[0][value],
 * which SearchableDropdownTrait::getValueArray() understands.
 * The input ID is "<field ID>__input" like react-select's.
 */
const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const multiple = computed(() => props.field.schemaType === 'MultiSelect');
const inputId = computed(() => `${props.field.id}__input`);
const listId = computed(() => `${props.field.id}__listbox`);
const disabled = computed(() => !!(props.field.disabled || props.field.readOnly));

const term = ref('');
const open = ref(false);
const loading = ref(false);
const results = ref([]);
const active = ref(-1);
const root = ref(null);
let timer = null;
let requestNo = 0;

function normalise(value) {
  if (!value) {
    return [];
  }
  const list = Array.isArray(value) ? value : [value];
  return list
    .filter((item) => item && typeof item === 'object' && item.value !== undefined && String(item.value) !== '0')
    .map((item) => ({ value: String(item.value), label: String(item.label ?? item.value) }));
}

const selected = computed(() => normalise(props.modelValue));

const available = computed(() => results.value.filter((option) => !selected.value.some((item) => item.value === option.value)));

function localOptions(search) {
  const needle = search.trim().toLowerCase();
  return normalise(props.field.options || [])
    .filter((option) => !needle || option.label.toLowerCase().includes(needle));
}

async function search(text) {
  if (!props.field.lazyLoad) {
    results.value = localOptions(text);
    return;
  }
  if (!props.field.optionUrl) {
    results.value = [];
    return;
  }
  const no = ++requestNo;
  loading.value = true;
  try {
    const url = new URL(props.field.optionUrl, `${window.location.origin}/`);
    url.searchParams.set('term', text);
    url.searchParams.set('SecurityID', boot.securityID);
    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    const data = response.ok ? await response.json() : [];
    if (no === requestNo) {
      results.value = normalise(data);
    }
  } finally {
    if (no === requestNo) {
      loading.value = false;
    }
  }
}

watch(term, (text) => {
  open.value = true;
  active.value = -1;
  clearTimeout(timer);
  timer = setTimeout(async () => {
    await search(text);
    active.value = available.value.length ? 0 : -1;
  }, props.field.lazyLoad ? 250 : 0);
});

function show() {
  if (disabled.value) {
    return;
  }
  open.value = true;
  if (!results.value.length) {
    search(term.value);
  }
}

function choose(option) {
  if (!multiple.value) {
    emit('update:modelValue', option);
    open.value = false;
    term.value = '';
    results.value = [];
    return;
  }
  // A multiselect stays open with the other options (the chosen one leaves the list).
  emit('update:modelValue', [...selected.value, option]);
  const index = available.value.indexOf(option);
  if (term.value) {
    // The term's watcher searches again for all options.
    term.value = '';
  } else {
    active.value = Math.min(index, available.value.length - 2);
  }
}

function remove(option) {
  if (multiple.value) {
    emit('update:modelValue', selected.value.filter((item) => item.value !== option.value));
  } else {
    emit('update:modelValue', null);
  }
}

function onKeydown(event) {
  const count = available.value.length;
  if (event.key === 'ArrowDown') {
    event.preventDefault();
    show();
    active.value = count ? (active.value + 1) % count : -1;
  } else if (event.key === 'ArrowUp') {
    event.preventDefault();
    active.value = count ? (active.value - 1 + count) % count : -1;
  } else if (event.key === 'Enter') {
    if (open.value && available.value[active.value]) {
      event.preventDefault();
      choose(available.value[active.value]);
    }
  } else if (event.key === 'Escape') {
    open.value = false;
  } else if (event.key === 'Backspace' && !term.value && multiple.value && selected.value.length) {
    remove(selected.value[selected.value.length - 1]);
  }
}

function onFocusOut(event) {
  if (!root.value?.contains(event.relatedTarget)) {
    open.value = false;
  }
}

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
  <div ref="root" class="al-search-dd" :class="{ 'is-invalid': invalid }" :data-field-name="field.name" @focusout="onFocusOut">
    <ul v-if="selected.length && multiple" class="al-search-dd__chips" :aria-label="`Selected: ${field.title || field.name}`">
      <li v-for="item in selected" :key="item.value" class="al-search-dd__chip">
        <span>{{ item.label }}</span>
        <button v-if="!disabled" type="button" :aria-label="`Remove ${item.label}`" @click="remove(item)">×</button>
      </li>
    </ul>
    <div class="al-search-dd__control">
      <input
        :id="inputId"
        v-model="term"
        class="al-input"
        type="text"
        role="combobox"
        autocomplete="off"
        aria-autocomplete="list"
        :aria-expanded="open ? 'true' : 'false'"
        :aria-controls="listId"
        :aria-activedescendant="open && active >= 0 ? `${listId}-${active}` : null"
        :aria-labelledby="`${field.id}-label`"
        :aria-invalid="invalid ? 'true' : null"
        :placeholder="!multiple && selected[0] ? selected[0].label : (field.placeholder || '')"
        :disabled="disabled"
        @focus="show"
        @click="show"
        @keydown="onKeydown"
      >
      <button v-if="!multiple && selected[0] && !disabled && field.isClearable !== false" type="button" class="al-search-dd__clear" :aria-label="`Clear ${field.title || field.name}`" @click="remove(selected[0])">×</button>
    </div>
    <ul v-show="open" :id="listId" class="al-search-dd__list" role="listbox" :aria-multiselectable="multiple ? 'true' : null">
      <li
        v-for="(option, index) in available"
        :id="`${listId}-${index}`"
        :key="option.value"
        role="option"
        class="al-search-dd__option"
        :class="{ 'is-active': index === active }"
        :aria-selected="index === active ? 'true' : 'false'"
        @mousedown.prevent="choose(option)"
      >{{ option.label }}</li>
      <li v-if="!available.length" class="al-search-dd__empty" role="presentation">{{ loading ? 'Searching…' : 'No results' }}</li>
    </ul>
  </div>
</template>
