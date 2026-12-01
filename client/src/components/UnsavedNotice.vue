<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { boot } from '../api.js';

/**
 * "Unsaved changes" next to the form actions, shown right away while a form is
 * dirty. After a while (UnsavedChangesIndicator.minutes: notice, warning) it
 * turns into a reminder, as the classic indicator does.
 */
const props = defineProps({ dirty: { type: Boolean, default: false } });

const level = ref('');
let timers = [];

function clear() {
  timers.forEach((timer) => clearTimeout(timer));
  timers = [];
  level.value = '';
}

watch(() => props.dirty, (dirty) => {
  clear();
  if (!dirty) {
    return;
  }
  const minutes = boot.unsavedChanges || { notice: 5, warning: 10 };
  timers.push(setTimeout(() => { level.value = 'notice'; }, minutes.notice * 60000));
  timers.push(setTimeout(() => { level.value = 'warning'; }, minutes.warning * 60000));
}, { immediate: true });

onBeforeUnmount(clear);
</script>

<template>
  <span v-if="dirty && !level" class="al-dirty">Unsaved changes</span>
  <!-- "unsaved-changes-indicator": class of the classic reminder. -->
  <span
    v-else-if="dirty"
    class="al-dirty unsaved-changes-indicator"
    :class="`unsaved-changes-indicator--${level}`"
    role="status"
  >{{ level === 'warning' ? 'You have had unsaved changes for a long time. Save them now.' : 'You have unsaved changes.' }}</span>
</template>
