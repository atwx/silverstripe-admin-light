<script setup>
import { computed, onMounted, provide, reactive, ref, watch } from 'vue';
import { get, post, showToast } from '../api.js';
import FieldHolder from './FieldHolder.vue';
import { classIcon } from '../icons.js';

/**
 * "Add new" page: where (top level or under a page) and which page type,
 * with the data of CMSMain's AddForm. Page types the chosen parent does not
 * allow are disabled. Emits "created" with the new page ID.
 */
const props = defineProps({
  parentId: { type: Number, default: null },
  // Preset page type and validation errors (a failed "Add new page here").
  recordType: { type: String, default: '' },
  errors: { type: Array, default: () => [] },
});
const emit = defineEmits(['created', 'cancel']);

const info = ref(null);
const error = ref('');
const messages = ref(props.errors);
const busy = ref(false);
const mode = ref('top');
const recordType = ref('');
// Form state for the parent picker (a regular field component).
const values = reactive({ ParentID: props.parentId || null });
provide('form', { values, errors: {} });
provide('activeTabs', reactive({}));

const types = computed(() => info.value?.types || []);
const restricted = computed(() => types.value.some((type) => type.disabled));

function optionId(value) {
  return `Form_AddForm_RecordType_${String(value).replace(/[^a-zA-Z0-9]/g, '')}`;
}

async function load(parentId) {
  try {
    const data = await get('/add-page', parentId ? { ParentID: parentId } : {});
    const first = !info.value;
    info.value = data;
    if (first) {
      mode.value = data.parentMode;
      recordType.value = props.recordType || data.selected;
    }
    // Keep a valid selection when the parent restricts the page types.
    const current = data.types.find((type) => type.value === recordType.value);
    if (!current || current.disabled) {
      recordType.value = data.types.find((type) => !type.disabled)?.value || '';
    }
  } catch (e) {
    error.value = e.message;
  }
}

watch(() => [mode.value, values.ParentID], ([newMode, parent]) => {
  if (info.value) {
    load(newMode === 'child' ? Number(parent) || null : null);
  }
});

async function create() {
  if (busy.value || !recordType.value) {
    return;
  }
  busy.value = true;
  error.value = '';
  messages.value = [];
  try {
    const result = await post('/add-page', {
      ParentModeField: mode.value,
      ParentID: mode.value === 'child' ? (values.ParentID || 0) : 0,
      RecordType: recordType.value,
    });
    if (result.errors) {
      messages.value = result.errors;
      return;
    }
    showToast(result.toast, 'success');
    emit('created', result.id);
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = false;
  }
}

onMounted(() => load(props.parentId));
</script>

<template>
  <section class="al-editor al-add-page">
    <header class="al-editor__header">
      <div class="al-editor__title"><h1>Add new page</h1></div>
    </header>
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>
    <div v-if="messages.length" class="al-alert al-alert--error message bad" role="alert">
      <p v-for="(message, i) in messages" :key="i">{{ message.value }}</p>
    </div>
    <!-- ID of the classic add form (Behat steps use it). -->
    <form v-if="info" id="Form_AddForm" class="al-form" novalidate @submit.prevent="create">
      <fieldset class="al-group al-add-page__step">
        <legend>1. {{ info.titles.mode }}</legend>
        <label class="al-check" for="Form_AddForm_ParentModeField_top">
          <input id="Form_AddForm_ParentModeField_top" v-model="mode" type="radio" name="ParentModeField" value="top" :checked.attr="mode === 'top' ? '' : null" :disabled="!info.canCreateTopLevel">
          <span>{{ info.titles.top }}</span>
        </label>
        <label class="al-check" for="Form_AddForm_ParentModeField_child">
          <input id="Form_AddForm_ParentModeField_child" v-model="mode" type="radio" name="ParentModeField" value="child" :checked.attr="mode === 'child' ? '' : null">
          <span>{{ info.titles.child }}</span>
        </label>
        <div v-if="mode === 'child' && info.parentField" id="Form_AddForm_ParentID_Holder" class="al-add-page__parent">
          <FieldHolder :field="{ ...info.parentField, title: info.titles.child }" />
        </div>
      </fieldset>
      <fieldset id="Form_AddForm_RecordType" class="al-group al-add-page__step">
        <legend>2. {{ info.titles.types }}</legend>
        <p v-if="restricted" class="al-hint message-restricted">{{ info.titles.restricted }}</p>
        <div v-for="type in types" :key="type.value" class="radio al-add-page__type" :class="{ selected: recordType === type.value, disabled: type.disabled }">
          <input :id="optionId(type.value)" v-model="recordType" type="radio" name="RecordType" :value="type.value" :disabled="type.disabled">
          <!-- Title and description from the server (CMSMainAddForm markup). -->
          <span class="al-add-page__icon" aria-hidden="true" v-html="classIcon(type.icon, { tag: 'span' })"></span>
          <label :for="optionId(type.value)" v-html="type.title"></label>
        </div>
      </fieldset>
    </form>
    <footer v-if="info" class="al-actions btn-toolbar">
      <button id="Form_AddForm_action_doAdd" type="button" class="al-btn al-btn--primary" :disabled="busy || !recordType" @click="create">Create</button>
      <button id="Form_AddForm_action_doCancel" type="button" class="al-btn" @click="emit('cancel')">Cancel</button>
    </footer>
  </section>
</template>
