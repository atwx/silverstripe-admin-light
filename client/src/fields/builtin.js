/*
 * Built-in field components for the simple Silverstripe fields.
 *
 * Contract of every field component (built-in or loaded at runtime):
 *   props: field (schema node from SchemaBuilder), modelValue, invalid
 *   emits: update:modelValue
 * Set "holder: false" on a component that renders its own label.
 */
import { h, inject } from 'vue';
import { boot, get, mapAdminLink, navigate, withLocale } from '../api.js';
import { icon } from '../icons.js';

const common = {
  props: {
    field: { type: Object, required: true },
    modelValue: { default: null },
    invalid: { type: Boolean, default: false },
  },
  emits: ['update:modelValue'],
};

const inputAttrs = (props) => ({
  id: props.field.id,
  name: props.field.name,
  disabled: props.field.disabled || props.field.readOnly,
  required: props.field.required,
  'aria-invalid': props.invalid ? 'true' : null,
  'aria-describedby': props.field.description ? `${props.field.id}-description` : null,
});

const options = (field) => (field.source || []).filter((option) => option && option.value !== undefined);

/** Option IDs like Silverstripe's OptionsetField/CheckboxSetField: Form_EditForm_CanViewType_LoggedInUsers */
const optionId = (field, value) => `${field.id}_${String(value).replace(/[^a-zA-Z0-9]/g, '')}`;

export const TextInput = {
  ...common,
  name: 'TextInput',
  setup(props, { emit }) {
    return () => h('input', {
      ...inputAttrs(props),
      class: 'al-input',
      type: props.field.type && props.field.type !== 'hidden' ? props.field.type : 'text',
      maxlength: props.field.attributes?.maxlength,
      placeholder: props.field.attributes?.placeholder,
      value: props.modelValue ?? '',
      onInput: (event) => emit('update:modelValue', event.target.value),
      // Also on change: some ways of setting a value (autofill, WebDriver clear) fire no input event.
      onChange: (event) => emit('update:modelValue', event.target.value),
    });
  },
};

export const TextareaInput = {
  ...common,
  name: 'TextareaInput',
  setup(props, { emit }) {
    return () => h('textarea', {
      ...inputAttrs(props),
      class: 'al-input',
      rows: props.field.attributes?.rows || 5,
      value: props.modelValue ?? '',
      onInput: (event) => emit('update:modelValue', event.target.value),
      // Also on change: some ways of setting a value (autofill, WebDriver clear) fire no input event.
      onChange: (event) => emit('update:modelValue', event.target.value),
    });
  },
};

/** Fallback for HTMLEditorField while no editor module is registered. */
export const HtmlSourceInput = {
  ...common,
  name: 'HtmlSourceInput',
  setup(props, { emit }) {
    return () => h('div', { class: 'al-html-source' }, [
      h('textarea', {
        ...inputAttrs(props),
        class: 'al-input al-input--code',
        rows: 14,
        value: props.modelValue ?? '',
        onInput: (event) => emit('update:modelValue', event.target.value),
        // Also on change: some ways of setting a value (autofill, WebDriver clear) fire no input event.
        onChange: (event) => emit('update:modelValue', event.target.value),
      }),
      h('p', { class: 'al-hint' }, 'HTML source (no editor module registered)'),
    ]);
  },
};

export const CheckboxInput = {
  ...common,
  name: 'CheckboxInput',
  holder: false,
  setup(props, { emit }) {
    return () => h('div', { class: 'al-field al-field--checkbox' }, [
      h('label', { class: 'al-check' }, [
        h('input', {
          ...inputAttrs(props),
          type: 'checkbox',
          checked: !!Number(props.modelValue) || props.modelValue === true,
          onChange: (event) => emit('update:modelValue', event.target.checked),
        }),
        h('span', { innerHTML: htmlOf(props.field.title) }),
      ]),
      props.field.description ? h('p', { class: 'al-hint', id: `${props.field.id}-description`, innerHTML: htmlOf(props.field.description) }) : null,
    ]);
  },
};

export const SelectInput = {
  ...common,
  name: 'SelectInput',
  setup(props, { emit }) {
    return () => {
      const field = props.field;
      const value = props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue);
      const list = options(field);
      const children = [];
      if (field.data?.hasEmptyDefault || !list.some((option) => String(option.value) === value)) {
        children.push(h('option', { value: '' }, field.data?.emptyString || ''));
      }
      list.forEach((option) => children.push(h('option', {
        value: String(option.value),
        disabled: option.disabled,
        selected: String(option.value) === value,
      }, option.title)));
      return h('select', {
        ...inputAttrs(props),
        class: 'al-input',
        value,
        onChange: (event) => emit('update:modelValue', event.target.value),
      }, children);
    };
  },
};

