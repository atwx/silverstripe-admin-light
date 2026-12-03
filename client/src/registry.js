import { defineAsyncComponent, markRaw } from 'vue';
import { boot, track } from './api.js';
import * as builtin from './fields/builtin.js';
import SudoMode from './fields/SudoMode.vue';
import HistoryViewerField from './fields/HistoryViewerField.vue';
import FileHistoryList from './fields/FileHistoryList.vue';
import UsedOnTable from './fields/UsedOnTable.vue';

/**
 * Field component lookup.
 *
 * 1. Runtime modules from the "components" config (the node's renderer set by
 *    a server extension, PHP field class incl. parent classes, then schema
 *    component name); loaded with import() the first time a form needs them.
 * 2. Built-in components for the simple fields.
 * 3. A placeholder; such fields are not submitted and keep their values.
 */
const loaded = new Map();

function runtime(url) {
  if (!loaded.has(url)) {
    loaded.set(url, markRaw(defineAsyncComponent({
      // Tracked like a request: the field renders only after its module loaded.
      loader: () => track(import(/* @vite-ignore */ url)).then((module) => module.default),
      errorComponent: builtin.LoadError,
      timeout: 15000,
    })));
  }
  return loaded.get(url);
}

const byClass = {
  'SilverStripe\\Forms\\TextareaField': builtin.TextareaInput,
  'SilverStripe\\Forms\\CheckboxSetField': builtin.CheckboxSetInput,
  'SilverStripe\\Forms\\OptionsetField': builtin.OptionsetInput,
  'SilverStripe\\Forms\\DropdownField': builtin.SelectInput,
  'SilverStripe\\Forms\\CheckboxField': builtin.CheckboxInput,
  'SilverStripe\\Forms\\ConfirmedPasswordField': builtin.ConfirmedPasswordInput,
  'SilverStripe\\CMS\\Forms\\SiteTreeURLSegmentField': builtin.URLSegmentInput,
  'SilverStripe\\Security\\PermissionCheckboxSetField': builtin.PermissionCheckboxes,
  'SilverStripe\\Forms\\LiteralField': builtin.LiteralBlock,
  'SilverStripe\\Forms\\HeaderField': builtin.HeaderBlock,
  'SilverStripe\\Forms\\LabelField': builtin.HeaderBlock,
  'SilverStripe\\Forms\\HTMLEditor\\HTMLEditorField': builtin.HtmlSourceInput,
};

const byComponent = {
  HtmlReadonlyField: builtin.ReadonlyValue,
  LiteralField: builtin.LiteralBlock,
  HeaderField: builtin.HeaderBlock,
  UsedOnTable,
};

const byType = {
  String: builtin.TextInput,
  Text: builtin.TextInput,
  Integer: builtin.TextInput,
  Decimal: builtin.TextInput,
  Date: builtin.TextInput,
  Datetime: builtin.TextInput,
  Time: builtin.TextInput,
  Boolean: builtin.CheckboxInput,
  SingleSelect: builtin.SelectInput,
  MultiSelect: builtin.CheckboxSetInput,
  HTML: builtin.HtmlSourceInput,
};

/**
 * @returns {{component: object, submit: boolean}|null} null: render nothing
 */
export function resolveField(field) {
  if (field.hidden) {
    return null;
  }
  // The sudo mode prompt is not part of the form data.
  if (field.component === 'SudoModePasswordField') {
    return { component: SudoMode, submit: false };
  }
  // The history of the record (also in readonly forms); no form data.
  if ((field.classes || []).includes('SilverStripe\\AssetAdmin\\Forms\\HistoryListField')) {
    return { component: FileHistoryList, submit: false };
  }
  if ((field.classes || []).includes('SilverStripe\\VersionedAdmin\\Forms\\HistoryViewerField')) {
    return { component: HistoryViewerField, submit: false };
  }
  for (const key of [field.renderer, ...(field.classes || []), field.component]) {
    if (key && boot.components?.[key]) {
      return { component: runtime(boot.components[key]), submit: field.hasData };
    }
  }
  if (field.readOnly && field.hasData) {
    return { component: builtin.ReadonlyValue, submit: false };
  }
  for (const cls of field.classes || []) {
    if (byClass[cls]) {
      return { component: byClass[cls], submit: field.hasData };
    }
  }
  if (byComponent[field.component]) {
    return { component: byComponent[field.component], submit: field.hasData };
  }
  // A React component without a light counterpart: do not guess.
  if (!field.component && byType[field.schemaType]) {
    return { component: byType[field.schemaType], submit: field.hasData };
  }
  return { component: builtin.Unsupported, submit: false };
}
