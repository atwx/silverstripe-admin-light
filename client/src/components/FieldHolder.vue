<script setup>
import { computed, inject } from 'vue';
import { resolveField } from '../registry.js';
import { htmlOf } from '../fields/builtin.js';

const props = defineProps({ field: { type: Object, required: true } });
const form = inject('form');

const resolved = computed(() => resolveField(props.field));
// Conditions from AdminLight.show_if: {otherField: [values]}
const visible = computed(() => Object.entries(props.field.showIf || {})
  .every(([name, values]) => values.includes(String(form.values[name] ?? ''))));
const component = computed(() => resolved.value?.component);
// Async runtime modules hide their "holder" flag, so the schema can say it too.
const withHolder = computed(() => component.value?.holder !== false && props.field.holder !== false);
const message = computed(() => form.errors[props.field.name] || props.field.message || null);

const model = computed({
  get: () => form.values[props.field.name],
  set: (value) => { form.values[props.field.name] = value; },
});
</script>

<template>
  <template v-if="component && visible">
    <div v-if="withHolder" :id="field.holderId || null" class="al-field" :class="[field.extraClass, { 'has-error': message, 'al-field--wide': !field.title }]">
      <label v-if="field.title" :id="field.id + '-label'" class="al-label" :for="field.id">
        <span v-html="htmlOf(field.title)"></span><span v-if="field.required" class="al-required" aria-hidden="true"> *</span>
      </label>
      <div class="al-control">
        <component :is="component" v-model="model" :field="field" :invalid="!!message" />
        <p v-if="field.rightTitle" class="al-hint" v-html="htmlOf(field.rightTitle)"></p>
        <p v-if="field.description" :id="field.id + '-description'" class="al-hint" v-html="htmlOf(field.description)"></p>
        <p v-if="message" class="al-message" :class="'al-message--' + (message.type || 'error')">{{ message.value ?? message }}</p>
      </div>
    </div>
    <component :is="component" v-else v-model="model" :field="field" :invalid="!!message" />
  </template>
  <!-- Hidden by a condition: the holder stays in the page, empty (like a hidden classic field). -->
  <div v-else-if="component && withHolder && field.holderId" :id="field.holderId" class="al-field" hidden></div>
</template>
