<script setup>
import { computed } from 'vue';
import { icon } from '../icons.js';

const props = defineProps({ name: { type: String, required: true } });
const svg = computed(() => icon(props.name));
</script>

<template>
  <!-- Decorative: the button or link around it carries the name. -->
  <span class="al-icon-wrap" aria-hidden="true" v-html="svg"></span>
</template>
