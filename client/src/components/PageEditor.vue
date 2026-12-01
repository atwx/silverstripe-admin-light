<script setup>
import { computed, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { boot, draftChanged, get, post, pageLink, state, withLocale } from '../api.js';
import { createSubforms, provideFormState, useFormState } from '../form-state.js';
import UnsavedNotice from './UnsavedNotice.vue';
import FieldNodes from './FieldNodes.vue';

const props = defineProps({ id: { type: Number, required: true } });
const emit = defineEmits(['saved', 'navigate']);

const payload = ref(null);
const which = ref('content');
const loading = ref(false);
const busy = ref('');
const error = ref('');
const notice = ref('');
const form = useFormState();
const subforms = createSubforms();
// Bumped after every successful save; nested editors refresh their state.
const savedAt = ref(0);
// Changes when another record, locale or form is loaded (not after a save):
// field components read their server data once, so they are rebuilt then.
const loadKey = ref(0);

const record = computed(() => payload.value?.record || null);
provideFormState(form);
provide('record', record);
provide('subforms', subforms);
provide('savedAt', savedAt);

const dirty = computed(() => form.dirty.value || subforms.dirty);
defineExpose({ dirty });

function apply(data) {
  payload.value = data;
  state.previewUrl = data.record?.previewLink || null;
  form.apply(data);
  error.value = form.generalError.value;
}

async function load() {
  loading.value = true;
  error.value = '';
  notice.value = '';
  try {
    apply(await get(`/record/${props.id}`, { form: which.value }));
    loadKey.value++;
  } catch (e) {
    payload.value = null;
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function submit(action) {
  if (busy.value) {
    return;
  }
  busy.value = action;
  notice.value = '';
  error.value = '';
  try {
    // Blocks first: publishing the page publishes what they saved.
    if (!(await subforms.saveAll())) {
      error.value = 'A block could not be saved, please check it.';
      return;
    }
    const data = await post(`/record/${props.id}`, form.payload({ _action: action, form: which.value }));
    apply(data);
    if (!data.errors) {
      notice.value = data.message || '';
      savedAt.value = Date.now();
      draftChanged();
      emit('saved', data.node);
    }
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = '';
  }
}

function switchForm(name) {
  if (name === which.value) {
    return;
  }
  if (dirty.value && !window.confirm('Discard unsaved changes?')) {
    return;
  }
  which.value = name;
  load();
}

function onKey(event) {
  if ((event.ctrlKey || event.metaKey) && event.key === 's') {
    event.preventDefault();
    if (record.value?.canEdit) {
      submit('save');
    }
  }
}

watch(() => [props.id, state.locale], load);
onMounted(() => {
  load();
  window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
  <section class="al-editor" :aria-busy="loading">
    <header v-if="record" class="al-editor__header">
      <nav class="al-crumbs" aria-label="Breadcrumbs">
        <template v-for="(item, i) in record.path.slice(0, -1)" :key="item.id">
          <a :href="pageLink(item.id)" @click.prevent="emit('navigate', item.id)">{{ item.title }}</a>
          <span v-if="i < record.path.length - 2" aria-hidden="true"> / </span>
        </template>
      </nav>
      <div class="al-editor__title">
        <h1>{{ record.title }}</h1>
        <span class="al-type">{{ record.type }}</span>
        <span v-for="flag in record.flags" :key="flag.key" class="al-badge" :class="'al-badge--' + flag.key" :title="flag.title">{{ flag.text }}</span>
      </div>
      <div class="al-editor__switch">
        <div class="al-segments" role="tablist">
          <button type="button" role="tab" :aria-selected="which === 'content'" :class="{ 'is-active': which === 'content' }" @click="switchForm('content')">Content</button>
          <button type="button" role="tab" :aria-selected="which === 'settings'" :class="{ 'is-active': which === 'settings' }" @click="switchForm('settings')">Settings</button>
        </div>
        <a class="al-link" :href="record.link" target="_blank" rel="noopener">View page</a>
        <!-- With take_over_admin the classic page editor is no longer reachable. -->
        <a v-if="!boot.takeover" class="al-link" :href="withLocale(record.classicLink)">Classic admin</a>
      </div>
    </header>

    <!-- ID of the classic form error message (Behat). -->
    <p v-if="error" :id="'Form_EditForm_error'" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <form v-if="payload" id="Form_EditForm" class="al-form" :class="{ 'is-loading': loading, changed: dirty }" novalidate @submit.prevent="submit('save')">
      <FieldNodes :key="loadKey" :nodes="form.fields.value" />
    </form>
    <p v-else-if="loading" class="al-empty">Loading…</p>

    <footer v-if="record" class="al-actions">
      <template v-if="record.canEdit">
        <button type="button" class="al-btn" :disabled="!!busy" @click="submit('save')">{{ busy === 'save' ? 'Saving…' : 'Save' }}</button>
        <button v-if="record.canPublish" type="button" class="al-btn al-btn--primary" :disabled="!!busy" @click="submit('publish')">{{ busy === 'publish' ? 'Publishing…' : 'Publish' }}</button>
        <button v-if="record.canUnpublish" type="button" class="al-btn al-btn--quiet" :disabled="!!busy" @click="submit('unpublish')">Unpublish</button>
      </template>
      <span v-else class="al-hint">Read only</span>
      <UnsavedNotice :dirty="dirty" />
      <!-- Always rendered, so screen readers announce the message when it appears. -->
      <span class="al-notice" role="status">{{ dirty ? '' : notice }}</span>
    </footer>
  </section>
</template>
