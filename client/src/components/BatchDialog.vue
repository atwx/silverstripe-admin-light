<script setup>
import { computed, ref, watch } from 'vue';
import Modal from './Modal.vue';

/**
 * Batch actions of s2hub/silverstripe-cms-popup (CmsModalBatchAction, e.g.
 * "Auto Translate" of silverstripe-autotranslate). The classic admin opens a
 * React modal for them; here the same endpoints run in a dialog: the options
 * form (HTML from formEndpoint), then one POST per queue item to actionEndpoint.
 *
 *   <BatchDialog :action="batchAction" @close="batchAction = null" @done="load()" />
 */
const props = defineProps({
  // The action as formActions() describes it, with "modal"; null = closed.
  action: { type: Object, default: null },
});
const emit = defineEmits(['close', 'done']);

// cms-popup appends "?handler=…" to a link that may already have a query
// ("?stage=Stage" in draft mode): only the first "?" starts the query.
function endpoint(url) {
  const i = (url || '').indexOf('?');
  return i < 0 ? url : url.slice(0, i + 1) + url.slice(i + 1).replaceAll('?', '&');
}
const data = computed(() => {
  const d = props.action?.modal?.data || {};
  return { ...d, formEndpoint: endpoint(d.formEndpoint), actionEndpoint: endpoint(d.actionEndpoint), queueEndpoint: endpoint(d.queueEndpoint) };
});
const formHtml = ref('');
const formBox = ref(null);
const loading = ref(false);
const error = ref('');
const running = ref(false);
const finished = ref(false);
const items = ref([]);

watch(() => props.action, async (action) => {
  formHtml.value = '';
  error.value = '';
  running.value = false;
  finished.value = false;
  items.value = [];
  if (!action || !data.value.formEndpoint) {
    return;
  }
  loading.value = true;
  try {
    const res = await fetch(data.value.formEndpoint, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!res.ok) {
      throw new Error(`HTTP ${res.status}`);
    }
    // Only the fields: the form's own submit is never used.
    const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
    doc.querySelectorAll('form').forEach((f) => f.replaceWith(...f.childNodes));
    doc.querySelectorAll('.btn-toolbar, input[type="hidden"][name="SecurityID"]').forEach((el) => el.remove());
    formHtml.value = doc.body.innerHTML;
  } catch (e) {
    error.value = e.message || 'The options could not be loaded.';
  } finally {
    loading.value = false;
  }
}, { immediate: true });

// Same values as the classic modal: CheckboxSetField name[key] → list of keys.
function formValues() {
  const values = {};
  formBox.value?.querySelectorAll('input, select, textarea').forEach((input) => {
    const { name, type } = input;
    if (!name) {
      return;
    }
    const match = name.match(/^([^[]+)\[([^\]]*)\]$/);
    if (match) {
      values[match[1]] ||= [];
      if (type === 'checkbox' && input.checked) {
        values[match[1]].push(match[2] || input.value);
      }
    } else if (type === 'checkbox') {
      values[name] = input.checked;
    } else if (type !== 'radio' || input.checked) {
      values[name] = input.value;
    }
  });
  return values;
}

async function readJson(res) {
  if ((res.headers.get('content-type') || '').includes('application/json')) {
    return res.json();
  }
  const text = (await res.text()).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
  return { status: 'Error', message: `Server error (${res.status}): ${text}`, details: [] };
}

async function start() {
  const values = formValues();
  const queue = [...(data.value.baseQueue || [])];
  if (values.recursive && data.value.queueEndpoint) {
    try {
      const res = await fetch(data.value.queueEndpoint, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      const json = await readJson(res);
      (json.items || []).filter((item) => item.enabled !== false).forEach((item) => queue.push(item));
    } catch {
      // The record itself is still in the queue.
    }
  }
  if (!queue.length) {
    return;
  }
  running.value = true;
  items.value = queue.map((item) => ({ ...item, status: 'pending', message: '', details: [] }));
  for (const [i, item] of queue.entries()) {
    items.value[i].status = 'running';
    try {
      const res = await fetch(data.value.actionEndpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ ...item, ...values }),
      });
      const result = await readJson(res);
      const details = result.details || [];
      items.value[i].details = details;
      items.value[i].message = result.message || (res.ok ? '' : `HTTP ${res.status}`);
      items.value[i].status = !res.ok || details.some((d) => d.level === 'error') ? 'error'
        : details.some((d) => d.level === 'warning') ? 'warning' : 'success';
    } catch (e) {
      items.value[i].status = 'error';
      items.value[i].message = e.message || 'Network error';
    }
  }
  running.value = false;
  finished.value = true;
  emit('done');
}

const STATUS = { pending: 'Waiting', running: 'Running…', success: 'Done', warning: 'Done with warnings', error: 'Error' };
</script>

<template>
  <Modal :open="!!action" :title="action?.modal?.title || action?.title || ''" width="520px" @close="running || emit('close')">
    <p v-if="loading" class="al-empty">Loading…</p>
    <p v-if="error" class="al-alert al-alert--error">{{ error }}</p>
    <div v-show="!items.length && formHtml" ref="formBox" class="al-batch__form" v-html="formHtml"></div>
    <ul v-if="items.length" class="al-batch__items">
      <li v-for="item in items" :key="`${item.className}-${item.id}`" class="al-batch__item" :class="`al-batch__item--${item.status}`">
        <strong>{{ item.title }}</strong> <span class="al-batch__status">{{ STATUS[item.status] }}</span>
        <p v-if="item.message" class="al-batch__message">{{ item.message }}</p>
        <ul v-if="item.details.length" class="al-batch__details">
          <li v-for="detail in item.details" :key="detail.label" :class="`al-batch__detail--${detail.level}`">{{ detail.label }}: {{ detail.status }}</li>
        </ul>
      </li>
    </ul>
    <template #actions>
      <template v-if="!items.length">
        <button type="button" class="al-btn" @click="emit('close')">Cancel</button>
        <button type="button" class="al-btn al-btn--primary btn-primary" :disabled="loading || !!error || !formHtml" @click="start">{{ data.submitLabel || 'Start' }}</button>
      </template>
      <button v-else type="button" class="al-btn al-btn--primary btn-primary" :disabled="running" @click="emit('close')">{{ running ? 'Running…' : 'Close' }}</button>
    </template>
  </Modal>
</template>
