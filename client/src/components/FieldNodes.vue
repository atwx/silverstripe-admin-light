<script setup>
import { inject, reactive } from 'vue';
import FieldHolder from './FieldHolder.vue';

defineOptions({ name: 'FieldNodes' });
defineProps({
  nodes: { type: Array, required: true },
  // 0 for the form's own field list: its tab bar may go to the section header.
  depth: { type: Number, default: 0 },
});

// Selector of the header slot for the main tab bar (sections provide it).
const headerTabs = inject('headerTabs', null);

// Active tab per tab set, shared by the whole form.
const activeTabs = inject('activeTabs', reactive({}));

function activeTab(set) {
  const name = activeTabs[set.name];
  return set.tabs.some((tab) => tab.name === name) ? name : set.tabs[0]?.name;
}
</script>

<template>
  <template v-for="node in nodes" :key="node.kind + ':' + (node.name || node.id)">
    <div v-if="node.kind === 'tabset'" class="al-tabset">
      <Teleport defer :to="headerTabs || 'body'" :disabled="!headerTabs || depth > 0">
      <!-- "ui-tabs-nav": class of the classic tab bars (Behat steps click tabs in it). -->
      <div v-if="node.tabs.length > 1" class="al-tabs ui-tabs-nav" role="tablist">
        <button
          v-for="tab in node.tabs"
          :key="tab.name"
          :id="tab.id ? `${tab.id}__tab` : null"
          type="button"
          role="tab"
          :aria-controls="tab.id || null"
          class="al-tab"
          :class="{ 'is-active': activeTab(node) === tab.name }"
          :aria-selected="activeTab(node) === tab.name"
          @click="activeTabs[node.name] = tab.name"
        >{{ tab.title }}</button>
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
        :role="node.tabs.length > 1 ? 'tabpanel' : null"
        :aria-labelledby="tab.id && node.tabs.length > 1 ? `${tab.id}__tab` : null"
        @al-reveal="activeTabs[node.name] = tab.name"
      >
        <FieldNodes :nodes="tab.children" :depth="depth + 1" />
      </div>
    </div>
    <fieldset v-else-if="node.kind === 'group'" class="al-group" :class="{ 'al-group--horizontal': node.horizontal }">
      <legend v-if="node.title">{{ node.title }}</legend>
      <div class="al-group__fields"><FieldNodes :nodes="node.children" :depth="depth + 1" /></div>
    </fieldset>
    <FieldNodes v-else-if="node.kind === 'tab'" :nodes="node.children" :depth="depth + 1" />
    <FieldHolder v-else :field="node" />
  </template>
</template>
