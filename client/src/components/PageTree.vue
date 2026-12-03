<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Wunderbaum } from 'wunderbaum';
import { get, post, showToast, state } from '../api.js';
import { icon, treeIcon } from '../icons.js';

/*
 * Page tree from the sitetree-light index: the first request loads the top
 * level plus every level down to the current page (with siblings), deeper
 * levels load lazily.
 */
const emit = defineEmits(['open', 'menu', 'selection']);
const element = ref(null);
const failed = ref('');
let tree = null;
// From the tree API: may pages be moved, and which types may not be top level.
let canOrganise = false;
let rootDisallowed = [];

async function fetchNodes(params) {
  const data = await get('/tree', params);
  if ('canOrganise' in data) {
    canOrganise = data.canOrganise;
    rootDisallowed = data.hints?.Root?.disallowedChildren || [];
  }
  return withIcons(data.nodes || []);
}

/** Lucide icons for the page type classes of the nodes (and their loaded children). */
function withIcons(nodes) {
  for (const node of nodes) {
    node.icon = treeIcon(node.icon, node.type);
    if (Array.isArray(node.children)) {
      withIcons(node.children);
    }
  }
  return nodes;
}

/** Drop regions on a node for the dragged page (like the classic tree's checks). */
function dropRegions(source, target) {
  if (!canOrganise || !source) {
    return false;
  }
  const regions = [];
  // Before/after: becomes a sibling; at the top level only types allowed there.
  if (!target.isTopLevel() || !rootDisallowed.includes(source.data.className)) {
    regions.push('before', 'after');
  }
  if (target.data.canAddChildren !== false) {
    regions.push('over');
  }
  return regions.length ? regions : false;
}

/** Saves a move (CMSMain::savetreenode) and refreshes the moved page's flags. */
async function move(source, target, mode) {
  try {
    if (mode === 'appendChild' && target.isUnloaded()) {
      await target.loadLazy();
    }
    source.moveTo(target, mode);
    const parent = source.parent;
    const result = await post('/move-page', {
      ID: source.key,
      ParentID: parent && !parent.isRootNode() ? parent.key : 0,
      SiblingIDs: (parent?.children || [source]).map((node) => node.key),
    });
    showToast(result.toast, 'success');
    const [node] = await fetchNodes({ IDs: source.key });
    if (node) {
      update(node);
    }
  } catch (e) {
    showToast(e.message, 'error');
    // Back to what is stored.
    await reloadTo(Number(source.key));
  }
}

function renderBadges(node, nodeElem) {
  // Page type on the row (with the status classes), as on the classic
  // tree's nodes (data-recordtype).
  const row = nodeElem.closest('.wb-row');
  if (row && node.data.className) {
    row.dataset.recordtype = node.data.className;
  }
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
  node.icon = treeIcon(data.icon, data.type);
  if (node.classes?.size) {
    node.setClass([...node.classes], false);
  }
  node.setClass(String(data.classes || '').split(' ').filter(Boolean), true);
  Object.assign(node.data, { badges: data.badges, canEdit: data.canEdit, type: data.type });
  node.update();
}

/** Context menu of a node: at the pointer, or below the row for the keyboard. */
function menuFor(node, event = null) {
  const row = node._rowElem;
  const rect = row?.getBoundingClientRect();
  const x = event ? event.clientX : (rect ? rect.left + 24 : 0);
  const y = event ? event.clientY : (rect ? rect.bottom : 0);
  emit('menu', { id: Number(node.key), x, y, returnFocus: element.value?.querySelector('.wb-node-list') || element.value });
}

function onContextMenu(event) {
  const node = Wunderbaum.getNode(event);
  if (!node) {
    return;
  }
  event.preventDefault();
  node.setFocus();
  menuFor(node, event);
}

