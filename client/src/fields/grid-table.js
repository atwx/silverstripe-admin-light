/*
 * Runtime field module: read-only table for GridFields without a specific
 * renderer (see GridFieldTableExtension).
 */
import { injectStyle } from 'admin-light';
import css from './GridTable.css?inline';
import GridTable from './GridTable.vue';

injectStyle('al-grid-table', css);

export default GridTable;
