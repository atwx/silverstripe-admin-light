/*
 * Admin Light shell. Also the small SDK for field modules loaded at runtime:
 *   import { get, post, injectStyle } from 'admin-light';
 * ("admin-light" resolves through the import map to this module.)
 */
import { createApp } from 'vue';
import 'wunderbaum/dist/wunderbaum.css';
import './icons.css';
import './style.css';
import App from './App.vue';

export { boot, state, get, post, upload, injectStyle, pageLink, openPage, mapAdminLink, withLocale, draftChanged, showToast, navigate, adminLink, apiUrl } from './api.js';
export { htmlOf, shortClass, Unsupported } from './fields/builtin.js';
export { resolveField } from './registry.js';
export { useFormState, provideFormState } from './form-state.js';
export { default as FieldNodes } from './components/FieldNodes.vue';
export { default as FieldHolder } from './components/FieldHolder.vue';
export { default as PagePicker } from './components/PagePicker.vue';
export { default as Modal } from './components/Modal.vue';
export { default as AlIcon } from './components/AlIcon.vue';
export { icon, classIcon } from './icons.js';
// The Files section as a picker (mode="select"), e.g. for upload fields.
export { default as FileBrowser } from './sections/FilesSection.vue';

export function mount(element) {
  return createApp(App).mount(element);
}
