<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { EditorContent, useEditor } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import { get, PagePicker, Modal } from 'admin-light';

/*
 * Tiptap editor for HTMLEditorField. Stores HTML like TinyMCE did, including
 * Silverstripe link shortcodes ([sitetree_link,id=12]) in href attributes,
 * so templates and $Content work unchanged.
 *
 * Prop "inline" (set by the block editor): no frame, toolbar while focused.
 */
const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { default: null },
  invalid: { type: Boolean, default: false },
  inline: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

const PAGE_LINK = /^\[sitetree_link,\s*id=(\d+)\]$/;
const linkPanel = ref(null); // null | { mode: 'page'|'url', url, pageId, pageTitle }
const pageTitles = ref({});
const focused = ref(false);

const editor = useEditor({
  content: props.modelValue || '',
  editable: !(props.field.readOnly || props.field.disabled),
  // The field label names the editable area (it is not a form control).
  editorProps: { attributes: { 'aria-labelledby': `${props.field.id}-label`, 'aria-multiline': 'true' } },
  extensions: [
    StarterKit.configure({
      heading: { levels: [2, 3, 4] },
      code: false,
      codeBlock: false,
      link: {
        openOnClick: false,
        autolink: true,
        defaultProtocol: 'https',
        // Shortcode links are resolved by Silverstripe when rendering.
        isAllowedUri: (url, ctx) => /^\[(sitetree|file)_link/.test(url) || ctx.defaultValidate(url),
        HTMLAttributes: { target: null, rel: null, class: null },
      },
    }),
  ],
  onUpdate: ({ editor: instance }) => {
    emit('update:modelValue', instance.isEmpty ? '' : instance.getHTML());
  },
  onFocus: () => { focused.value = true; },
  onBlur: () => { focused.value = false; },
});

// External changes (form reloaded after saving) replace the content.
watch(() => props.modelValue, (value) => {
  const instance = editor.value;
  if (instance && (value || '') !== instance.getHTML() && !(instance.isEmpty && !value)) {
    instance.commands.setContent(value || '', { emitUpdate: false });
  }
});

const can = (name) => editor.value?.isActive(name) ?? false;
const run = (fn) => fn(editor.value.chain().focus()).run();

const blockType = computed({
  get() {
    for (const level of [2, 3, 4]) {
      if (editor.value?.isActive('heading', { level })) {
        return `h${level}`;
      }
    }
    return 'p';
  },
  set(value) {
    run((chain) => (value === 'p' ? chain.setParagraph() : chain.setHeading({ level: Number(value.slice(1)) })));
  },
});

/**
 * Toolbar buttons keep the editor's focus and selection; the style select has
 * to take the click itself, or it never opens (its change focuses the editor
 * again, the selection is kept in the editor state).
 */
function keepSelection(event) {
  if (!event.target.closest('select')) {
    event.preventDefault();
  }
}

async function openLink() {
  const href = editor.value.getAttributes('link').href || '';
  const match = href.match(PAGE_LINK);
  linkPanel.value = {
    mode: match || !href ? 'page' : 'url',
    url: match ? '' : href,
    pageId: match ? Number(match[1]) : null,
    pageTitle: match ? await pageTitle(Number(match[1])) : '',
  };
}

async function pageTitle(id) {
  if (!pageTitles.value[id]) {
    const result = await get('/tree', { IDs: id });
    pageTitles.value[id] = result.nodes?.[0]?.title || `#${id}`;
  }
  return pageTitles.value[id];
}

function choosePage(page) {
  setLink(`[sitetree_link,id=${page.id}]`);
}

function setLink(href) {
  if (!href) {
    run((chain) => chain.extendMarkRange('link').unsetLink());
  } else if (editor.value.state.selection.empty && !editor.value.isActive('link')) {
    // No selection: insert the page title (or URL) as link text.
    const text = linkPanel.value?.mode === 'page' ? 'Link' : href;
    run((chain) => chain.insertContent({ type: 'text', text, marks: [{ type: 'link', attrs: { href } }] }));
  } else {
    run((chain) => chain.extendMarkRange('link').setLink({ href }));
  }
  linkPanel.value = null;
}

onBeforeUnmount(() => editor.value?.destroy());
</script>

<template>
  <div class="al-rte" :class="{ 'al-rte--inline': inline, 'is-focused': focused || linkPanel, 'is-invalid': invalid }">
    <div v-if="editor && editor.isEditable" class="al-rte__toolbar" role="toolbar" :aria-label="field.title || 'Text formatting'" @mousedown="keepSelection">
      <select v-model="blockType" class="al-rte__select" aria-label="Paragraph style">
        <option value="p">Paragraph</option>
        <option value="h2">Heading 2</option>
        <option value="h3">Heading 3</option>
        <option value="h4">Heading 4</option>
      </select>
      <button type="button" :class="{ 'is-active': can('bold') }" title="Bold (Ctrl+B)" @click="run((c) => c.toggleBold())"><b>B</b></button>
      <button type="button" :class="{ 'is-active': can('italic') }" title="Italic (Ctrl+I)" @click="run((c) => c.toggleItalic())"><i>I</i></button>
      <span class="al-rte__sep"></span>
      <button type="button" :class="{ 'is-active': can('bulletList') }" title="Bullet list" @click="run((c) => c.toggleBulletList())">• List</button>
      <button type="button" :class="{ 'is-active': can('orderedList') }" title="Numbered list" @click="run((c) => c.toggleOrderedList())">1. List</button>
      <button type="button" :class="{ 'is-active': can('blockquote') }" title="Quote" @click="run((c) => c.toggleBlockquote())">“ ”</button>
      <span class="al-rte__sep"></span>
      <button type="button" :class="{ 'is-active': can('link') }" title="Link (page or URL)" @click="openLink"><span class="font-icon-link" aria-hidden="true"></span> Link</button>
      <span class="al-rte__sep"></span>
      <button type="button" title="Undo (Ctrl+Z)" :disabled="!editor.can().undo()" @click="run((c) => c.undo())">↶</button>
      <button type="button" title="Redo (Ctrl+Shift+Z)" :disabled="!editor.can().redo()" @click="run((c) => c.redo())">↷</button>
    </div>

    <Modal :open="!!linkPanel" :title="can('link') ? 'Edit link' : 'Insert link'" @close="linkPanel = null">
      <template v-if="linkPanel">
        <div class="al-segments al-segments--small">
          <button type="button" :class="{ 'is-active': linkPanel.mode === 'page' }" @click="linkPanel.mode = 'page'">Page</button>
          <button type="button" :class="{ 'is-active': linkPanel.mode === 'url' }" @click="linkPanel.mode = 'url'">URL / e-mail</button>
        </div>
        <template v-if="linkPanel.mode === 'page'">
          <p v-if="linkPanel.pageTitle" class="al-hint">Current: {{ linkPanel.pageTitle }}</p>
          <PagePicker class="al-rte__picker" height="300px" :selected-id="linkPanel.pageId" @select="choosePage" @close="linkPanel = null" />
        </template>
        <form v-else class="al-rte__url" @submit.prevent="setLink(linkPanel.url.trim())">
          <input v-model="linkPanel.url" class="al-input" type="text" placeholder="https://… or mailto:…" aria-label="Link URL" autofocus>
          <button type="submit" class="al-btn al-btn--primary">Apply</button>
        </form>
      </template>
      <template #actions>
        <button v-if="can('link')" type="button" class="al-btn al-btn--quiet" @click="setLink('')">Remove link</button>
        <button type="button" class="al-btn al-btn--quiet" @click="linkPanel = null">Cancel</button>
      </template>
    </Modal>

    <EditorContent :editor="editor" class="al-rte__content" />
  </div>
</template>
