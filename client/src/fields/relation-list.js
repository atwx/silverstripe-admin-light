/*
 * Runtime field module for GridFields on small relations (see
 * RelationFieldsExtension): has_many as an inline list of items,
 * many_many as an ordered selection. Other GridFields show a placeholder.
 */
import { injectStyle } from 'admin-light';
import css from './RelationList.css?inline';
import RelationList from './RelationList.vue';

injectStyle('al-relation-list', css);

export default RelationList;
