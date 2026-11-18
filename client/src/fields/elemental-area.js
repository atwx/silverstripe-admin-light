/*
 * Runtime field module for Elemental's ElementalAreaField: blocks as one
 * document. Blocks stay Elemental DataObjects; each block form is a nested
 * form that the page editor saves before the page.
 */
import { injectStyle } from 'admin-light';
import css from './ElementalArea.css?inline';
import ElementalArea from './ElementalArea.vue';

injectStyle('al-elemental-area', css);

export default ElementalArea;
