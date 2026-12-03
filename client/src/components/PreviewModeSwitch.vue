<script setup>
import { state, writePref } from '../api.js';
import AlIcon from './AlIcon.vue';

// Editor / Split / Preview and, with a preview, its device width. Sits at the
// bottom right: in the editor's action bar without a preview, under the preview
// otherwise (as in the classic admin).
const MODES = [['off', 'Editor', 'pencil'], ['split', 'Split', 'columns-2'], ['only', 'Preview', 'eye']];
const DEVICES = [['desktop', 'Desktop', 'monitor'], ['tablet', 'Tablet', 'tablet'], ['mobile', 'Mobile', 'smartphone']];

function setPreview(mode) {
  state.preview = mode;
  writePref('preview', mode);
}

function setDevice(device) {
  state.device = device;
  writePref('device', device);
}
</script>

<template>
  <div class="al-preview-switch">
    <div v-if="state.preview !== 'off'" class="al-segments al-segments--small al-segments--icons" role="group" aria-label="Device width">
      <button v-for="[device, label, name] in DEVICES" :key="device" type="button" :title="label" :aria-pressed="state.device === device" :class="{ 'is-active': state.device === device }" @click="setDevice(device)">
        <AlIcon :name="name" /><span class="al-visually-hidden">{{ label }}</span>
      </button>
    </div>
    <!-- aria-label "Preview": the Behat layer finds the mode buttons by it. -->
    <div class="al-segments al-segments--small" role="group" aria-label="Preview">
      <button v-for="[mode, label, name] in MODES" :key="mode" type="button" :aria-pressed="state.preview === mode" :class="{ 'is-active': state.preview === mode }" @click="setPreview(mode)">
        <AlIcon :name="name" />{{ label }}
      </button>
    </div>
  </div>
</template>
