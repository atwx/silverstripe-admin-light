import { reactive } from 'vue';

/** Boot data rendered by the AdminLight controller. */
export const boot = JSON.parse(document.getElementById('admin-light-boot')?.textContent || '{}');

/** Shared client state: current locale and page. */
export function readPref(key, fallback) {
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

/** URL of an API endpoint (for links: downloads, print views). */
export function apiUrl(path, params = {}) {
  return url(path, params).toString();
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

// Requests in flight. window.__ajaxStatus is what Silverstripe's Behat steps wait
// for (they hook it into jQuery in the classic admin).
let pending = 0;
window.__ajaxStatus = () => (pending > 0 ? 'waiting' : 'no ajax');

/** Count a promise as pending work for the Behat steps (requests, module loads). */
export async function track(request) {
  pending++;
  try {
    return await request;
  } finally {
    // Let Vue render the response before the request counts as done.
    setTimeout(() => { pending--; }, 0);
  }
}

async function handle(response) {
  const text = await response.text();
  let data;
  try {
    data = JSON.parse(text);
  } catch {
    // Not JSON (a PHP error page in dev mode): its first words say what went wrong.
    const plain = new DOMParser().parseFromString(text, 'text/html').body?.textContent?.replace(/\s+/g, ' ').trim();
    data = { error: `${response.status} ${response.statusText} ${(plain || '').slice(0, 300)}`.trim() };
  }
  // 422: validation errors come with the form payload.
  if (!response.ok && response.status !== 422) {
    throw new Error(data.error || `${response.status} ${response.statusText}`);
  }
  return data;
}

/**
 * Session expiry: the API answers 403 with "X-Reauthenticate" (as for the
 * classic admin's ajax requests). The shell then shows the CMS login dialog
 * (CMSSecurity in an iframe); after logging in again its page posts the new
 * SecurityID, and the request runs again.
 */
export const login = reactive({ open: false, url: '' });
let loginWaiters = [];

function requestLogin() {
  if (!boot.cmsLogin) {
    return Promise.reject(new Error('Not logged in'));
  }
  if (!login.open) {
    const target = new URL(boot.cmsLogin, window.location.origin);
    if (boot.tempID) {
      target.searchParams.set('tempid', boot.tempID);
    }
    target.searchParams.set('BackURL', window.location.href);
    login.url = target.toString();
    login.open = true;
  }
  return new Promise((resolve, reject) => loginWaiters.push({ resolve, reject }));
}

/** Login dialog closed: requests waiting for it run again (or fail when cancelled). */
export function finishLogin(success) {
  login.open = false;
  const waiters = loginWaiters;
  loginWaiters = [];
  waiters.forEach((waiter) => (success ? waiter.resolve() : waiter.reject(new Error('Not logged in'))));
}

window.addEventListener('message', (event) => {
  if (event.origin !== window.location.origin || typeof event.data !== 'string') {
    return;
  }
  let message;
  try {
    message = JSON.parse(event.data);
  } catch {
    return;
  }
  if (message?.type === 'callback' && message.callback === 'reauthenticate') {
    if (message.data?.SecurityID) {
      boot.securityID = message.data.SecurityID;
    }
    if (message.data?.TempID) {
      boot.tempID = message.data.TempID;
    }
    finishLogin(true);
  }
});

/** Run a request; after a session expiry, once more after logging in again. */
async function send(request) {
  return track((async () => {
    let response = await request();
    if (response.status === 403 && response.headers.get('X-Reauthenticate')) {
      await requestLogin();
      response = await request();
    }
    return handle(response);
  })());
}

/** GET a JSON API endpoint below /light/api. */
export async function get(path, params) {
  return send(() => fetch(url(path, params), {
    credentials: 'same-origin',
    headers: { Accept: 'application/json' },
  }));
}

/** POST form-encoded values (Silverstripe forms parse them natively). */
export async function post(path, values, params) {
  return send(() => {
    // Built per attempt: a new login brings a new SecurityID.
    const body = new URLSearchParams();
    body.append('SecurityID', boot.securityID);
    for (const [name, value] of Object.entries(values)) {
      appendValue(body, name, value);
    }
    return fetch(url(path, params), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      body,
    });
  });
}

/** POST multipart form data (file uploads). */
export async function upload(path, formData, params) {
  return send(() => {
    formData.set('SecurityID', boot.securityID);
    return fetch(url(path, params), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      body: formData,
    });
  });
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

/**
 * Open a page in the editor (from field modules), optionally in another locale
 * and with one of its blocks opened. The shell asks about unsaved changes first.
 *
 * @param {number|string} id
 * @param {{locale?: string, block?: number|string}} [options]
 */
export function openPage(id, options = {}) {
  window.dispatchEvent(new CustomEvent('admin-light:open', {
    detail: { id: Number(id), locale: options.locale || null, block: options.block ? Number(options.block) : null },
  }));
}

const CLASSIC_PAGE = /(?:^|\/)admin\/pages\/edit\/show\/(\d+)/;
const CLASSIC_ELEMENT = /(?:^|\/)admin\/pages\/edit\/EditForm\/(\d+)\/field\/[^/]+\/item\/(\d+)/;

/**
 * Map a link from server-rendered HTML (GridField cells and the like) into the
 * light admin: pages and Elemental blocks open here, other relative admin links
 * get a root-relative URL with the current locale.
 *
 * @returns {{href: string, page?: {id: number, locale?: string, block?: number}}}
 */
export function mapAdminLink(href) {
  if (!href || /^(#|mailto:|tel:)/i.test(href) || (/^[a-z][a-z0-9+.-]*:\/\//i.test(href) && !href.startsWith(window.location.origin))) {
    return { href };
  }
  const url = new URL(href, `${window.location.origin}/`);
  const locale = url.searchParams.get('l') || undefined;
  let match = url.pathname.match(CLASSIC_ELEMENT);
  if (match) {
    return { href: pageLink(match[1]), page: { id: Number(match[1]), locale, block: Number(match[2]) } };
  }
  match = url.pathname.match(CLASSIC_PAGE);
  if (match) {
    const link = new URL(pageLink(match[1]), window.location.origin);
    if (locale) {
      link.searchParams.set('l', locale);
    }
    return { href: link.pathname + link.search, page: { id: Number(match[1]), locale } };
  }
  return { href: withLocale(url.pathname + url.search + url.hash) };
}

/** Client-side link inside the light admin, keeping the locale. */
export function pageLink(id) {
  const target = new URL(`${boot.base}/pages/edit/show/${id}`, window.location.origin);
  if (state.locale) {
    target.searchParams.set('l', state.locale);
  }
  return target.pathname + target.search;
}

/**
 * Toasts (short success/error notices), rendered by the shell with the classic
 * admin's class names (.toasts .toast--success), which Behat steps look for.
 */
export const toasts = reactive([]);
let toastSeq = 0;

export function dismissToast(id) {
  const index = toasts.findIndex((toast) => toast.id === id);
  if (index >= 0) {
    toasts.splice(index, 1);
  }
}

/**
 * @param {string} text
 * @param {string} [type] success, error, info
 * @param {{label: string, run: Function}[]} [actions] buttons in the toast (e.g. "Go to folder")
 */
export function showToast(text, type = 'success', actions = []) {
  if (!text) {
    return;
  }
  const id = ++toastSeq;
  toasts.push({ id, text, type, actions });
  setTimeout(() => dismissToast(id), 8000);
}

/** URL of a light admin path ("security/users/…"), keeping the locale. */
export function adminLink(path) {
  return withLocale(`${boot.base}/${String(path).replace(/^\/+/, '')}`);
}

/**
 * Navigate inside the light admin (from sections and field modules). The shell
 * asks about unsaved changes unless "force" is set (e.g. right after saving).
 *
 * @param {string} path light path, e.g. "security/users/EditForm/field/users/item/3"
 * @param {{force?: boolean, replace?: boolean, focus?: boolean}} [options]
 */
export function navigate(path, options = {}) {
  window.dispatchEvent(new CustomEvent('admin-light:navigate', { detail: { path, ...options } }));
}
