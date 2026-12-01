<script setup>
import { nextTick, onBeforeUnmount, ref } from 'vue';
import { get } from '../api.js';

/*
 * Context menu of a page in the tree (right click, the context menu key or
 * Shift+F10): edit, add a page of an allowed type under it, duplicate.
 * ARIA menu with submenus: arrow keys move, Right/Left open and close a
 * submenu, Escape closes and returns focus to where the menu was opened.
 */
const emit = defineEmits(['edit', 'add', 'duplicate', 'move']);

const menu = ref(null);
const sub = ref('');
const root = ref(null);
let origin = null;

async function open(id, x, y, returnFocus = null) {
  close(false);
  origin = returnFocus;
  let data;
  try {
    data = await get(`/page-menu/${id}`);
  } catch {
    return;
  }
  menu.value = { ...data, x, y };
  sub.value = '';
  await nextTick();
  // Keep the menu inside the viewport.
  const el = root.value;
  if (el) {
    const rect = el.getBoundingClientRect();
    menu.value.x = Math.max(4, Math.min(x, window.innerWidth - rect.width - 4));
    menu.value.y = Math.max(4, Math.min(y, window.innerHeight - rect.height - 4));
    el.querySelector('[role=menuitem]')?.focus();
  }
  document.addEventListener('pointerdown', onOutside, true);
}

function close(restoreFocus = true) {
  document.removeEventListener('pointerdown', onOutside, true);
  if (!menu.value) {
    return;
  }
  menu.value = null;
  sub.value = '';
  if (restoreFocus) {
    origin?.focus?.();
  }
  origin = null;
}

function onOutside(event) {
  if (!root.value?.contains(event.target)) {
    close(false);
  }
}

async function openSub(name, focus = false) {
  sub.value = name;
  if (focus) {
    await nextTick();
    root.value?.querySelector(`[data-sub="${name}"] [role=menuitem]`)?.focus();
  }
}

function run(action, ...args) {
  const id = menu.value.id;
  close();
  emit(action, id, ...args);
}

function onKeydown(event) {
  const item = event.target.closest('[role=menuitem]');
  const list = event.target.closest('[role=menu]');
  if (!item || !list) {
    return;
  }
  const items = [...list.querySelectorAll(':scope > li > [role=menuitem]')];
  const index = items.indexOf(item);
  const inSub = list.dataset.sub;
  switch (event.key) {
    case 'ArrowDown':
      items[(index + 1) % items.length]?.focus();
      break;
    case 'ArrowUp':
      items[(index - 1 + items.length) % items.length]?.focus();
      break;
    case 'Home':
      items[0]?.focus();
      break;
    case 'End':
      items[items.length - 1]?.focus();
      break;
    case 'ArrowRight':
      if (item.dataset.opens) {
        openSub(item.dataset.opens, true);
      }
      break;
    case 'ArrowLeft':
      if (inSub) {
        sub.value = '';
        root.value?.querySelector(`[data-opens="${inSub}"]`)?.focus();
      }
      break;
    case 'Escape':
      if (inSub) {
        sub.value = '';
        root.value?.querySelector(`[data-opens="${inSub}"]`)?.focus();
      } else {
        close();
      }
      break;
    case 'Tab':
      close();
      return;
    default:
      return;
  }
  event.preventDefault();
  event.stopPropagation();
}

defineExpose({ open, close });
onBeforeUnmount(() => document.removeEventListener('pointerdown', onOutside, true));
</script>

<template>
  <Teleport to="body">
    <div
      v-if="menu"
      ref="root"
      class="al-ctxmenu"
      :style="{ left: menu.x + 'px', top: menu.y + 'px' }"
      @keydown="onKeydown"
      @contextmenu.prevent
    >
      <ul class="al-ctxmenu__list" role="menu" aria-label="Page actions">
        <li role="none">
          <button type="button" role="menuitem" class="al-ctxmenu__item" tabindex="-1" @mouseenter="sub = ''" @click="run('edit')">{{ menu.titles.edit }}</button>
        </li>
        <li v-if="menu.childTypes.length" role="none" class="al-ctxmenu__parent">
          <button
            type="button"
            role="menuitem"
            class="al-ctxmenu__item al-ctxmenu__item--sub"
            tabindex="-1"
            aria-haspopup="menu"
            :aria-expanded="sub === 'add'"
            data-opens="add"
            @mouseenter="openSub('add')"
            @click="openSub('add', true)"
          >{{ menu.titles.add }}</button>
          <ul v-if="sub === 'add'" class="al-ctxmenu__list al-ctxmenu__sub" role="menu" data-sub="add" :aria-label="menu.titles.add">
            <li v-for="type in menu.childTypes" :key="type.value" role="none">
              <button type="button" role="menuitem" class="al-ctxmenu__item" tabindex="-1" @click="run('add', type.value)">{{ type.name }}</button>
            </li>
          </ul>
        </li>
        <li v-if="menu.canDuplicate" role="none" class="al-ctxmenu__parent">
          <button
            type="button"
            role="menuitem"
            class="al-ctxmenu__item al-ctxmenu__item--sub"
            tabindex="-1"
            aria-haspopup="menu"
            :aria-expanded="sub === 'duplicate'"
            data-opens="duplicate"
            @mouseenter="openSub('duplicate')"
            @click="openSub('duplicate', true)"
          >{{ menu.titles.duplicate }}</button>
          <ul v-if="sub === 'duplicate'" class="al-ctxmenu__list al-ctxmenu__sub" role="menu" data-sub="duplicate" :aria-label="menu.titles.duplicate">
            <li role="none">
              <button type="button" role="menuitem" class="al-ctxmenu__item" tabindex="-1" @click="run('duplicate', false)">{{ menu.titles.only }}</button>
            </li>
            <li v-if="menu.hasChildren" role="none">
              <button type="button" role="menuitem" class="al-ctxmenu__item" tabindex="-1" @click="run('duplicate', true)">{{ menu.titles.children }}</button>
            </li>
          </ul>
        </li>
        <template v-if="menu.canMove">
          <li role="none">
            <button type="button" role="menuitem" class="al-ctxmenu__item" tabindex="-1" @mouseenter="sub = ''" @click="run('move', -1)">{{ menu.titles.up }}</button>
          </li>
          <li role="none">
            <button type="button" role="menuitem" class="al-ctxmenu__item" tabindex="-1" @mouseenter="sub = ''" @click="run('move', 1)">{{ menu.titles.down }}</button>
          </li>
        </template>
      </ul>
    </div>
  </Teleport>
</template>
