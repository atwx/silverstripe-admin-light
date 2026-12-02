<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { post } from '../api.js';
import Modal from './Modal.vue';

/**
 * Basic image editing (AssetAdmin's ImageEditor): rotate, flip, crop (free or
 * with an aspect ratio) and resize with the ratio locked. Shows a canvas
 * preview; "Apply" replaces the image's bytes on the server (draft), with an
 * optional backup copy of the original.
 *
 * The crop box is moved and resized with the pointer, or with the keyboard
 * when it has focus: arrow keys move it, Shift+arrow keys resize it.
 */
const props = defineProps({
  record: { type: Object, required: true },
  backupByDefault: { type: Boolean, default: true },
});
const emit = defineEmits(['close', 'applied']);

const original = { width: Number(props.record.width) || 0, height: Number(props.record.height) || 0 };
const rotate = ref(0);
const flip = reactive({ horizontal: false, vertical: false });
const cropping = ref(false);
// Fractions of the rotated image, as ImageEditor expects them.
const crop = reactive({ x: 0, y: 0, width: 1, height: 1 });
const aspect = ref('free');
const width = ref('');
const height = ref('');
const backup = ref(props.backupByDefault);
const busy = ref(false);
const error = ref('');
const canvas = ref(null);
const stage = ref(null);
let image = null;

const ASPECTS = [['free', 'Free'], ['1:1', '1:1'], ['4:3', '4:3'], ['3:2', '3:2'], ['16:9', '16:9']];

const quarterTurn = computed(() => rotate.value === 90 || rotate.value === 270);
const working = computed(() => (quarterTurn.value
  ? { width: original.height, height: original.width }
  : { width: original.width, height: original.height }));
const cropPx = computed(() => ({
  width: Math.max(1, Math.round(crop.width * working.value.width)),
  height: Math.max(1, Math.round(crop.height * working.value.height)),
}));
const resizeWidth = computed(() => (width.value === '' ? null : Number(width.value)));
const tooLarge = computed(() => resizeWidth.value !== null && resizeWidth.value > cropPx.value.width);
const invalidSize = computed(() => resizeWidth.value !== null && (!Number.isInteger(resizeWidth.value) || resizeWidth.value < 1));
const changed = computed(() => rotate.value !== 0 || flip.horizontal || flip.vertical
  || crop.x > 0.0001 || crop.y > 0.0001 || crop.width < 0.9999 || crop.height < 0.9999
  || (resizeWidth.value !== null && resizeWidth.value !== cropPx.value.width));
const canApply = computed(() => changed.value && !tooLarge.value && !invalidSize.value && !busy.value);

/** Height for a typed width, locked to the crop's ratio (as the server rounds). */
function deriveHeight() {
  if (resizeWidth.value === null || !resizeWidth.value) {
    height.value = '';
    return;
  }
  height.value = String(Math.max(1, Math.round(resizeWidth.value * cropPx.value.height / cropPx.value.width)));
}
watch(width, deriveHeight);
function onHeightInput(event) {
  const value = Number(event.target.value);
  height.value = event.target.value;
  width.value = value ? String(Math.max(1, Math.round(value * cropPx.value.width / cropPx.value.height))) : '';
}

// Preview
const view = reactive({ scale: 1, width: 0, height: 0 });
function draw() {
  const el = canvas.value;
  if (!el || !image) {
    return;
  }
  const maxWidth = Math.min(stage.value?.clientWidth || 640, 640);
  const maxHeight = 420;
  // Small images are shown enlarged (up to 6x), large ones fit the stage.
  const scale = Math.min(maxWidth / working.value.width, maxHeight / working.value.height, 6) || 1;
  view.scale = scale;
  view.width = Math.round(working.value.width * scale);
  view.height = Math.round(working.value.height * scale);
  el.width = view.width;
  el.height = view.height;
  const ctx = el.getContext('2d');
  ctx.imageSmoothingEnabled = scale < 1;
  ctx.save();
  ctx.translate(view.width / 2, view.height / 2);
  ctx.rotate((rotate.value * Math.PI) / 180);
  ctx.scale(flip.horizontal ? -1 : 1, flip.vertical ? -1 : 1);
  ctx.drawImage(image, (-original.width * scale) / 2, (-original.height * scale) / 2, original.width * scale, original.height * scale);
  ctx.restore();
}
watch([rotate, () => flip.horizontal, () => flip.vertical], () => nextTick(draw));

