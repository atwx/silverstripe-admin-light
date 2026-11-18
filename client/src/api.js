import { reactive } from 'vue';

/** Boot data rendered by the AdminLight controller. */
export const boot = JSON.parse(document.getElementById('admin-light-boot')?.textContent || '{}');

/** Shared client state: current locale and page. */
function readPref(key, fallback) {
  try {
    return window.localStorage.getItem(`admin-light.${key}`) || fallback;
  } catch {
    return fallback;
  }
}

export function writePref(key, value) {
  try {
    window.localStorage.setItem(`admin-light.${key}`, value);
  } catch {
    // Private mode etc.: the preference is just not remembered.
  }
}

export const state = reactive({
  locale: boot.locale || null,
  currentId: null,
  // Preview: off | split | only; device: desktop | tablet | mobile
  preview: readPref('preview', 'off'),
  device: readPref('device', 'desktop'),
  previewUrl: null,
  // Bumped whenever the draft changed on the server; the preview reloads.
  previewVersion: 0,
  // Block selected in the editor / clicked in the preview: { id, at }
  blockFromEditor: null,
  blockFromPreview: null,
});

/** Tell the preview that the draft changed. */
export function draftChanged() {
  state.previewVersion++;
}

function url(path, params = {}) {
  const target = new URL(boot.api + path, window.location.origin);
  const all = { ...params, l: state.locale };
  for (const [key, value] of Object.entries(all)) {
    if (value !== null && value !== undefined && value !== '') {
      target.searchParams.set(key, value);
    }
  }
  return target;
}

async function handle(response) {
  const data = await response.json().catch(() => ({ error: `${response.status} ${response.statusText}` }));
  // 422: validation errors come with the form payload.
  if (!response.ok && response.status !== 422) {
    throw new Error(data.error || `${response.status} ${response.statusText}`);
  }
  return data;
}

/** GET a JSON API endpoint below /light/api. */
export async function get(path, params) {
  const response = await fetch(url(path, params), {
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
  });
  return handle(response);
}

/** POST form-encoded values (Silverstripe forms parse them natively). */
export async function post(path, values, params) {
  const body = new URLSearchParams();
  body.append('SecurityID', boot.securityID);
  for (const [name, value] of Object.entries(values)) {
    appendValue(body, name, value);
  }
  const response = await fetch(url(path, params), {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
    body,
  });
  return handle(response);
}

/** POST multipart form data (file uploads). */
export async function upload(path, formData, params) {
  formData.append('SecurityID', boot.securityID);
  const response = await fetch(url(path, params), {
    method: 'POST',
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
    body: formData,
  });
  return handle(response);
}

function appendValue(body, name, value) {
  if (Array.isArray(value)) {
    if (!value.length) {
      body.append(name, '');
    }
    // Lists of objects keep their index: Items[0][Question]=...
    value.forEach((item, index) => (item && typeof item === 'object'
      ? appendValue(body, `${name}[${index}]`, item)
      : body.append(`${name}[]`, item ?? '')));
  } else if (value && typeof value === 'object') {
    Object.entries(value).forEach(([key, item]) => appendValue(body, `${name}[${key}]`, item));
  } else if (value === true) {
    body.append(name, '1');
  } else if (value === false || value === null || value === undefined) {
    body.append(name, '');
  } else {
    body.append(name, String(value));
  }
}

/**
 * Inject CSS of a field module once. Field modules import their styles with
 * Vite's "?inline" suffix (or as a string) and call this at import time.
 */
export function injectStyle(id, css) {
  if (document.getElementById(id)) {
    return;
  }
  const style = document.createElement('style');
  style.id = id;
  style.textContent = css;
  document.head.append(style);
}

/** Add the current locale to a link (Fluent reads ?l= in the classic admin too). */
export function withLocale(link) {
  if (!link || !state.locale) {
    return link;
  }
  const target = new URL(link, window.location.origin);
  target.searchParams.set('l', state.locale);
  return target.pathname + target.search;
}

/** Client-side link inside the light admin, keeping the locale. */
export function pageLink(id) {
  const target = new URL(`${boot.base}/pages/edit/${id}`, window.location.origin);
  if (state.locale) {
    target.searchParams.set('l', state.locale);
  }
  return target.pathname + target.search;
}
