/*
 * Runtime field module for HTMLEditorField: Tiptap (ProseMirror) instead of
 * TinyMCE. Loaded the first time a form contains an HTML editor field.
 */
import { injectStyle } from 'admin-light';
import css from './HtmlEditor.css?inline';
import HtmlEditor from './HtmlEditor.vue';

injectStyle('al-html-editor', css);

export default HtmlEditor;