function resetCrop() {
  Object.assign(crop, { x: 0, y: 0, width: 1, height: 1 });
  applyAspect();
}
function doRotate() {
  rotate.value = (rotate.value + 90) % 360;
  resetCrop();
}
function toggleCrop() {
  cropping.value = !cropping.value;
  if (!cropping.value) {
    resetCrop();
    aspect.value = 'free';
  }
}

/** Fit the crop box to the chosen aspect ratio, centred in its current area. */
function applyAspect() {
  if (aspect.value === 'free') {
    return;
  }
  const [a, b] = aspect.value.split(':').map(Number);
  const target = a / b;
  const w = crop.width * working.value.width;
  const h = crop.height * working.value.height;
  let nw = w;
  let nh = h;
  if (w / h > target) {
    nw = h * target;
  } else {
    nh = w / target;
  }
  crop.x += (crop.width - nw / working.value.width) / 2;
  crop.y += (crop.height - nh / working.value.height) / 2;
  crop.width = nw / working.value.width;
  crop.height = nh / working.value.height;
}
watch(aspect, () => {
  if (cropping.value) {
    applyAspect();
  }
});
watch(() => [crop.width, crop.height], deriveHeight);

function clampCrop() {
  const minW = 1 / working.value.width;
  const minH = 1 / working.value.height;
  crop.width = Math.min(Math.max(crop.width, minW), 1);
  crop.height = Math.min(Math.max(crop.height, minH), 1);
  crop.x = Math.min(Math.max(crop.x, 0), 1 - crop.width);
  crop.y = Math.min(Math.max(crop.y, 0), 1 - crop.height);
}

// Pointer: drag the box, or its corner handle to resize.
let dragging = null;
function onCropPointerdown(event, mode) {
  event.preventDefault();
  event.stopPropagation();
  dragging = { mode, x: event.clientX, y: event.clientY, start: { ...crop } };
  window.addEventListener('pointermove', onCropPointermove);
  window.addEventListener('pointerup', onCropPointerup, { once: true });
}
function onCropPointermove(event) {
  if (!dragging) {
    return;
  }
  const dx = (event.clientX - dragging.x) / view.width;
  const dy = (event.clientY - dragging.y) / view.height;
  if (dragging.mode === 'move') {
    crop.x = dragging.start.x + dx;
    crop.y = dragging.start.y + dy;
  } else {
    crop.width = dragging.start.width + dx;
    crop.height = aspect.value === 'free' ? dragging.start.height + dy : heightForAspect(crop.width);
  }
  clampCrop();
}
function onCropPointerup() {
  window.removeEventListener('pointermove', onCropPointermove);
  dragging = null;
}
function heightForAspect(fractionWidth) {
  const [a, b] = aspect.value.split(':').map(Number);
  return (fractionWidth * working.value.width * b) / a / working.value.height;
}
function onCropKeydown(event) {
  const step = event.altKey ? 0.1 : 0.02;
  const moves = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
  const move = moves[event.key];
  if (!move) {
    return;
  }
  event.preventDefault();
  if (event.shiftKey) {
    crop.width += move[0];
    crop.height = aspect.value === 'free' ? crop.height + move[1] : heightForAspect(crop.width);
  } else {
    crop.x += move[0];
    crop.y += move[1];
  }
  clampCrop();
}

async function apply() {
  if (!canApply.value) {
    return;
  }
  busy.value = true;
  error.value = '';
  const payload = {
    fileId: props.record.id,
    flip: { ...flip },
    rotate: rotate.value,
    crop: { ...crop },
    backupOriginal: backup.value,
  };
  if (resizeWidth.value !== null && resizeWidth.value !== cropPx.value.width) {
    payload.resize = { width: resizeWidth.value };
  }
  try {
    const data = await post('/assets/edit-image', { payload: JSON.stringify(payload) });
    emit('applied', data.record);
  } catch (e) {
    error.value = e.message;
  } finally {
    busy.value = false;
  }
}

