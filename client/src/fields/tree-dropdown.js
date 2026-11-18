/*
 * Runtime field module for TreeDropdownField / TreeMultiselectField.
 * Loaded by the shell via import() when a form contains such a field;
 * registered in _config/config.yml like any third-party field module.
 */
import { injectStyle } from 'admin-light';
import css from './TreeDropdown.css?inline';
import TreeDropdown from './TreeDropdown.vue';

injectStyle('al-tree-dropdown', css);

export default TreeDropdown;
