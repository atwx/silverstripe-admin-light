<script setup>
import { nextTick, ref, watch } from 'vue';
import { get, post, showToast } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from './FieldNodes.vue';

/*
 * History of a page: its versions (newest first); one version can be viewed
 * with its fields (readonly) and the draft rolled back to it.
 */
const props = defineProps({ id: { type: Number, required: true } });
const emit = defineEmits(['reverted']);

const versions = ref([]);
const loading = ref(false);
const error = ref('');
const shown = ref(null);
const busy = ref(false);
const form = useFormState();
provideFormState(form);
const detailHeading = ref(null);
let returnFocus = null;

async function load() {
  loading.value = true;
  error.value = '';
  shown.value = null;
  try {
    versions.value = (await get(`/history/${props.id}`)).versions;
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function view(version, event) {
  returnFocus = event?.currentTarget || null;
  loading.value = true;
  error.value = '';
  try {
    const data = await get(`/history/${props.id}`, { Version: version.version });
    form.apply(data);
    shown.value = { ...version, canRevert: data.canRevert };
    await nextTick();
    detailHeading.value?.focus();
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function back() {
  shown.value = null;
  await nextTick();
  returnFocus?.focus();
}

async function revert() {
  if (!shown.value || busy.value) {
    return;
  }
  if (!window.confirm(`Roll the draft back to version #${shown.value.version}?`)) {
    return;
  }
  busy.value = true;
  try {
    const result = await post(`/history/${props.id}`, { Version: shown.value.version });
    showToast(result.toast, 'success');
    emit('reverted');
  } catch (e) {
    showToast(e.message, 'error');
  } finally {
    busy.value = false;
  }
}

watch(() => props.id, load, { immediate: true });
</script>

<template>
  <section class="al-history" :aria-busy="loading">
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <div v-if="shown" class="al-history__detail">
      <div class="al-history__bar">
        <button type="button" class="al-btn al-btn--small" @click="back">← All versions</button>
        <h2 ref="detailHeading" tabindex="-1">Version #{{ shown.version }}</h2>
        <span class="al-hint">{{ shown.date }}<template v-if="shown.author"> · {{ shown.author }}</template></span>
        <span class="al-spacer"></span>
        <button v-if="shown.canRevert" type="button" class="al-btn al-btn--small al-btn--primary" :disabled="busy" @click="revert">Revert to this version</button>
      </div>
      <div class="al-form">
        <FieldNodes :nodes="form.fields.value" />
      </div>
    </div>

    <!-- Column titles of the classic history viewer. -->
    <table v-else-if="versions.length" class="al-page-list__table al-history__table">
      <thead>
        <tr>
          <th scope="col">#</th>
          <th scope="col">Record</th>
          <th scope="col">Author</th>
          <th scope="col"><span class="al-visually-hidden">Actions</span></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="version in versions" :key="version.version">
          <td>{{ version.version }}</td>
          <td>
            {{ version.date }}
            <span class="al-badge" :class="version.published ? 'al-badge--published' : 'al-badge--modified'">{{ version.published ? 'Published' : 'Draft' }}</span>
          </td>
          <td>{{ version.author || '—' }}</td>
          <td>
            <button type="button" class="al-btn al-btn--small" @click="view(version, $event)">
              View<span class="al-visually-hidden"> version {{ version.version }}</span>
            </button>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="!loading" class="al-empty">No versions.</p>
  </section>
</template>