export const OptionsetInput = {
  ...common,
  name: 'OptionsetInput',
  setup(props, { emit }) {
    return () => h('div', { class: 'al-choices', role: 'radiogroup', id: props.field.id, 'aria-labelledby': `${props.field.id}-label` }, options(props.field).map((option) =>
      h('label', { class: 'al-check', for: optionId(props.field, option.value) }, [
        h('input', {
          id: optionId(props.field, option.value),
          type: 'radio',
          name: props.field.name,
          value: String(option.value),
          disabled: option.disabled || props.field.disabled,
          checked: String(option.value) === String(props.modelValue ?? ''),
          onChange: () => emit('update:modelValue', option.value),
        }),
        h('span', option.title),
      ])));
  },
};

export const CheckboxSetInput = {
  ...common,
  name: 'CheckboxSetInput',
  setup(props, { emit }) {
    const selected = () => (Array.isArray(props.modelValue) ? props.modelValue : (props.modelValue ? [props.modelValue] : [])).map(String);
    return () => h('div', { class: 'al-choices', role: 'group', id: props.field.id, 'aria-labelledby': `${props.field.id}-label` }, options(props.field).map((option) =>
      h('label', { class: 'al-check', for: optionId(props.field, option.value) }, [
        h('input', {
          id: optionId(props.field, option.value),
          type: 'checkbox',
          value: String(option.value),
          disabled: option.disabled || props.field.disabled,
          checked: selected().includes(String(option.value)),
          onChange: (event) => {
            const set = new Set(selected());
            event.target.checked ? set.add(String(option.value)) : set.delete(String(option.value));
            emit('update:modelValue', [...set]);
          },
        }),
        h('span', option.title),
      ])));
  },
};

export const ReadonlyValue = {
  ...common,
  name: 'ReadonlyValue',
  setup(props) {
    // The history viewer shows values as readonly inputs (like the classic
    // version form); elsewhere they are text, as in the classic ReadonlyField.
    const asInputs = inject('alReadonlyInputs', false);
    return () => {
      const field = props.field;
      if (field.component === 'HtmlReadonlyField') {
        return h('div', { id: field.id, class: 'al-readonly al-readonly--html readonly', innerHTML: field.value ?? '' });
      }
      let value = field.value;
      const match = options(field).find((option) => String(option.value) === String(value));
      if (match) {
        value = match.title;
      }
      if (asInputs) {
        const text = value === null || value === undefined ? '' : String(value);
        return text.includes('\n')
          ? h('textarea', { id: field.id, class: 'al-input al-readonly', readonly: true, rows: 3, value: text })
          : h('input', { id: field.id, class: 'al-input al-readonly', type: 'text', readonly: true, '^value': text });
      }
      // A <p> with ID and "readonly" class like the classic ReadonlyField;
      // empty values read "('none')" as there.
      if (value === null || value === undefined || value === '') {
        return h('p', { id: field.id, class: 'al-readonly readonly' }, [h('i', "('none')")]);
      }
      return h('p', { id: field.id, class: 'al-readonly readonly' }, String(value));
    };
  },
};

export const LiteralBlock = {
  ...common,
  name: 'LiteralBlock',
  holder: false,
  setup(props) {
    // Literal fields carry server-rendered HTML from the field list. Its admin
    // links (often relative, e.g. "admin/security/roles") open in the light admin.
    const html = () => {
      const value = props.field.value ?? '';
      if (!value.includes('<a')) {
        return value;
      }
      const doc = new DOMParser().parseFromString(`<body>${value}</body>`, 'text/html');
      doc.body.querySelectorAll('a[href]').forEach((anchor) => {
        const href = anchor.getAttribute('href');
        if (/^admin\//.test(href)) {
          anchor.setAttribute('href', `/${href}`);
        }
        anchor.setAttribute('href', mapAdminLink(anchor.getAttribute('href')).href);
      });
      return doc.body.innerHTML;
    };
    const onClick = (event) => {
      const anchor = event.target.closest('a[href]');
      if (!anchor || anchor.target || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) {
        return;
      }
      const url = new URL(anchor.href);
      const base = `${boot.base}/`;
      const segment = url.pathname.slice(base.length).split('/')[0];
      // Only sections the light admin renders; others (files …) load normally.
      if (url.origin === window.location.origin && url.pathname.startsWith(base) && boot.sections?.[segment] && boot.sections[segment] !== 'pages') {
        event.preventDefault();
        navigate(url.pathname.slice(base.length));
      }
    };
    return () => h('div', { class: 'al-literal', innerHTML: html(), onClick });
  },
};

