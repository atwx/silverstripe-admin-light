<script setup>
import { computed, inject, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { FieldNodes, classIcon, get, icon, post, provideFormState, resolveField, showToast, state, useFormState } from 'admin-light';

/*
 * One Elemental block: header with type, title, state and actions; the
 * block's own form (getCMSFields) when expanded. Blocks with an inline field
 * (admin_light_inline, e.g. text blocks) show that field directly in the
 * document flow and their other fields under "Settings".
 */
const props = defineProps({
  element: { type: Object, required: true },
  readOnly: { type: Boolean, default: false },
  open: { type: Boolean, default: false },
});
const emit = defineEmits(['updated', 'removed', 'duplicated', 'dragstart-handle']);

const form = useFormState();
provideFormState(form, reactive({}));

const loaded = ref(false);
const loading = ref(false);
const expanded = ref(props.open);
const confirmDelete = ref(false);
const error = ref('');
const inlineName = computed(() => props.element.inline);
const editable = computed(() => props.element.canEdit && !props.readOnly);

function find(nodes, name) {
  for (const node of nodes || []) {
    if (node.kind === 'field' && node.name === name) {
      return node;
    }
    const children = node.kind === 'tabset' ? node.tabs : node.children;
    const found = children && find(children, name);
    if (found) {
      return found;
    }
  }
  return null;
}

/** All fields except the inline one (shown in the flow already). */
function without(nodes, name) {
  return (nodes || []).flatMap((node) => {
    if (node.kind === 'field') {
      return node.name === name ? [] : [node];
    }
    if (node.kind === 'tabset') {
      return [{ ...node, tabs: without(node.tabs, name) }];
    }
    return [{ ...node, children: without(node.children, name) }];
  });
}

const inlineField = computed(() => (inlineName.value ? find(form.fields.value, inlineName.value) : null));
const inlineComponent = computed(() => (inlineField.value ? resolveField(inlineField.value)?.component : null));
const otherFields = computed(() => without(form.fields.value, inlineName.value));

async function load() {
  loading.value = true;
  try {
    form.apply(await get(`/element/${props.element.id}`));
    loaded.value = true;
    error.value = '';
  } catch (e) {
    error.value = e.message;
  } finally {
    loading.value = false;
  }
}

async function save() {
  try {
    const data = await post(`/element/${props.element.id}`, form.payload({}, root.value));
    form.apply(data);
    if (data.errors) {
      expanded.value = true;
      error.value = form.generalError.value;
      return false;
    }
    emit('updated', data.element);
    return true;
  } catch (e) {
    error.value = e.message;
    expanded.value = true;
    return false;
  }
}

async function action(name) {
  try {
    const data = await post(`/element/${props.element.id}/${name}`, {});
    if (name === 'delete') {
      emit('removed', props.element.id);
    } else {
      emit('duplicated', data.added);
    }
  } catch (e) {
    error.value = e.message;
  }
}

// The page editor refreshes its publish state (a published block may leave nothing to publish).
const recordChanged = inject('recordChanged', null);
const publishing = ref(false);

/** Publishes this block on its own (unsaved changes are saved first). */
async function publish() {
  if (publishing.value) {
    return;
  }
  publishing.value = true;
  try {
    if (loaded.value && form.dirty.value && !(await save())) {
      return;
    }
    const data = await post(`/element/${props.element.id}/publish`, {});
    if (loaded.value) {
      form.apply(data);
    }
    error.value = '';
    emit('updated', data.element);
    showToast(`Published "${data.element.title || data.element.type}"`, 'success');
    recordChanged?.();
  } catch (e) {
    error.value = e.message;
  } finally {
    publishing.value = false;
  }
}

const root = ref(null);
const selected = computed(() => state.blockFromEditor?.id === props.element.id || state.blockFromPreview?.id === props.element.id);

/** Working in this block: show it in the preview. */
function select() {
  if (state.blockFromEditor?.id !== props.element.id) {
    state.blockFromEditor = { id: props.element.id, at: Date.now() };
  }
}

// Clicked in the preview: bring the block into view here.
function reveal(value) {
  if (value?.id !== props.element.id) {
    return;
  }
  if (!inlineName.value) {
    expanded.value = true;
  }
  // The block may sit on a tab that is not active.
  root.value?.dispatchEvent(new CustomEvent('al-reveal', { bubbles: true }));
  nextTick(() => {
    root.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    if (inlineName.value) {
      root.value?.querySelector('.ProseMirror')?.focus({ preventScroll: true });
    }
  });
}
watch(() => state.blockFromPreview, reveal);

function toggle() {
  expanded.value = !expanded.value;
}

watch(expanded, (value) => {
  if (value && !loaded.value) {
    load();
  }
}, { immediate: true });

const unregister = inject('subforms', null)?.register({
  get dirty() {
    return loaded.value && form.dirty.value;
  },
  save,
});
onMounted(() => {
  if (inlineName.value && !loaded.value) {
    load();
  }
  // Requested while the page was still loading (e.g. a link to this block).
  if (state.blockFromPreview && Date.now() - state.blockFromPreview.at < 10000) {
    reveal(state.blockFromPreview);
  }
});
onBeforeUnmount(() => unregister?.());
</script>

<template>
  <section ref="root" class="al-block" :class="['is-' + element.state, { 'is-inline': inlineName, 'is-expanded': expanded, 'is-dirty': loaded && form.dirty.value, 'is-selected': selected }]" @focusin="select" @click="select">
    <header class="al-block__head">
      <span
        v-if="editable"
        class="al-block__handle"
        draggable="true"
        title="Drag to move"
        aria-hidden="true"
        @dragstart="emit('dragstart-handle', $event)"
        v-html="icon('grip-vertical')"
      ></span>
      <!-- The type icon opens and closes the block too (pointer; the title button is the keyboard way). -->
      <span class="al-block__icon" aria-hidden="true" @click="toggle" v-html="classIcon(element.icon, { map: {}, fallback: 'layout-dashboard', tag: 'span' })"></span>
      <button type="button" class="al-block__title" :aria-expanded="expanded" @click="toggle">
        <strong>{{ element.type }}</strong>
        <span v-if="element.title && !inlineName" class="al-block__name">{{ element.title }}</span>
        <span v-if="!expanded && !inlineName && element.summary" class="al-block__summary">{{ element.summary }}</span>
      </button>
      <span v-if="element.state !== 'published'" class="al-badge" :class="'al-badge--' + (element.state === 'draft' ? 'addedtodraft' : 'modified')">
        {{ element.state === 'draft' ? 'Draft' : 'Modified' }}
      </span>
      <span v-if="loaded && form.dirty.value" class="al-dirty">unsaved</span>
      <span class="al-block__actions">
        <button v-if="inlineName" type="button" class="al-btn al-btn--small al-btn--quiet" :aria-expanded="expanded" @click="toggle">Settings</button>
        <template v-if="editable">
          <button v-if="element.state !== 'published' && element.canPublish" type="button" class="al-btn al-btn--small al-btn--quiet al-btn--icon-only" title="Publish block" :disabled="publishing" @click="publish">
            <span class="al-icon-wrap" aria-hidden="true" v-html="icon('rocket')"></span><span class="al-visually-hidden">Publish block</span>
          </button>
          <button type="button" class="al-btn al-btn--small al-btn--quiet al-btn--icon-only" title="Duplicate block" @click="action('duplicate')">
            <span class="al-icon-wrap" aria-hidden="true" v-html="icon('copy')"></span><span class="al-visually-hidden">Duplicate</span>
          </button>
          <button v-if="!confirmDelete && element.canDelete" type="button" class="al-btn al-btn--small al-btn--quiet al-btn--icon-only" title="Delete block" @click="confirmDelete = true">
            <span class="al-icon-wrap" aria-hidden="true" v-html="icon('trash-2')"></span><span class="al-visually-hidden">Delete</span>
          </button>
          <template v-if="confirmDelete">
            <button type="button" class="al-btn al-btn--small al-btn--danger" @click="action('delete')">Delete block</button>
            <button type="button" class="al-btn al-btn--small al-btn--quiet" @click="confirmDelete = false">Keep</button>
          </template>
        </template>
      </span>
    </header>

    <p v-if="error" class="al-alert al-alert--error">{{ error }}</p>

    <div v-if="inlineName" class="al-block__inline">
      <component
        :is="inlineComponent"
        v-if="inlineComponent"
        v-model="form.values[inlineName]"
        :field="inlineField"
        :inline="true"
        :invalid="!!form.errors[inlineName]"
      />
      <p v-else-if="loading" class="al-hint">Loading…</p>
      <p v-if="form.errors[inlineName]" class="al-message al-message--error">{{ form.errors[inlineName].value }}</p>
    </div>

    <div v-if="expanded" class="al-block__form">
      <p v-if="loading && !loaded" class="al-hint">Loading…</p>
      <FieldNodes v-else :nodes="inlineName ? otherFields : form.fields.value" />
    </div>
  </section>
</template>
