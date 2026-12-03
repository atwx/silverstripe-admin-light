<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Wunderbaum } from 'wunderbaum';
import { get } from '../api.js';
import { icon } from '../icons.js';

/*
 * Folder tree of the Files section: all folders (one request, built into a
 * tree here), the current one active and its parents expanded. Choosing a
 * folder emits "open" with its ID (0: the top level).
 */
const props = defineProps({ current: { type: Number, default: 0 } });
const emit = defineEmits(['open']);
const element = ref(null);
const failed = ref('');
let tree = null;
// Parent ID per folder ID, to expand the path to the current folder.
let parents = new Map();

async function fetchTree() {
  const { folders } = await get('/assets/folders');
  parents = new Map(folders.map((folder) => [folder.id, folder.parentId]));
  const byId = new Map(folders.map((folder) => [folder.id, { key: String(folder.id), title: folder.title, children: [] }]));
  const top = [];
  for (const folder of folders) {
    const node = byId.get(folder.id);
    (byId.get(folder.parentId)?.children ?? top).push(node);
  }
  for (const node of byId.values()) {
    if (!node.children.length) {
      delete node.children;
    }
    node.children?.sort((a, b) => a.title.localeCompare(b.title));
  }
  top.sort((a, b) => a.title.localeCompare(b.title));
  // The top level of the asset store as root, like the "Files" crumb.
  return [{ key: '0', title: 'Files', expanded: true, children: top }];
}

/** Activate the current folder, expanding its parents and itself. */
async function activate(id) {
  if (!tree) {
    return;
  }
  for (let parent = parents.get(id); parent; parent = parents.get(parent)) {
    await tree.findKey(String(parent))?.setExpanded(true, { noAnimation: true });
  }
  const node = tree.findKey(String(id));
  node?.setActive(true, { noEvents: true });
  // The open folder shows its subfolders.
  if (node?.children?.length) {
    await node.setExpanded(true, { noAnimation: true });
  }
  node?.scrollIntoView();
}

/** Reload the folders (after folders were added, renamed, moved or deleted). */
async function reload() {
  if (!tree) {
    return;
  }
  try {
    failed.value = '';
    const expanded = new Set();
    tree.visit((node) => { if (node.expanded) expanded.add(node.key); });
    await tree.load(await fetchTree());
    tree.visit((node) => { if (expanded.has(node.key)) node.setExpanded(true, { noAnimation: true }); });
    await activate(props.current);
  } catch (e) {
    failed.value = e.message;
  }
}

/**
 * Whether the tree's subfolders of a folder differ from the listed ones (the
 * section calls this after loading a folder; reloads then).
 */
function sync(folderId, childFolders) {
  if (!tree) {
    return;
  }
  const node = tree.findKey(String(folderId));
  const known = (node?.children || []).map((child) => `${child.key}:${child.title}`).sort().join('|');
  const listed = childFolders.map((child) => `${child.id}:${child.title}`).sort().join('|');
  if (node && known !== listed) {
    reload();
  }
}

defineExpose({ reload, sync });

onMounted(async () => {
  tree = new Wunderbaum({
    element: element.value,
    id: 'admin-light-folder-tree',
    header: false,
    source: [],
    rowHeightPx: 30,
    quicksearch: true,
    iconMap: {
      expanderExpanded: `<i class="wb-expander">${icon('chevron-down')}</i>`,
      expanderCollapsed: `<i class="wb-expander">${icon('chevron-right')}</i>`,
      expanderLazy: `<i class="wb-expander">${icon('chevron-right')}</i>`,
      loading: 'al-tree-loading',
      error: `<i class="wb-icon">${icon('triangle-alert')}</i>`,
      noData: `<i class="wb-icon">${icon('ban')}</i>`,
      doc: `<i class="wb-icon">${icon('folder')}</i>`,
      folder: `<i class="wb-icon">${icon('folder')}</i>`,
      folderOpen: `<i class="wb-icon">${icon('folder-open')}</i>`,
      folderLazy: `<i class="wb-icon">${icon('folder')}</i>`,
    },
    strings: { loading: 'Loading…', loadError: 'Error loading', noData: 'No folders' },
    click: (e) => {
      if (!e.node || e.info?.region === 'expander') {
        return;
      }
      emit('open', Number(e.node.key));
      return false;
    },
    keydown: (e) => {
      if (e.node && e.eventName === 'Enter') {
        emit('open', Number(e.node.key));
        return false;
      }
    },
  });
  await reload();
});

watch(() => props.current, (id) => activate(id));

onBeforeUnmount(() => {
  tree?.destroy();
  tree = null;
});
</script>

<template>
  <div class="al-tree al-folder-tree">
    <p v-if="failed" class="al-alert al-alert--error">{{ failed }}</p>
    <div ref="element" class="al-tree__body"></div>
  </div>
</template>
