<script setup>
import { inject, nextTick, reactive } from 'vue';
import FieldHolder from './FieldHolder.vue';

defineOptions({ name: 'FieldNodes' });
defineProps({
  nodes: { type: Array, required: true },
  // 0 for the form's own field list: its tab bar may go to the section header.
  depth: { type: Number, default: 0 },
});

// Selector of the header slot for the main tab bar (sections provide it).
const headerTabs = inject('headerTabs', null);
// "nav-link": tab buttons inside .nav-item wrappers (markup of the classic React forms).
const tabMarkup = inject('tabMarkup', 'default');

// The page editor's tab row shows the root tab set's tabs (layout profile); its
// buttons have the IDs of the tab buttons here ("tab-Root_Main").
const rootTabsInRow = inject('rootTabsInRow', null);
const inRow = (node, depth) => depth === 0 && !!rootTabsInRow?.value;

// Field errors of the form: tabs with an invalid field get a marker.
const form = inject('form', null);

function hasErrors(nodes) {
  return (nodes || []).some((node) => {
    if (node.tabs) {
      return node.tabs.some((tab) => hasErrors(tab.children));
    }
    if (node.children) {
      return hasErrors(node.children);
    }
    return !!(node.name && form?.errors?.[node.name]);
  });
}

/** Elemental's TextCheckboxGroupField (title + "Displayed"). */
function isTextCheck(node) {
  return /TextCheckboxGroupField$/.test(node.class || '');
}

// Open state of collapsible sections, shared by the whole form.
const openToggles = inject('openToggles', reactive({}));

function isOpen(node) {
  if (node.name in openToggles) {
    return openToggles[node.name];
  }
  // Sections with an invalid field start open.
  return !node.startClosed || hasErrors(node.children);
}

// Active tab per tab set, shared by the whole form.
const activeTabs = inject('activeTabs', reactive({}));

function activeTab(set) {
  const name = activeTabs[set.name];
  return set.tabs.some((tab) => tab.name === name) ? name : set.tabs[0]?.name;
}

/**
 * ARIA tabs with automatic activation: arrow keys, Home and End move to a tab
 * and show it; only the active tab is in the tab order (roving tabindex).
 */
async function onTabKeydown(event, set) {
  const keys = { ArrowRight: 1, ArrowLeft: -1, Home: 'first', End: 'last' };
  if (!(event.key in keys)) {
    return;
  }
  event.preventDefault();
  const index = set.tabs.findIndex((tab) => tab.name === activeTab(set));
  const move = keys[event.key];
  let next;
  if (move === 'first') {
    next = 0;
  } else if (move === 'last') {
    next = set.tabs.length - 1;
  } else {
    next = (index + move + set.tabs.length) % set.tabs.length;
  }
  activeTabs[set.name] = set.tabs[next].name;
  const list = event.currentTarget;
  await nextTick();
  list.querySelectorAll('[role=tab]')[next]?.focus();
}
</script>

