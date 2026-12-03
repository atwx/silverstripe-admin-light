import { computed, provide, reactive, ref } from 'vue';
import { resolveField } from './registry.js';

function walk(nodes, visit) {
  (nodes || []).forEach((node) => {
    if (node.kind === 'tabset') {
      node.tabs.forEach((tab) => walk(tab.children, visit));
    } else if (node.children) {
      walk(node.children, visit);
    } else if (node.kind === 'field') {
      visit(node);
    }
  });
}

/**
 * State of one server form (page or block): field schema, values, errors,
 * dirty tracking and the list of fields the client submits.
 * Call provideFormState() in the component that renders <FieldNodes>.
 */
export function useFormState() {
  const fields = ref([]);
  const values = reactive({});
  const errors = reactive({});
  const initial = ref('{}');
  const generalError = ref('');

  /** Field names the client renders and submits. */
  const submitted = computed(() => {
    const names = [];
    walk(fields.value, (node) => {
      if (node.name && resolveField(node)?.submit) {
        names.push(node.name);
      }
    });
    return names;
  });

  function pick(names = submitted.value) {
    const result = {};
    names.forEach((name) => { result[name] = values[name] ?? null; });
    return result;
  }

  const dirty = computed(() => JSON.stringify(pick()) !== initial.value);

  /** Apply a server response with "fields" (and "errors" after a failed save). */
  function apply(data) {
    fields.value = data.fields || [];
    Object.keys(values).forEach((key) => delete values[key]);
    Object.keys(errors).forEach((key) => delete errors[key]);
    walk(fields.value, (node) => {
      if (node.name) {
        values[node.name] = node.value ?? null;
      }
    });
    (data.errors || []).forEach((message) => {
      if (message.field) {
        errors[message.field] = message;
      }
    });
    const general = (data.errors || []).filter((message) => !message.field).map((message) => message.value);
    // "Validation Error" is the classic admin's wording (its Behat features look for it).
    // Wording of the classic admin ("Validation Error" toast, form message).
    generalError.value = data.errors?.length
      ? ['Validation Error.', 'There are validation errors on this page, please fix them before saving or publishing.', ...general].join(' ')
      : '';
    // After a failed save the form stays dirty.
    initial.value = data.errors?.length ? '' : JSON.stringify(pick());
  }

  /**
   * Take over select values that were changed without an event (autofill,
   * scripts setting "select.value"), so what is shown is what gets saved.
   */
  function syncFromDom(root) {
    // Selects of nested forms (blocks inside the page form) belong to those.
    const owner = root?.closest('.al-block') || null;
    root?.querySelectorAll('select[name]:not([multiple])').forEach((el) => {
      if ((el.closest('.al-block') || null) === owner && el.name in values && el.value !== String(values[el.name] ?? '')) {
        values[el.name] = el.value;
      }
    });
  }

  /** Values to POST: submitted fields plus the field list. */
  function payload(extra = {}, root = null) {
    syncFromDom(root);
    return { ...pick(), _fields: submitted.value, ...extra };
  }

  return { fields, values, errors, generalError, submitted, dirty, apply, payload, pick };
}

/** Make a form state available to <FieldNodes>/<FieldHolder> below. */
export function provideFormState(state, activeTabs = reactive({}), rootTabsInRow = null) {
  provide('form', { values: state.values, errors: state.errors });
  provide('activeTabs', activeTabs);
  // Set by the page editor when its tab row shows the root tabs; nested forms (blocks) reset it.
  provide('rootTabsInRow', rootTabsInRow);
  provide('openToggles', reactive({}));
}

/**
 * Nested forms (blocks) register with the page editor, so "Save" and
 * "Publish" save them first and the dirty check covers them.
 */
export function createSubforms() {
  const list = reactive(new Set());
  return {
    register(subform) {
      list.add(subform);
      return () => list.delete(subform);
    },
    get dirty() {
      return [...list].some((subform) => subform.dirty);
    },
    /** @returns {Promise<boolean>} false if a nested form has errors */
    async saveAll() {
      for (const subform of [...list]) {
        if (subform.dirty && !(await subform.save())) {
          return false;
        }
      }
      return true;
    },
  };
}