function onResize() {
  draw();
}
onMounted(() => {
  image = new Image();
  image.onload = () => nextTick(draw);
  image.onerror = () => { error.value = 'The image could not be loaded for the preview.'; };
  // Cache-busting: the bytes change with every edit.
  image.src = `${props.record.url}${props.record.url.includes('?') ? '&' : '?'}v=${Date.now()}`;
  window.addEventListener('resize', onResize);
});
onBeforeUnmount(() => window.removeEventListener('resize', onResize));
</script>

<template>
  <Modal open title="Edit image" width="760px" @close="emit('close')">
    <div class="al-imgedit image-editor-modal">
      <div class="al-imgedit__toolbar" role="toolbar" aria-label="Image tools">
        <button type="button" class="al-btn al-btn--small" @click="doRotate">Rotate</button>
        <button type="button" class="al-btn al-btn--small" :aria-pressed="flip.horizontal" @click="flip.horizontal = !flip.horizontal">Flip horizontal</button>
        <button type="button" class="al-btn al-btn--small" :aria-pressed="flip.vertical" @click="flip.vertical = !flip.vertical">Flip vertical</button>
        <button type="button" class="al-btn al-btn--small" :aria-pressed="cropping" @click="toggleCrop">Crop</button>
        <select v-if="cropping" v-model="aspect" class="al-input image-editor-modal__aspect" aria-label="Aspect ratio">
          <option v-for="[value, label] in ASPECTS" :key="value" :value="value">{{ label }}</option>
        </select>
      </div>

      <div ref="stage" class="al-imgedit__stage">
        <div class="al-imgedit__canvas" :style="{ width: `${view.width}px`, height: `${view.height}px` }">
          <canvas ref="canvas" role="img" :aria-label="`Preview of ${record.title}`"></canvas>
          <div
            v-if="cropping"
            class="al-imgedit__crop"
            tabindex="0"
            role="group"
            aria-label="Crop area. Arrow keys move it, Shift and arrow keys resize it."
            :style="{ left: `${crop.x * view.width}px`, top: `${crop.y * view.height}px`, width: `${crop.width * view.width}px`, height: `${crop.height * view.height}px` }"
            @pointerdown="onCropPointerdown($event, 'move')"
            @keydown="onCropKeydown"
          >
            <span class="al-imgedit__handle" aria-hidden="true" @pointerdown="onCropPointerdown($event, 'resize')"></span>
          </div>
        </div>
      </div>

      <p class="al-imgedit__dims" aria-live="polite">
        Original: {{ original.width }} x {{ original.height }}
        <template v-if="cropping"> · Cropped: {{ cropPx.width }} x {{ cropPx.height }}</template>
      </p>

      <div class="al-imgedit__resize">
        <label class="al-imgedit__size" for="image-editor-modal-width">Width
          <input id="image-editor-modal-width" v-model="width" class="al-input" type="number" min="1" :placeholder="String(cropPx.width)" name="image-editor-modal-width" :aria-invalid="tooLarge || invalidSize" aria-describedby="image-editor-modal-size-message">
        </label>
        <span aria-hidden="true">×</span>
        <label class="al-imgedit__size" for="image-editor-modal-height">Height
          <input id="image-editor-modal-height" :value="height" class="al-input" type="number" min="1" :placeholder="String(cropPx.height)" name="image-editor-modal-height" @input="onHeightInput">
        </label>
        <span class="al-hint">px, ratio locked</span>
      </div>
      <p id="image-editor-modal-size-message" class="al-message al-message--error" :hidden="!tooLarge" role="alert">{{ tooLarge ? `Cannot be larger than the original image (${cropPx.width} x ${cropPx.height})` : '' }}</p>

      <label class="al-check">
        <input v-model="backup" type="checkbox" name="backupOriginal">
        Back up the original image
      </label>
      <p class="al-hint">The edited image will be saved as draft, publish the image to update it on the live site</p>
      <p v-if="error" class="al-alert al-alert--error" role="alert">{{ error }}</p>
    </div>
    <template #actions>
      <button type="button" class="al-btn al-btn--primary" :disabled="!canApply" @click="apply">{{ busy ? 'Applying…' : 'Apply' }}</button>
      <button type="button" class="al-btn" @click="emit('close')">Cancel</button>
    </template>
  </Modal>
</template>
