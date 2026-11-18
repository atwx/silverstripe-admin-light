<script setup>
import { reactive, ref } from 'vue';
import { draftChanged, Modal, post, PagePicker, Unsupported } from 'admin-light';

/*
 * Edits a has_one Link like the React LinkField: the link record is saved
 * right away (api/link) and attached to its owner; the owner form does not
 * submit the field.
 */
const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const data = props.field.data || {};
const link = ref(data.link || null);
const editing = ref(false);
const busy = ref(false);
const error = ref('');
const draft = reactive({});

const TYPES = [
  ['sitetree', 'Page'],
  ['external', 'URL'],
  ['email', 'E-mail'],
  ['phone', 'Phone'],
];

function edit() {
  const current = link.value || {};
  Object.assign(draft, {
    type: current.type && current.type !== 'other' ? current.type : 'sitetree',
    pageId: current.pageId || null,
    pageTitle: current.pageTitle || '',
    externalUrl: current.externalUrl || '',
    email: current.email || '',
    phone: current.phone || '',
    linkText: current.linkText || '',
    openInNew: !!current.openInNew,
  });
  editing.value = true;
  error.value = '';
}

async function save(type = draft.type) {
  busy.value = true;
  error.value = '';
  try {
    const result = await post('/link', {
      OwnerClass: data.owner.class,
      OwnerID: data.owner.id,
      OwnerRelation: data.owner.relation,
      Type: type,
      PageID: draft.pageId,
      ExternalUrl: draft.externalUrl,
      Email: draft.email,
      Phone: draft.phone,
      LinkText: draft.linkText,
      OpenInNew: draft.openInNew,
    });
    link.value = result.link;
    emit('update:modelValue', result.link?.id || null);
    draftChanged();
    editing.value = false;
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <Unsupported v-if="data.kind !== 'link'" :field="field" />
  <p v-else-if="!data.owner?.id" class="al-hint">Save first to add a link.</p>
  <div v-else class="al-linkf">
    <div class="al-linkf__current">
      <template v-if="link">
        <span class="al-badge">{{ link.typeTitle }}</span>
        <strong>{{ link.title }}</strong>
        <span class="al-hint">{{ link.url }}</span>
      </template>
      <span v-else class="al-hint">No link</span>
      <span v-if="!field.readOnly" class="al-linkf__actions">
        <button type="button" class="al-btn al-btn--small" @click="edit">{{ link ? 'Edit…' : 'Add link…' }}</button>
        <button v-if="link" type="button" class="al-btn al-btn--small al-btn--quiet" :disabled="busy" @click="save('none')">Remove</button>
      </span>
    </div>
    <p v-if="error && !editing" class="al-message al-message--error">{{ error }}</p>

    <Modal :open="editing" :title="link ? 'Edit link' : 'Add link'" @close="editing = false">
      <form :id="field.id + '_linkform'" class="al-linkf__form" @submit.prevent="save()">
        <div class="al-segments al-segments--small" role="tablist">
          <button v-for="[key, label] in TYPES" :key="key" type="button" role="tab" :aria-selected="draft.type === key" :class="{ 'is-active': draft.type === key }" @click="draft.type = key">{{ label }}</button>
        </div>
        <template v-if="draft.type === 'sitetree'">
          <p class="al-hint">{{ draft.pageTitle ? 'Page: ' + draft.pageTitle : 'Choose a page' }}</p>
          <PagePicker class="al-linkf__picker" height="300px" :selected-id="draft.pageId" @select="(page) => { draft.pageId = page.id; draft.pageTitle = page.title; }" @close="editing = false" />
        </template>
        <input v-else-if="draft.type === 'external'" v-model="draft.externalUrl" class="al-input" type="url" placeholder="https://…" aria-label="URL">
        <input v-else-if="draft.type === 'email'" v-model="draft.email" class="al-input" type="email" placeholder="name@example.com" aria-label="E-mail">
        <input v-else v-model="draft.phone" class="al-input" type="tel" placeholder="+49 …" aria-label="Phone">
        <input v-model="draft.linkText" class="al-input" type="text" placeholder="Link text (optional)" aria-label="Link text">
        <label class="al-check"><input v-model="draft.openInNew" type="checkbox"> Open in new window</label>
        <p v-if="error" class="al-message al-message--error">{{ error }}</p>
      </form>
      <template #actions>
        <button type="button" class="al-btn al-btn--quiet" @click="editing = false">Cancel</button>
        <button type="submit" :form="field.id + '_linkform'" class="al-btn al-btn--primary" :disabled="busy">{{ busy ? 'Saving…' : 'Save link' }}</button>
      </template>
    </Modal>
  </div>
</template>
