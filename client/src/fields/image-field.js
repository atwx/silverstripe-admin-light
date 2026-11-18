/* Runtime field module for single-image UploadFields: choose or upload an image. */
import { injectStyle } from 'admin-light';
import css from './ImageField.css?inline';
import ImageField from './ImageField.vue';

injectStyle('al-image-field', css);

export default ImageField;
