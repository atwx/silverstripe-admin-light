<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Wunderbaum } from 'wunderbaum';
import { get } from '../api.js';

/*
 * Lazy page tree for choosing a page (parent page, link target).
 * Opens at the selected page with its siblings visible.
 * Emits select({ id, title, path }) and close.
 */
const props = defineProps({
  selectedId: { type: [Number, String], default: null },
  // Inline, because Wunderbaum's own "div.wunderbaum { height: 100% }" wins over classes.
  height: { type: String, default: '320px' },
});
const emit = defineEmits(['select', 'close']);
const element = ref(null);
let tree = null;

function pathOf(node) {
  const path = [];
  for (let current = node; current && !current.isRootNode(); current = current.parent) {
    path.unshift(current.title);
  }
  return path;
}

function choose(node) {
  emit('select', { id: Number(node.key), title: node.title, path: pathOf(node) });
}

onMounted(async () => {
  tree = new Wunderbaum({
    element: element.value,
    header: false,
    source: [],
    rowHeightPx: 28,
    quicksearch: true,
    iconMap: {
      expanderExpanded: 'font-icon-down-dir',
      expanderCollapsed: 'font-icon-right-dir',
      expanderLazy: 'font-icon-right-dir',
      loading: 'font-icon-spinner',
      doc: 'font-icon-page', folder: 'font-icon-page', folderOpen: 'font-icon-page', folderLazy: 'font-icon-page',
    },
    lazyLoad: (e) => get('/tree', { ParentID: e.node.key }).then((result) => result.nodes),
    click: (e) => {
      if (e.node && e.info?.region !== 'expander') {
        choose(e.node);
        return false;
      }
    },
    keydown: (e) => {
      if (e.eventName === 'Escape') {
        emit('close');
        return false;
      }
      if (e.node && e.eventName === 'Enter') {
        choose(e.node);
        return false;
      }
    },
  });
  const instance = tree;
  const result = await get('/tree', { CurrentID: props.selectedId || 0 });
  if (tree !== instance) {
    return;
  }
  await tree.load(result.nodes);
  const current = props.selectedId && tree.findKey(String(props.selectedId));
  current?.setActive(true, { noEvents: true });
  current?.scrollIntoView();
  tree.setFocus();
});

onBeforeUnmount(() => {
  tree?.destroy();
  tree = null;
});
</script>

<template>
  <div ref="element" class="al-pagepicker" :style="{ height }"></div>
</template>