/** Show the children of a page (after duplicating it with its subpages). */
async function expand(id) {
  const node = tree?.findKey(String(id));
  if (node && !node.isExpanded()) {
    try {
      await node.setExpanded(true);
    } catch {
      // A lazy load that failed shows its error in the node.
    }
  }
}

/** Move a page one place up or down among its siblings (keyboard alternative to drag and drop). */
async function moveBy(id, direction) {
  const node = tree?.findKey(String(id));
  const target = direction < 0 ? node?.getPrevSibling() : node?.getNextSibling();
  if (!node || !target) {
    return;
  }
  await move(node, target, direction < 0 ? 'before' : 'after');
  node.setFocus();
}

/** Batch mode: checkboxes on/off (off clears the selection). */
function setBatch(on) {
  if (!tree) {
    return;
  }
  if (!on) {
    tree.selectAll(false);
    emit('selection', 0);
  }
  tree.setOption('checkbox', on);
  // Rows rendered before (or reloaded after) the switch get their checkboxes too.
  tree.update('any');
}

function selectedIds() {
  return tree ? tree.getSelectedNodes().map((node) => Number(node.key)) : [];
}

defineExpose({ select, update, reloadTo, expand, moveBy, setBatch, selectedIds });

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
      // Lucide (icons.js); Wunderbaum takes HTML with its own classes.
      expanderExpanded: `<i class="wb-expander">${icon('chevron-down')}</i>`,
      expanderCollapsed: `<i class="wb-expander">${icon('chevron-right')}</i>`,
      expanderLazy: `<i class="wb-expander">${icon('chevron-right')}</i>`,
      // A class, not HTML: Wunderbaum keeps the element (expander or icon) and only
      // swaps its class, so it still finds it afterwards (style.css draws the spinner).
      loading: 'al-tree-loading',
      // Checkboxes of the batch mode: classes, drawn in style.css (Wunderbaum's own
      // defaults are Bootstrap icon classes, which this admin does not load).
      checkChecked: 'al-tree-check is-checked',
      checkUnchecked: 'al-tree-check',
      checkUnknown: 'al-tree-check is-mixed',
      error: `<i class="wb-icon">${icon('triangle-alert')}</i>`,
      noData: `<i class="wb-icon">${icon('ban')}</i>`,
      doc: treeIcon('font-icon-page'),
      folder: treeIcon('font-icon-page'),
      folderOpen: treeIcon('font-icon-page'),
      folderLazy: treeIcon('font-icon-page'),
    },
    strings: { loading: 'Loading…', loadError: 'Error loading', noData: 'No pages' },
    lazyLoad: (e) => fetchNodes({ ParentID: e.node.key }),
    // Batch actions: checkboxes while the batch mode is on.
    checkbox: false,
    selectMode: 'multi',
    select: () => emit('selection', tree.getSelectedNodes().length),
    // Drag and drop moves pages (keyboard: "Move up/down" in the context menu,
    // or the parent in the page's settings).
    dnd: {
      effectAllowed: 'move',
      dropEffectDefault: 'move',
      guessDropEffect: false,
      preventLazyParents: false,
      serializeClipboardData: false,
      dragStart: (e) => canOrganise && e.node.data.canEdit !== false,
      dragEnter: (e) => dropRegions(e.sourceNode, e.node),
      drop: (e) => move(e.sourceNode, e.node, e.suggestedDropMode),
    },
    render: (e) => renderBadges(e.node, e.nodeElem),
    click: (e) => {
      if (!e.node || e.info?.region === 'expander' || e.info?.region === 'checkbox') {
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
      if (e.node && (e.event.key === 'ContextMenu' || (e.event.key === 'F10' && e.event.shiftKey))) {
        e.event.preventDefault();
        menuFor(e.node);
        return false;
      }
    },
  });
  element.value.addEventListener('contextmenu', onContextMenu);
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
    <!-- "cms-tree": class of the classic page tree (Behat). -->
    <div ref="element" class="al-tree__body cms-tree"></div>
  </div>
</template>
