<script setup>
import { computed } from 'vue';
import { icon } from '../icons.js';

/**
 * A form action as Silverstripe defines it, with its two states: "Saved" /
 * "Published" (outlined, tick) for a clean record, and the alternate state
 * (data-text-alternate, data-icon-alternate, btn-primary) once there are
 * changes, as the classic admin's change tracker switches them.
 */
const props = defineProps({
  action: { type: Object, required: true },
  idPrefix: { type: String, required: true },
  dirty: { type: Boolean, default: false },
  busy: { type: String, default: '' },
});
defineEmits(['run']);

// Silverstripe's icon names → Lucide.
const ICONS = { tick: 'check', save: 'save', rocket: 'rocket', 'plus-circled': 'plus', 'trash-bin': 'trash-2', cross: 'x' };

// Legacy actions without alternate data ("Saved" without data-text-alternate).
const fallbackText = computed(() => (props.action.title === 'Saved' ? 'Save' : props.action.title === 'Published' ? 'Publish' : null));
const alternate = computed(() => props.dirty && !!(props.action.textAlternate || props.action.iconAlternate || fallbackText.value));
const label = computed(() => (alternate.value ? props.action.textAlternate || fallbackText.value || props.action.title : props.action.title));
const iconName = computed(() => (alternate.value ? props.action.iconAlternate || (props.action.icon === 'tick' ? 'save' : props.action.icon) : props.action.icon));
const primary = computed(() => props.action.primary || alternate.value);
const outline = computed(() => !primary.value && props.action.outline);
</script>

<template>
  <!-- Classic classes (btn-primary, btn-outline-primary, font-icon-*) for the Behat steps. -->
  <button
    :id="`${idPrefix}_action_${action.name}`"
    type="button"
    class="al-btn"
    :class="{ 'al-btn--primary btn-primary': primary, 'al-btn--outline btn-outline-primary': outline, 'al-btn--danger': action.name === 'doDelete' }"
    :disabled="!!busy || action.disabled"
    :readonly="action.readonly || null"
    @click="$emit('run', action.name)"
  >
    <span v-if="iconName" class="al-btn__icon" :class="`font-icon-${iconName}`" aria-hidden="true" v-html="icon(ICONS[iconName] || '')"></span>
    {{ busy === action.name ? `${label}…` : label }}
  </button>
</template>
