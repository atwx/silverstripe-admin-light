<script setup>
import { computed, onMounted, provide, ref, watch } from 'vue';
import { get, post, showToast, state } from '../api.js';
import { provideFormState, useFormState } from '../form-state.js';
import FieldNodes from '../components/FieldNodes.vue';
import UnsavedNotice from '../components/UnsavedNotice.vue';

/**
 * A section that edits one record through its LeftAndMain's edit form
 * (site settings, my profile). Actions are the form's own buttons and run
 * on the server like a classic form submission.
 */
const props = defineProps({ segment: { type: String, required: true } });

const payload = ref(null);
const formEl = ref(null);
const loading = ref(false);
const busy = ref('');
const error = ref('');
const loadKey = ref(0);
const form = useFormState();
provideFormState(form);
// The form's main tab bar goes to the header (as in the classic admin).
const headerTabsId = `al-header-tabs-${Math.random().toString(36).slice(2, 8)}`;
provide('headerTabs', `#${headerTabsId}`);

const dirty = computed(() => form.dirty.value);
defineExpose({ dirty });

function apply(data) {
  payload.value = data;
  form.apply(data);
  error.value = form.generalError.value;
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    apply(await get(`/section/${props.segment}`));
    loadKey.value++;
  } catch (e) {
    payload.value = null;
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function submit(action) {
  if (busy.value || !action) {
    return;
  }
  busy.value = action;
  error.value = '';
  try {
    const data = await post(`/section/${props.segment}`, form.payload({ _action: action }, formEl.value));
    apply(data);
    if (!data.errors) {
      // Toasts are a live region, so screen readers announce them too.
      showToast(data.message || 'Saved', 'success');
    }
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = '';
  }
}

const defaultAction = computed(() => (payload.value?.actions || []).find((a) => a.primary && !a.disabled)?.name
  || payload.value?.actions?.[0]?.name);

provide('reloadForm', () => load());

watch(() => [props.segment, state.locale], load);
onMounted(load);
</script>

<template>
  <section class="al-editor al-section-form" :aria-busy="loading">
    <header v-if="payload" class="al-editor__header">
      <div class="al-editor__title">
        <h1>{{ payload.section.title }}</h1>
      </div>
      <!-- "cms-content-header-tabs": class of the classic header tabs (Behat). -->
      <div :id="headerTabsId" class="al-header-tabs cms-content-header-tabs"></div>
    </header>

    <!-- ID of the classic form error message (Behat). -->
    <p v-if="error" :id="'Form_EditForm_error'" class="al-alert al-alert--error" role="alert">{{ error }}</p>

    <form v-if="payload" ref="formEl" id="Form_EditForm" class="al-form" :class="{ 'is-loading': loading, changed: dirty }" novalidate @submit.prevent="submit(defaultAction)">
      <fieldset class="al-form__fields">
        <FieldNodes :key="loadKey" :nodes="form.fields.value" />
      </fieldset>
    </form>
    <p v-else-if="loading" class="al-empty">Loading…</p>

    <footer v-if="payload" class="al-actions btn-toolbar">
      <button
        v-for="action in payload.actions"
        :id="`Form_EditForm_action_${action.name}`"
        :key="action.name"
        type="button"
        class="al-btn"
        :class="{ 'al-btn--primary': action.primary }"
        :disabled="!!busy || action.disabled"
        :readonly="action.readonly || null"
        @click="submit(action.name)"
      >{{ action.title }}</button>
      <UnsavedNotice :dirty="dirty" />
    </footer>
  </section>
</template>
