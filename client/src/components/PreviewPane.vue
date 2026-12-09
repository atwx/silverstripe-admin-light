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
// Draft or published version of the page.
const stage = ref('Stage');
function stageUrl(url) {
  return url ? url.replace(/([?&]stage=)Stage\b/, `$1${stage.value}`) : url;
}
const src = ref(stageUrl(state.previewUrl));
function setStage(value) {
  stage.value = value;
  loading.value = true;
  scrollY = 0;
  src.value = stageUrl(state.previewUrl);
}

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
  if (src.value === stageUrl(state.previewUrl) && frame.value?.contentWindow) {
    frame.value.contentWindow.location.reload();
  } else {
    scrollY = 0;
    src.value = stageUrl(state.previewUrl);
  }
}

function onLoad() {
  loading.value = false;
  const current = doc();
  if (!current) {
    return;
  }
  current.defaultView.scrollTo(0, scrollY);
  markBlocks(current);
  const style = current.createElement('style');
  style.textContent = `
    [data-al-block] { cursor: pointer; transition: outline-color .2s; outline: 2px solid transparent; outline-offset: 4px; }
    [data-al-block]:hover { outline-color: rgba(11, 107, 203, .35); }
    [data-al-block].admin-light-active { outline-color: rgba(11, 107, 203, .9); }
  `;
  current.head.append(style);
  // Clicks select the block in the editor; links do not navigate away.
  current.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    if (link) {
      event.preventDefault();
    }
    const block = event.target.closest('[data-al-block]');
    if (block) {
      const id = Number(block.dataset.alBlock);
      highlight(id);
      state.blockFromPreview = { id, at: Date.now() };
    }
  }, true);
  if (state.blockFromEditor) {
    highlight(state.blockFromEditor.id);
  }
}

/**
 * Tags the blocks of the previewed page with data-al-block="ID": the element
 * after each marker the server puts in the CMS preview (any theme), else
 * Elemental's default holder (.element#e12) for pages rendered without them.
 */
function markBlocks(current) {
  current.querySelectorAll('template[data-al-element]').forEach((marker) => {
    const block = marker.nextElementSibling;
    if (block) {
      block.dataset.alBlock = marker.dataset.alElement;
    }
  });
  current.querySelectorAll('.element[id^="e"]:not([data-al-block])').forEach((block) => {
    if (/^e\d+$/.test(block.id)) {
      block.dataset.alBlock = block.id.slice(1);
    }
  });
}

function highlight(id, scroll = false) {
  const current = doc();
  if (!current) {
    return;
  }
  current.querySelectorAll('.admin-light-active').forEach((element) => element.classList.remove('admin-light-active'));
  const block = current.querySelector(`[data-al-block="${id}"]`);
  block?.classList.add('admin-light-active');
  if (scroll && block) {
    block.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
}

watch(() => state.previewVersion, reload);
watch(() => state.previewUrl, (url) => {
  if (stageUrl(url) !== src.value) {
    scrollY = 0;
    loading.value = true;
    src.value = stageUrl(url);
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
  <!-- "cms-preview", "cms-preview-controls", iframe name: classic names (Behat). -->
  <section ref="pane" class="al-preview cms-preview" aria-label="Preview">
    <div class="al-preview__stage" :style="{ width: width * scale + 'px' }">
      <iframe
        v-if="src"
        ref="frame"
        :src="src"
        name="cms-preview-iframe"
        :title="stage === 'Live' ? 'Page preview (published)' : 'Page preview (draft)'"
        class="al-preview__frame"
        :style="{ width: width + 'px', height: `calc((100% ) / ${scale})`, transform: `scale(${scale})` }"
        @load="onLoad"
      ></iframe>
    </div>
    <p v-if="loading" class="al-preview__loading">Loading preview…</p>
    <!-- Version switch in the editor's bottom bar, next to the preview modes (PagesSection). -->
    <Teleport defer to="#al-workbar-preview">
      <div class="al-preview__controls cms-preview-controls al-segments al-segments--small" role="group" aria-label="Version">
        <button type="button" :aria-pressed="stage === 'Stage'" :class="{ 'is-active': stage === 'Stage' }" @click="setStage('Stage')">Draft</button>
        <button type="button" :aria-pressed="stage === 'Live'" :class="{ 'is-active': stage === 'Live' }" @click="setStage('Live')">Published</button>
      </div>
    </Teleport>
  </section>
</template>
