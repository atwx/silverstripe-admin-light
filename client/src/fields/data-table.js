/*
 * Runtime field module: data table for GridFields of section and record forms
 * (see DataTableExtension / GridFieldData).
 */
import { injectStyle } from 'admin-light';
import css from './DataTable.css?inline';
import DataTable from './DataTable.vue';

injectStyle('al-data-table', css);

// Renders its own heading; no field holder/label around it.
DataTable.holder = false;

export default DataTable;
