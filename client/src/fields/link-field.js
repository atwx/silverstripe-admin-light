/* Runtime field module for silverstripe/linkfield's LinkField (has_one links). */
import { injectStyle } from 'admin-light';
import css from './LinkField.css?inline';
import LinkField from './LinkField.vue';

injectStyle('al-link-field', css);

export default LinkField;
