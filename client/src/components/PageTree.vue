<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Wunderbaum } from 'wunderbaum';
import { get, state } from '../api.js';

/*
 * Page tree from the sitetree-light index: the first request loads the top
 * level plus every level down to the current page (with siblings), deeper
 * levels load lazily.
 */
const emit = defineEmits(['open']);
const element = ref(null);
const failed = ref('');
let tree = null;

async function fetchNodes(params) {
  const data = await get('/tree', params);
  return data.nodes || [];
}

function renderBadges(node, nodeElem) {
  nodeElem.querySelector('.al-tree__badges')?.remove();
  const badges = (node.data.badges || []).filter((badge) => badge.text);
  if (!badges.length) {
    return;
  }
  const holder = document.createElement('span');
  holder.className = 'al-tree__badges';
  badges.forEach((badge) => {
    const span = document.createElement('span');
    span.className = `al-badge al-badge--${String(badge.class).replace(/^status-/, '')}`;
    span.textContent = badge.text;
    span.title = badge.title || '';
    holder.append(span);
  });
  nodeElem.querySelector('.wb-title')?.after(holder);
}

function activate(id) {
  const node = id ? tree?.findKey(String(id)) : null;
  if (!node) {
    tree?.getActiveNode()?.setActive(false, { noEvents: true });
    return false;
  }
  node.setActive(true, { noEvents: true });
  node.scrollIntoView();
  return true;
}

async function reloadTo(id) {
  try {
    failed.value = '';
    await tree.load(await fetchNodes({ CurrentID: id || 0 }));
    activate(id);
  } catch (e) {
    failed.value = e.message;
  }
}

/** Select a page; load its path first if it is not in the tree yet. */
function select(id) {
  if (tree && !activate(id)) {
    reloadTo(id);
  }
}

/** Apply a node returned by a save (title, flags, icon, parent). */
function update(data) {
  const node = data && tree?.findKey(String(data.key));
  if (!node) {
    return data && reloadTo(Number(data.key));
  }
  const parentKey = node.parent && !node.parent.isRootNode() ? node.parent.key : '0';
  if (String(data.parentID) !== parentKey) {
    return reloadTo(Number(data.key));
  }
  node.setTitle(data.title);
  node.icon = data.icon;
  if (node.classes?.size) {
    node.setClass([...node.classes], false);
  }
  node.setClass(String(data.classes || '').split(' ').filter(Boolean), true);
  Object.assign(node.data, { badges: data.badges, canEdit: data.canEdit, type: data.type });
  node.update();
}

defineExpose({ select, update, reloadTo });

onMounted(() => {
  tree = new Wunderbaum({
    element: element.value,
    id: 'admin-light-tree',
    header: false,
    source: [],
    rowHeightPx: 30,
    quicksearch: true,
    scrollIntoViewOnExpandClick: false,
    iconMap: {
      expanderExpanded: 'font-icon-down-dir',
      expanderCollapsed: 'font-icon-right-dir',
      expanderLazy: 'font-icon-right-dir',
      loading: 'font-icon-spinner al-spin',
      error: 'font-icon-attention',
      noData: 'font-icon-block',
      doc: 'font-icon-page',
      folder: 'font-icon-page',
      folderOpen: 'font-icon-page',
      folderLazy: 'font-icon-page',
    },
    strings: { loading: 'Loading…', loadError: 'Error loading', noData: 'No pages' },
    lazyLoad: (e) => fetchNodes({ ParentID: e.node.key }),
    render: (e) => renderBadges(e.node, e.nodeElem),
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
  reloadTo(state.currentId);
});

watch(() => state.locale, () => reloadTo(state.currentId));

onBeforeUnmount(() => {
  tree?.destroy();
  tree = null;
});
</script>

<template>
  <div class="al-tree">
    <p v-if="failed" class="al-alert al-alert--error">{{ failed }}</p>
    <div ref="element" class="al-tree__body"></div>
  </div>
</template>