export const HeaderBlock = {
  ...common,
  name: 'HeaderBlock',
  holder: false,
  setup(props) {
    const level = Math.min(Math.max(Number(props.field.data?.headingLevel) || 3, 2), 6);
    return () => h(`h${level}`, { class: 'al-heading', innerHTML: htmlOf(props.field.title) });
  },
};

export const Unsupported = {
  ...common,
  name: 'Unsupported',
  setup(props) {
    const record = inject('record', null);
    return () => h('div', { class: 'al-unsupported' }, [
      h('span', `${shortClass(props.field.class)} is not supported yet; its value stays unchanged. `),
      record?.value?.classicLink ? h('a', { href: withLocale(record.value.classicLink), target: '_blank', rel: 'noopener' }, 'Edit in the classic admin') : null,
    ]);
  },
};

export const LoadError = {
  name: 'LoadError',
  setup() {
    return () => h('div', { class: 'al-unsupported' }, 'The field component could not be loaded.');
  },
};

export function shortClass(name) {
  return String(name || 'Field').split('\\').pop();
}

/** Schema titles/descriptions are plain strings or {html: "..."} */
export function htmlOf(value) {
  if (value && typeof value === 'object' && 'html' in value) {
    return value.html;
  }
  const div = document.createElement('div');
  div.textContent = value ?? '';
  return div.innerHTML;
}

/**
 * ConfirmedPasswordField: password and confirmation (and the current password
 * when required). With "showOnClick" the inputs open behind a button, as for
 * existing members. Value: {_Password, _ConfirmPassword, _PasswordFieldVisible}.
 */
export const ConfirmedPasswordInput = {
  ...common,
  name: 'ConfirmedPasswordInput',
  holder: false,
  // Renders without field holder, so it shows the field's errors itself.
  inject: { form: { default: null } },
  data() {
    return { open: !this.field.data?.showOnClick, strength: null, timer: null };
  },
  beforeUnmount() {
    clearTimeout(this.timer);
  },
  methods: {
    /** Strength feedback from the field's endpoint (same messages as its validation). */
    checkStrength(password) {
      clearTimeout(this.timer);
      const url = this.field.data?.strengthUrl;
      if (!url || !password) {
        this.strength = null;
        return;
      }
      this.timer = setTimeout(async () => {
        const response = await fetch(url, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          body: JSON.stringify({ password }),
        });
        this.strength = response.ok ? await response.json() : null;
      }, 250);
    },
  },
  render() {
    const field = this.field;
    const data = field.data || {};
    const value = this.modelValue && typeof this.modelValue === 'object' ? this.modelValue : {};
    const update = (key, input) => {
      if (key === '_Password') {
        this.checkStrength(input);
      }
      this.$emit('update:modelValue', {
        ...value,
        [key]: input,
        ...(data.showOnClick ? { _PasswordFieldVisible: '1' } : {}),
      });
    };
    if (!this.open) {
      // A link like the classic field (its Behat steps "follow" it).
      return h('div', { class: 'al-field al-field--wide' }, [
        h('a', { href: '#', role: 'button', class: 'al-btn al-btn--inline', onClick: (event) => { event.preventDefault(); this.open = true; } }, data.showOnClickTitle || 'Change Password'),
      ]);
    }
    const strength = this.strength;
    const tooLow = strength && data.minStrength !== undefined && strength.strength < data.minStrength;
    const error = this.form?.errors?.[field.name] || field.message;
    return h('div', { class: ['al-password-fields', { 'has-error': error }] }, [
      error ? h('p', { class: 'al-message al-message--error', role: 'alert' }, error.value ?? error) : null,
      ...(data.inputs || []).map((input) => h('div', { class: 'al-field' }, [
      h('label', { class: 'al-label', for: input.id }, input.title),
      h('div', { class: 'al-control' }, [
        h('input', {
          id: input.id,
          name: `${field.name}[${input.key}]`,
          type: 'password',
          class: 'al-input',
          autocomplete: input.key === '_CurrentPassword' ? 'current-password' : 'new-password',
          value: value[input.key] || '',
          'aria-invalid': this.invalid ? 'true' : null,
          'aria-describedby': input.key === '_Password' && data.strengthUrl ? `${input.id}__strength` : null,
          disabled: field.disabled || field.readOnly,
          onInput: (event) => update(input.key, event.target.value),
        }),
        input.key === '_Password' && data.strengthUrl
          ? h('p', { id: `${input.id}__strength`, class: ['al-hint', tooLow ? 'al-message al-message--error' : ''], role: 'status' }, strength
            ? [strength.message, tooLow ? h('span', { class: 'al-strength__low' }, ` ${strength.tooLow}`) : null]
            : '')
          : null,
      ]),
    ])),
    ]);
  },
};

