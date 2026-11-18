<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { state } from '../api.js';

/*
 * Draft preview of the current page in an iframe (same origin, so the
 * editor can read the scroll position and listen to clicks directly).
 * Reloads when the draft changed, keeps the scroll position, scrolls to
 * the block selected in the editor and reports clicked blocks back.
 */
const WIDTHS = { desktop: 1280, tablet: 768, mobile: 390 };

const frame = ref(null);
const pane = ref(null);
const paneWidth = ref(800);
const loading = ref(true);
let scrollY = 0;
let observer = null;

const width = computed(() => WIDTHS[state.device] || WIDTHS.desktop);
const scale = computed(() => Math.min(1, (paneWidth.value - 24) / width.value));
const src = ref(state.previewUrl);

function doc() {
  try {
    return frame.value?.contentDocument || null;
  } catch {
    return null;
  }
}

function reload() {
  const current = doc();
  scrollY = current?.defaultView?.scrollY || 0;
  loading.value = true;
  if (src.value === state.previewUrl && frame.value?.contentWindow) {
    frame.value.contentWindow.location.reload();
  } else {
    scrollY = 0;
    src.value = state.previewUrl;
  }
}

function onLoad() {
  loading.value = false;
  const current = doc();
  if (!current) {
    return;
  }
  current.defaultView.scrollTo(0, scrollY);
  const style = current.createElement('style');
  style.textContent = `
    .element[id^="e"] { cursor: pointer; transition: outline-color .2s; outline: 2px solid transparent; outline-offset: 4px; }
    .element[id^="e"]:hover { outline-color: rgba(11, 107, 203, .35); }
    .element[id^="e"].admin-light-active { outline-color: rgba(11, 107, 203, .9); }
  `;
  current.head.append(style);
  // Clicks select the block in the editor; links do not navigate away.
  current.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (link) {
      event.preventDefault();
    }
    const block = event.target.closest('.element[id^="e"]');
    if (block) {
      const id = Number(block.id.slice(1));
      highlight(id);
      state.blockFromPreview = { id, at: Date.now() };
    }
  }, true);
  if (state.blockFromEditor) {
    highlight(state.blockFromEditor.id);
  }
}

function highlight(id, scroll = false) {
  const current = doc();
  if (!current) {
    return;
  }
  current.querySelectorAll('.admin-light-active').forEach((element) => element.classList.remove('admin-light-active'));
  const block = current.getElementById(`e${id}`);
  block?.classList.add('admin-light-active');
  if (scroll && block) {
    block.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
}

watch(() => state.previewVersion, reload);
watch(() => state.previewUrl, (url) => {
  if (url !== src.value) {
    scrollY = 0;
    loading.value = true;
    src.value = url;
  }
});
watch(() => state.blockFromEditor, (value) => value && highlight(value.id, true));

onMounted(() => {
  observer = new ResizeObserver(([entry]) => { paneWidth.value = entry.contentRect.width; });
  observer.observe(pane.value);
});
onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
  <section ref="pane" class="al-preview" aria-label="Preview">
    <div class="al-preview__stage" :style="{ width: width * scale + 'px' }">
      <iframe
        v-if="src"
        ref="frame"
        :src="src"
        title="Page preview (draft)"
        class="al-preview__frame"
        :style="{ width: width + 'px', height: `calc((100% ) / ${scale})`, transform: `scale(${scale})` }"
        @load="onLoad"
      ></iframe>
    </div>
    <p v-if="loading" class="al-preview__loading">Loading preview…</p>
  </section>
</template>
