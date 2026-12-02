<script setup>
import { inject, onMounted, provide, ref } from 'vue';
import { get } from '../api.js';
import FieldNodes from '../components/FieldNodes.vue';
import { provideFormState, useFormState } from '../form-state.js';

/**
 * History tab of the file editor (asset-admin's HistoryListField): the
 * versions with their change summary; a version opens its details (readonly).
 * Class names of the classic list (history-list__list) for Behat.
 */
const props = defineProps({ field: { type: Object, required: true } });
const fileRecord = inject('fileRecord', ref(null));
const fileId = props.field.data?.fileId || fileRecord.value?.id;

const versions = ref([]);
const loading = ref(false);
const error = ref('');
const detail = ref(null);
const form = useFormState();
provideFormState(form);
provide('alReadonlyInputs', true);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    versions.value = (await get(`/assets/history/${fileId}`)).versions;
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function show(version) {
  try {
    const data = await get(`/assets/history/${fileId}`, { Version: version.versionid });
    form.apply(data);
    detail.value = { ...version, formId: data.formId };
  } catch (e) {
    error.value = e.message;
  }
}

onMounted(load);
</script>

<template>
  <div class="al-file-history">
    <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>
    <template v-if="detail">
      <button type="button" class="al-btn al-btn--small" @click="detail = null">← All versions</button>
      <h3 class="al-file-history__title">Version {{ detail.versionid }} · {{ detail.date_formatted }}</h3>
      <div :id="detail.formId" class="al-file-history__form">
        <FieldNodes :nodes="form.fields.value" />
      </div>
    </template>
    <template v-else>
      <p v-if="loading" class="al-empty">Loading…</p>
      <ul v-else class="al-file-history__list history-list__list">
        <li v-for="version in versions" :key="version.versionid">
          <button type="button" class="al-file-history__item" @click="show(version)">
            <span class="al-file-history__summary">{{ version.summary }}</span>
            <span class="al-file-history__meta">
              <span v-if="version.status" class="al-badge">{{ version.status }}</span>
              v{{ version.versionid }} · {{ version.date_formatted }} · {{ version.author }}
            </span>
          </button>
        </li>
      </ul>
    </template>
  </div>
</template>