/**
 * PermissionCheckboxSetField: permission codes grouped by category. Inherited
 * codes (from roles or parent groups) are checked and disabled, with a note.
 * Value: {CODE: CODE} for the directly assigned codes (posted as Permissions[CODE]).
 */
export const PermissionCheckboxes = {
  ...common,
  name: 'PermissionCheckboxes',
  setup(props, { emit }) {
    return () => {
      const value = props.modelValue && typeof props.modelValue === 'object' ? props.modelValue : {};
      const toggle = (code, on) => {
        const next = { ...value };
        if (on) {
          next[code] = code;
        } else {
          delete next[code];
        }
        emit('update:modelValue', next);
      };
      // Codes implied by a broader one, as in the classic field: ADMIN implies all,
      // "Access to all CMS sections" all CMS_ACCESS_* codes. They show as checked
      // and disabled; the stored selection stays, so unchecking restores it.
      const implied = (code) => (value.ADMIN && code !== 'ADMIN')
        || (value.CMS_ACCESS_LeftAndMain && code.startsWith('CMS_ACCESS_') && code !== 'CMS_ACCESS_LeftAndMain');
      return h('div', { class: ['al-permissions', props.field.extraClass], id: props.field.id }, (props.field.data?.categories || []).map((category) => h('fieldset', { class: 'al-permissions__group' }, [
        h('legend', category.title),
        ...category.items.map((item) => {
          const byBroader = !item.disabled && implied(item.code);
          return h('div', { class: 'al-check' }, [
            h('input', {
              id: item.id,
              type: 'checkbox',
              name: `${props.field.name}[${item.code}]`,
              value: item.code,
              checked: item.disabled ? item.checked : (byBroader || !!value[item.code]),
              disabled: item.disabled || byBroader || props.field.readOnly || props.field.disabled,
              'aria-describedby': item.help ? `${item.id}__help` : null,
              onChange: (event) => toggle(item.code, event.target.checked),
            }),
            h('label', { for: item.id }, [item.title, item.note ? h('small', { class: 'al-permissions__note' }, ` (${item.note})`) : null]),
            item.help ? h('span', { id: `${item.id}__help`, class: 'al-visually-hidden' }, item.help) : null,
          ]);
        }),
      ])));
    };
  },
};

/**
 * SiteTreeURLSegmentField: the segment with an edit button; editing shows the
 * segment input with OK and Cancel. OK takes the segment the server makes of
 * the input (cleaned, unique among the siblings).
 *
 * A changed page name, like in the classic admin: the segment follows it while
 * the page was never published and still has the default segment ("new-page");
 * otherwise "Update from page name" offers it. Navigation label and meta title
 * that equal the old name follow it too.
 */
