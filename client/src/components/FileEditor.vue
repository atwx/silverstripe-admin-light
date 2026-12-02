<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { get, post, showToast } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from './FieldNodes.vue';
import UnsavedNotice from './UnsavedNotice.vue';

/**
 * Edit form of a file or folder (AssetAdmin's fileEditForm, built by its
 * FormFactory) beside the gallery: preview, details, save/publish and the
 * "Other actions" menu (unpublish, download, delete).
 */
const props = defineProps({ id: { type: Number, required: true } });
const emit = defineEmits(['close', 'saved', 'deleted', 'delete']);

const payload = ref(null);
const formEl = ref(null);
const heading = ref(null);
const loading = ref(false);
const busy = ref('');
const error = ref('');
const loadKey = ref(0);
const menuOpen = ref(false);
const form = useFormState();
provideFormState(form);

const record = computed(() => payload.value?.record || null);
provide('fileRecord', record);
const formId = computed(() => payload.value?.formId || 'Form_fileEditForm');
const dirty = computed(() => form.dirty.value);
defineExpose({ dirty, reload: () => load(false) });

const actions = computed(() => payload.value?.actions || []);
const save = computed(() => actions.value.find((a) => a.name === 'save'));
const publish = computed(() => actions.value.find((a) => a.name === 'publish'));
// Image editing and file replacement have no light UI yet.
const menu = computed(() => actions.value.filter((a) => a.group && ['unpublish', 'delete'].includes(a.name)));
const isPublished = computed(() => !!record.value?.published && !record.value?.modified);
const status = computed(() => {
  if (!record.value || record.value.type === 'folder') return null;
  if (record.value.draft) return 'Draft';
  if (record.value.modified) return 'Modified';
  return null;
});

function apply(data) {
  payload.value = data;
  form.apply(data);
  error.value = form.generalError.value;
  loadKey.value++;
}

async function load(focus = true) {
  loading.value = true;
  error.value = '';
  try {
    apply(await get(`/assets/file/${props.id}`));
    if (focus) {
      await nextTick();
      heading.value?.focus();
    }
  } catch (e) {
    payload.value = null;
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function run(action) {
  menuOpen.value = false;
  if (busy.value) return;
  if (action === 'delete') {
    emit('delete', record.value);
    return;
  }
  if (action === 'unpublish' && !window.confirm(`Are you sure you want to unpublish this ${record.value.type === 'folder' ? 'folder' : 'file'}? It will no longer be available on the published site.`)) {
    return;
  }
  busy.value = action;
  error.value = '';
  try {
    const data = await post(`/assets/file/${props.id}`, form.payload({ _action: action }, formEl.value));
    apply(data);
    if (!data.errors) {
      showToast(data.toast, 'success');
      emit('saved', data.record);
    }
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = '';
  }
}

function close() {
  if (dirty.value && !window.confirm('Discard unsaved changes?')) {
    return;
  }
  emit('close');
}

function onKey(event) {
  if ((event.ctrlKey || event.metaKey) && event.key === 's' && save.value) {
    event.preventDefault();
    run('save');
  }
}

watch(() => props.id, () => load());
onMounted(() => {
  load();
  window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
  <aside class="al-file-editor editor" :aria-busy="loading" aria-labelledby="al-file-editor-title">
    <!-- "editor-header": classic class (Behat looks for the restricted access icon in it). -->
    <header class="al-file-editor__head editor-header">
      <h2 id="al-file-editor-title" ref="heading" class="al-file-editor__title" tabindex="-1">{{ record?.title || 'Loading…' }}</h2>
      <!-- "editor__status-flag": the classic draft/modified flag (Behat). -->
      <span v-if="record?.hasRestrictedAccess" class="al-files__restricted font-icon-user-lock" title="Restricted access"><span class="al-visually-hidden">Restricted access</span></span>
      <!-- Exactly this markup: the upstream Behat feature compares the rendered HTML. -->
      <span v-if="status" class="editor__status-flag">{{ status }}</span>
      <button type="button" class="al-btn al-btn--small al-btn--quiet al-file-editor__close" aria-label="Close" title="Close" @click="close">×</button>
    </header>

    <p v-if="error" :id="`${formId}_error`" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <template v-if="payload">
      <div v-if="record.type !== 'folder'" class="al-file-editor__preview">
        <a v-if="record.url" :href="record.url" target="_blank" rel="noopener" class="al-file-editor__preview-link">
          <img v-if="record.category === 'image'" :src="record.url" alt="">
          <span v-else class="al-file-editor__ext" aria-hidden="true">{{ (record.extension || '').toUpperCase() }}</span>
          <span class="al-visually-hidden">Open {{ record.title }} in a new window</span>
        </a>
      </div>
      <form
        ref="formEl"
        :id="formId"
        class="al-form al-file-editor__form"
        :class="{ 'is-loading': loading, changed: dirty }"
        novalidate
        @submit.prevent="save && run('save')"
      >
        <fieldset class="al-form__fields editor__details">
          <FieldNodes :key="loadKey" :nodes="form.fields.value" />
        </fieldset>
      </form>

      <footer class="al-actions btn-toolbar al-file-editor__actions">
        <button v-if="save" :id="`${formId}_action_save`" name="action_save" type="button" class="al-btn" :disabled="!!busy" @click="run('save')">
          <span class="al-btn__icon" :class="dirty ? 'font-icon-save' : 'font-icon-tick'" aria-hidden="true"></span>{{ dirty ? 'Save' : 'Saved' }}
        </button>
        <button v-if="publish" :id="`${formId}_action_publish`" name="action_publish" type="button" class="al-btn" :class="{ 'al-btn--primary': !isPublished || dirty }" :disabled="!!busy" @click="run('publish')">
          <!-- Classic icons: rocket while there is something to publish, tick when published. -->
          <span class="al-btn__icon" :class="!isPublished || dirty ? 'font-icon-rocket' : 'font-icon-tick'" aria-hidden="true"></span>{{ !isPublished || dirty ? 'Publish' : 'Published' }}
        </button>
        <div v-if="menu.length || record.url" class="al-actions__group">
          <button type="button" class="al-btn" title="Other actions" aria-haspopup="true" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen">Other actions</button>
          <ul v-show="menuOpen" class="al-actions__menu">
            <li v-if="record.url && record.type !== 'folder'">
              <a class="al-actions__menuitem" :href="record.url" download @click="menuOpen = false">Download file</a>
            </li>
            <li v-for="action in menu" :key="action.name">
              <button :id="`${formId}_action_${action.name}`" type="button" class="al-actions__menuitem" :disabled="!!busy || action.disabled" @click="run(action.name)">{{ action.title }}</button>
            </li>
          </ul>
        </div>
        <UnsavedNotice :dirty="dirty" />
      </footer>
    </template>
    <p v-else-if="loading" class="al-empty">Loading…</p>
  </aside>
</template>
