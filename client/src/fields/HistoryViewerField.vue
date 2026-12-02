<script setup>
import HistoryViewer from '../components/HistoryViewer.vue';

/*
 * HistoryViewerField (versioned-admin): the history of the form's record,
 * e.g. the History tab of a content block.
 */
const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
</script>

<template>
  <HistoryViewer
    v-if="props.field.data?.recordId"
    :id="Number(props.field.data.recordId)"
    :record-class="props.field.data.recordClass || ''"
  />
  <p v-else class="al-empty">The history is available once the record is saved.</p>
</template>