export const URLSegmentInput = {
  ...common,
  name: 'URLSegmentInput',
  inject: {
    form: { from: 'form', default: null },
    record: { from: 'record', default: null },
  },
  data() {
    return { editing: false, draft: '', busy: false, error: '', fromTitle: false, lastTitle: null, timer: null };
  },
  created() {
    this.lastTitle = this.form?.values?.Title ?? null;
  },
  beforeUnmount() {
    clearTimeout(this.timer);
  },
  watch: {
    'form.values.Title'(title) {
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.titleChanged(title), 400);
    },
  },
  computed: {
    /** The page record (injected refs are unwrapped in the options API). */
    page() {
      return (this.record && 'id' in this.record ? this.record : this.record?.value) || null;
    },
    pageId() {
      return this.page?.id || null;
    },
    /** The segment follows the page name (new page, never published). */
    follows() {
      const fallback = this.field.data?.defaultUrl;
      return !!fallback && String(this.modelValue ?? '').startsWith(fallback) && !this.page?.isPublished;
    },
  },
  methods: {
    /** The server's segment for a text; null when there is none. */
    async suggest(value) {
      if (!this.pageId) {
        return value.trim();
      }
      const data = await get(`/url-segment/${this.pageId}`, { value });
      return data.value;
    },
    titleChanged(title) {
      const old = this.lastTitle;
      this.lastTitle = title;
      if (!title || title === old || this.field.readOnly || this.field.disabled) {
        return;
      }
      const values = this.form?.values;
      ['MenuTitle', 'MetaTitle'].forEach((name) => {
        if (values && name in values && values[name] === old) {
          values[name] = title;
        }
      });
      if (this.follows) {
        this.updateFromTitle();
      } else {
        this.fromTitle = true;
      }
    },
    async updateFromTitle() {
      const title = this.form?.values?.Title;
      if (!title) {
        return;
      }
      try {
        const value = await this.suggest(title);
        if (value) {
          this.$emit('update:modelValue', value);
        }
        this.fromTitle = false;
      } catch {
        // Kept: the segment stays as it is.
      }
    },
    start() {
      this.draft = this.modelValue ?? '';
      this.error = '';
      this.editing = true;
      this.$nextTick(() => document.getElementById(this.field.id)?.focus());
    },
    async confirm() {
      if (this.busy) {
        return;
      }
      if (!this.draft.trim()) {
        this.error = 'Please enter a URL segment or click cancel';
        return;
      }
      this.busy = true;
      this.error = '';
      try {
        const value = await this.suggest(this.draft);
        this.$emit('update:modelValue', value);
        this.editing = false;
        this.fromTitle = false;
      } catch (e) {
        this.error = e.message;
        this.$nextTick(() => document.getElementById(this.field.id)?.focus());
      } finally {
        this.busy = false;
      }
    },
  },
  render() {
    const field = this.field;
    const data = field.data || {};
    // prefix: base URL with the parent path.
    const live = `${data.prefix || ''}${this.modelValue ?? ''}`;
    const editable = !(field.readOnly || field.disabled);
    if (!this.editing) {
      // The full path as tooltip (the page's links are in the editor's "View page" menu).
      return h('div', { class: 'al-urlsegment' }, [
        h('span', { class: 'al-urlsegment__segment', title: new URL(live, window.location.href).pathname }, this.modelValue || '/'),
        editable ? h('button', {
          type: 'button',
          class: 'al-btn al-btn--small al-btn--icon-only',
          title: 'Edit URL segment',
          onClick: this.start,
        }, [h('span', { class: 'al-icon-wrap', 'aria-hidden': 'true', innerHTML: icon('pencil') }), h('span', { class: 'al-visually-hidden' }, 'Edit')]) : null,
        editable && this.fromTitle ? h('button', {
          type: 'button',
          class: 'al-btn al-btn--small al-urlsegment__update',
          onClick: this.updateFromTitle,
        }, 'Update from page name') : null,
      ]);
    }
    return h('div', { class: 'al-urlsegment' }, [
      h('span', { class: 'al-urlsegment__prefix' }, data.prefix || ''),
      h('input', {
        ...inputAttrs(this),
        class: 'al-input al-urlsegment__input',
        value: this.draft,
        'aria-invalid': this.error ? 'true' : null,
        'aria-describedby': this.error ? `${field.id}-error` : null,
        onInput: (event) => { this.draft = event.target.value; },
        onChange: (event) => { this.draft = event.target.value; },
        onKeydown: (event) => {
          if (event.key === 'Enter') {
            event.preventDefault();
            this.confirm();
          } else if (event.key === 'Escape') {
            this.editing = false;
          }
        },
      }),
      h('button', { type: 'button', class: 'al-btn al-btn--small al-btn--primary', disabled: this.busy, onClick: this.confirm }, 'OK'),
      h('button', { type: 'button', class: 'al-btn al-btn--small', onClick: () => { this.editing = false; } }, 'Cancel'),
      this.error ? h('p', { id: `${field.id}-error`, class: 'al-message al-message--error', role: 'alert' }, this.error) : null,
      data.help ? h('p', { class: 'al-hint' }, data.help) : null,
    ]);
  },
};
