/*
 * Built-in field components for the simple Silverstripe fields.
 *
 * Contract of every field component (built-in or loaded at runtime):
 *   props: field (schema node from SchemaBuilder), modelValue, invalid
 *   emits: update:modelValue
 * Set "holder: false" on a component that renders its own label.
 */
import { h, inject } from 'vue';
import { withLocale } from '../api.js';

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
    return () => {
      const field = props.field;
      if (field.component === 'HtmlReadonlyField') {
        return h('div', { class: 'al-readonly al-readonly--html', innerHTML: field.value ?? '' });
      }
      let value = field.value;
      const match = options(field).find((option) => String(option.value) === String(value));
      if (match) {
        value = match.title;
      }
      return h('div', { class: 'al-readonly' }, value === null || value === '' ? '–' : String(value));
    };
  },
};

export const LiteralBlock = {
  ...common,
  name: 'LiteralBlock',
  holder: false,
  setup(props) {
    // Literal fields carry server-rendered HTML from the field list.
    return () => h('div', { class: 'al-literal', innerHTML: props.field.value ?? '' });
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
  data() {
    return { open: !this.field.data?.showOnClick };
  },
  render() {
    const field = this.field;
    const data = field.data || {};
    const value = this.modelValue && typeof this.modelValue === 'object' ? this.modelValue : {};
    const update = (key, input) => this.$emit('update:modelValue', {
      ...value,
      [key]: input,
      ...(data.showOnClick ? { _PasswordFieldVisible: '1' } : {}),
    });
    if (!this.open) {
      return h('div', { class: 'al-field al-field--wide' }, [
        h('button', { type: 'button', class: 'al-btn', onClick: () => { this.open = true; } }, data.showOnClickTitle || 'Change Password'),
      ]);
    }
    return h('div', { class: 'al-password-fields' }, (data.inputs || []).map((input) => h('div', { class: 'al-field' }, [
      h('label', { class: 'al-label', for: input.id }, input.title),
      h('div', { class: 'al-control' }, [h('input', {
        id: input.id,
        name: `${field.name}[${input.key}]`,
        type: 'password',
        class: 'al-input',
        autocomplete: input.key === '_CurrentPassword' ? 'current-password' : 'new-password',
        value: value[input.key] || '',
        'aria-invalid': this.invalid ? 'true' : null,
        disabled: field.disabled || field.readOnly,
        onInput: (event) => update(input.key, event.target.value),
      })]),
    ])));
  },
};