<template>
  <template v-for="node in nodes" :key="node.kind + ':' + (node.name || node.id)">
    <!-- The tab set's name as ID ("#Editor .nav-tabs": the file editor's tabs in Behat steps). -->
    <div v-if="node.kind === 'tabset'" :id="node.name || null" class="al-tabset">
      <Teleport defer :to="headerTabs || 'body'" :disabled="!headerTabs || depth > 0">
      <!-- "ui-tabs-nav": class of the classic tab bars (Behat steps click tabs in it). -->
      <div
        v-if="node.tabs.length > 1 && !inRow(node, depth)"
        class="al-tabs ui-tabs-nav nav-tabs"
        :class="depth === 0 && headerTabs ? 'cms-tabset-nav-primary' : 'panel'"
        role="tablist"
        @keydown="onTabKeydown($event, node)"
      >
        <!-- Tabs of the classic React forms (file editor): .nav-item > .nav-link (Behat). -->
        <template v-if="tabMarkup === 'nav-link'">
          <span v-for="tab in node.tabs" :key="tab.name" class="nav-item" role="presentation">
            <button
              :id="tab.id ? `tab-${tab.id}` : null"
              type="button"
              role="tab"
              :aria-controls="tab.id || null"
              class="al-tab nav-link"
              :class="[tab.extraClass, { 'is-active': activeTab(node) === tab.name, active: activeTab(node) === tab.name }]"
              :aria-selected="activeTab(node) === tab.name"
              :tabindex="activeTab(node) === tab.name ? 0 : -1"
              @click="activeTabs[node.name] = tab.name"
            >
              {{ tab.title }}
              <template v-if="hasErrors(tab.children)">
                <span class="al-tab__error" aria-hidden="true">!</span>
                <span class="al-visually-hidden"> (contains errors)</span>
              </template>
            </button>
          </span>
        </template>
        <template v-else>
        <button
          v-for="tab in node.tabs"
          :key="tab.name"
          :id="tab.id ? `tab-${tab.id}` : null"
          type="button"
          role="tab"
          :aria-controls="tab.id || null"
          class="al-tab ui-tabs-tab nav-item"
          :class="[tab.extraClass, { 'is-active': activeTab(node) === tab.name }]"
          :aria-selected="activeTab(node) === tab.name"
          :tabindex="activeTab(node) === tab.name ? 0 : -1"
          @click="activeTabs[node.name] = tab.name"
        >
          {{ tab.title }}
          <template v-if="hasErrors(tab.children)">
            <span class="al-tab__error" aria-hidden="true">!</span>
            <span class="al-visually-hidden"> (contains errors)</span>
          </template>
        </button>
        </template>
      </div>
      </Teleport>
      <!-- v-show keeps editors and their state alive while switching tabs.
           A field inside dispatches "al-reveal" to bring its tab to the front. -->
      <div
        v-for="tab in node.tabs"
        v-show="activeTab(node) === tab.name"
        :id="tab.id || null"
        :key="tab.name"
        class="al-tabpanel"
        :role="node.tabs.length > 1 || inRow(node, depth) ? 'tabpanel' : null"
        :aria-labelledby="tab.id && (node.tabs.length > 1 || inRow(node, depth)) ? `tab-${tab.id}` : null"
        @al-reveal="activeTabs[node.name] = tab.name"
      >
        <FieldNodes :nodes="tab.children" :depth="depth + 1" />
      </div>
    </div>
    <!-- Text field with a checkbox (Elemental's title with "Displayed"): one row like a
         field, the input and the checkbox side by side. The group shares its holder ID with
         the text field, which keeps it. -->
    <div v-else-if="node.kind === 'group' && isTextCheck(node)" class="al-field al-textcheck">
      <span class="al-label" aria-hidden="true">{{ node.title }}</span>
      <div class="al-control al-textcheck__fields"><FieldNodes :nodes="node.children" :depth="depth + 1" /></div>
    </div>
    <!-- Holder ID and title <label> as in the classic field group (Behat finds it by them). -->
    <fieldset v-else-if="node.kind === 'group'" :id="node.holderId || null" class="al-group" :class="{ 'al-group--horizontal': node.horizontal }">
      <legend v-if="node.title"><label class="al-group__title">{{ node.title }}</label></legend>
      <div class="al-group__fields"><FieldNodes :nodes="node.children" :depth="depth + 1" /></div>
    </fieldset>
    <!-- "ui-accordion-header": class of the classic toggle header (Behat steps click it). -->
    <section v-else-if="node.kind === 'toggle'" class="al-toggle" :class="{ 'is-open': isOpen(node) }">
      <!-- h2: directly below the page heading (h1). -->
      <h2 class="al-toggle__heading">
        <button
          :id="`${node.id}_header`"
          type="button"
          class="al-toggle__header ui-accordion-header"
          :aria-expanded="isOpen(node)"
          :aria-controls="`${node.id}_body`"
          @click="openToggles[node.name] = !isOpen(node)"
        >{{ node.title }}</button>
      </h2>
      <div v-show="isOpen(node)" :id="`${node.id}_body`" class="al-toggle__body" @al-reveal="openToggles[node.name] = true">
        <FieldNodes :nodes="node.children" :depth="depth + 1" />
      </div>
    </section>
    <FieldNodes v-else-if="node.kind === 'tab'" :nodes="node.children" :depth="depth + 1" />
    <FieldHolder v-else :field="node" />
  </template>
</template>
