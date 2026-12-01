/*
 * Runtime field module for SearchableDropdownField / SearchableMultiDropdownField
 * (React's react-select in the classic admin).
 */
import { injectStyle } from 'admin-light';
import css from './SearchableDropdown.css?inline';
import SearchableDropdown from './SearchableDropdown.vue';

injectStyle('al-searchable-dropdown', css);

export default SearchableDropdown;
