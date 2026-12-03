<script setup>
import { computed, reactive } from 'vue';
import { FieldNodes, provideFormState } from 'admin-light';

/* One has_many item: a collapsible row with the item's own fields. */
const props = defineProps({
  item: { type: Object, required: true },
  index: { type: Number, required: true },
  count: { type: Number, required: true },
  fields: { type: Array, default: () => [] },
  title: { type: String, default: '' },
  itemName: { type: String, default: '' },
  sortable: { type: Boolean, default: false },
  open: { type: Boolean, default: false },
});
const emit = defineEmits(['toggle', 'move', 'remove', 'change', 'grab']);

// The row's values live in the item object of the parent list.
const values = reactive(props.item);
provideFormState({ values, errors: reactive({}) }, reactive({}));

/** Title: first filled text value, else what the server sent. */
const label = computed(() => {
  const first = Object.entries(values).find(([key, value]) => key !== 'ID' && typeof value === 'string' && value.trim());
  return first ? first[1] : (props.title || `New ${props.itemName || 'item'}`);
});
</script>

<template>
  <div class="al-rel__item" :class="{ 'is-open': open }" @input="emit('change')" @change="emit('change')">
    <div class="al-rel__head">
      <!-- Drag handle (the list makes the row draggable while it is pressed). -->
      <span v-if="sortable" class="al-rel__grip" aria-hidden="true" title="Drag to sort" @mousedown="emit('grab', true)" @mouseup="emit('grab', false)">⋮⋮</span>
      <button type="button" class="al-rel__title" :aria-expanded="open" @click="emit('toggle')">
        <span class="al-rel__num">{{ index + 1 }}.</span> {{ label }}
      </button>
      <span class="al-rel__tools">
        <button v-if="sortable" type="button" :disabled="index === 0" aria-label="Move up" @click="emit('move', -1)">↑</button>
        <button v-if="sortable" type="button" :disabled="index === count - 1" aria-label="Move down" @click="emit('move', 1)">↓</button>
        <button type="button" aria-label="Remove" @click="emit('remove')">×</button>
      </span>
    </div>
    <div v-if="open" class="al-rel__body">
      <FieldNodes :nodes="fields" />
    </div>
  </div>
</template>
