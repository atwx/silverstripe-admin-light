<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Forms;

use Atwx\AdminLight\Control\AdminLight;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\HasManyList;
use SilverStripe\ORM\ManyManyList;

/**
 * GridFields on small relations, edited inline instead of with GridField:
 *
 * - has_many: a repeater; every item with its own fields (item getCMSFields),
 *   sortable when the item has a "Sort"/"SortOrder" field.
 * - many_many: an ordered selection of existing records, sorted by a
 *   "SortOrder"/"Sort" extra field when there is one.
 *
 * Applied to SchemaBuilder (describe) and AdminLight (save after write).
 */
class RelationFieldsExtension extends Extension
{
    private const SORT_FIELDS = ['Sort', 'SortOrder'];

    /** Relations with more records are left to the classic admin. */
    private const MAX_OPTIONS = 500;

    /**
     * SchemaBuilder hook.
     */
    protected function customFieldSchema(?array &$custom, FormField $field): void
    {
        // Another extension (e.g. Elemental's area) already described it.
        if ($custom !== null || !$field instanceof GridField || $field->isReadonly()) {
            return;
        }
        // Section and item forms show GridFields as data tables (DataTableExtension).
        if (!empty($this->getOwner()->getContext()['formPath'])) {
            return;
        }
        $list = $field->getList();
        if ($list instanceof HasManyList) {
            $custom = $this->hasManySchema($field, $list);
        } elseif ($list instanceof ManyManyList) {
            $custom = $this->manyManySchema($field, $list);
        }
    }

    /**
     * AdminLight hook: apply submitted relation values after the record was written.
     *
     * @param list<string> $editable
     */
    protected function afterSubmitForm(Form $form, DataObject $record, array $editable, HTTPRequest $request): void
    {
        foreach ($form->Fields()->dataFields() as $name => $field) {
            if (!$field instanceof GridField || !in_array($name, $editable, true) || !$record->hasMethod($name)) {
                continue;
            }
            $list = $record->$name();
            $value = $request->postVar($name);
            if ($list instanceof HasManyList) {
                $this->saveHasMany($list, is_array($value) ? $value : []);
            } elseif ($list instanceof ManyManyList) {
                $this->saveManyMany($list, is_array($value) ? $value : []);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function hasManySchema(GridField $field, HasManyList $list): array
    {
        $class = $list->dataClass();
        $sort = $this->sortField(DataObject::getSchema()->databaseFields($class));
        $items = [];
        $sorted = $sort ? $list->sort($sort) : $list;
        foreach ($sorted->limit(self::MAX_OPTIONS) as $item) {
            $items[] = [
                'id' => (int) $item->ID,
                'title' => (string) $item->getTitle(),
                'values' => $this->itemValues($item, $list->getForeignKey(), $sort),
            ];
        }
        $blank = $class::create();
        $image = $this->imageRelation($class);
        $layout = $this->listLayout($field, $image);
        $thumbs = [];
        if ($layout === 'grid' && $image) {
            foreach ($sorted->limit(self::MAX_OPTIONS) as $item) {
                $file = $item->$image();
                if ($file instanceof Image && $file->exists()) {
                    $thumbs[(int) $item->ID] = (string) (($file->getIsImage() ? $file->FitMax(320, 240) : null) ?: $file)->getURL();
                }
            }
        }
        return [
            'id' => $field->ID(),
            'title' => $field->Title(),
            'component' => null,
            'schemaType' => 'Custom',
            'hasData' => true,
            'value' => array_map(fn (array $item): array => ['ID' => $item['id']] + $item['values'], $items),
            'data' => [
                'relation' => 'has_many',
                'itemName' => $blank->i18n_singular_name(),
                'sortable' => (bool) $sort,
                // "grid": tiles with the items' images (galleries), "list": rows.
                'layout' => $layout,
                'thumbs' => $thumbs,
                'titles' => array_column($items, 'title', 'id'),
                // One field schema for all items; values differ per item.
                'fields' => $this->builder()->build($this->itemFields($blank, $list->getForeignKey(), $sort)),
            ],
        ];
    }

    /**
     * The has_one image of an item class (the first one), for the grid layout.
     */
    private function imageRelation(string $class): ?string
    {
        foreach ((array) Config::inst()->get($class, 'has_one') as $name => $target) {
            $target = is_array($target) ? ($target['class'] ?? null) : $target;
            if (is_string($target) && is_a($target, Image::class, true)) {
                return (string) $name;
            }
        }
        return null;
    }

    /**
     * The layout of a has_many list: the owner's admin_light_list config
     * ({relation: grid|list}), else tiles when the items have an image.
     */
    private function listLayout(GridField $field, ?string $image): string
    {
        $record = $field->getForm()?->getRecord();
        $configured = $record ? (array) $record->config()->get('admin_light_list') : [];
        $layout = $configured[$field->getName()] ?? null;
        if ($layout === 'grid' || $layout === 'list') {
            return $layout === 'grid' && !$image ? 'list' : $layout;
        }
        return $image ? 'grid' : 'list';
    }

    /**
     * @return array<string, mixed>
     */
    private function manyManySchema(GridField $field, ManyManyList $list): array
    {
        $class = $list->dataClass();
        $sort = $this->sortField($list->getExtraFields());
        $options = [];
        foreach ($class::get()->limit(self::MAX_OPTIONS) as $item) {
            $options[] = ['id' => (int) $item->ID, 'title' => (string) $item->getTitle()];
        }
        $selected = array_map('intval', ($sort ? $list->sort($sort) : $list)->column('ID'));
        return [
            'id' => $field->ID(),
            'title' => $field->Title(),
            'component' => null,
            'schemaType' => 'Custom',
            'hasData' => true,
            'value' => $selected,
            'data' => [
                'relation' => 'many_many',
                'sortable' => (bool) $sort,
                'options' => $options,
            ],
        ];
    }

    /**
     * @param array<string|int, mixed> $rows submitted items: [{ID?, field => value}, ...]
     */
    private function saveHasMany(HasManyList $list, array $rows): void
    {
        $class = $list->dataClass();
        $sort = $this->sortField(DataObject::getSchema()->databaseFields($class));
        $existing = [];
        foreach ($list as $item) {
            $existing[(int) $item->ID] = $item;
        }
        $keep = [];
        $result = ValidationResult::create();
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['ID'] ?? 0);
            $item = $existing[$id] ?? $class::create();
            if ($item->isInDB() ? !$item->canEdit() : !$item->canCreate()) {
                continue;
            }
            $fields = $this->itemFields($item, $list->getForeignKey(), $sort);
            $form = Form::create(null, 'Item', $fields, \SilverStripe\Forms\FieldList::create());
            $form->loadDataFrom($item);
            $names = array_values(array_intersect(array_keys($row), array_keys($fields->dataFields())));
            $form->loadDataFrom($row, Form::MERGE_CLEAR_MISSING | Form::MERGE_AS_SUBMITTED_VALUE, $names);
            $itemResult = $form->validate();
            if (!$itemResult->isValid()) {
                foreach ($itemResult->getMessages() as $message) {
                    $result->addError(sprintf('%s %d: %s', $item->i18n_singular_name(), $index + 1, $message['message']));
                }
                continue;
            }
            $form->saveInto($item, $names);
            if ($sort) {
                $item->$sort = $index + 1;
            }
            $item->write();
            if (!$id) {
                $list->add($item);
            }
            $keep[] = (int) $item->ID;
        }
        foreach ($existing as $id => $item) {
            if (!in_array($id, $keep, true) && $item->canDelete()) {
                $item->delete();
            }
        }
        if (!$result->isValid()) {
            throw ValidationException::create($result);
        }
    }

    /**
     * @param array<string|int, mixed> $ids ordered IDs
     */
    private function saveManyMany(ManyManyList $list, array $ids): void
    {
        $sort = $this->sortField($list->getExtraFields());
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        foreach (array_diff(array_map('intval', $list->column('ID')), $ids) as $id) {
            $list->removeByID($id);
        }
        foreach ($ids as $index => $id) {
            $list->add($id, $sort ? [$sort => $index + 1] : []);
        }
    }

    private function itemFields(DataObject $item, string $foreignKey, ?string $sort): \SilverStripe\Forms\FieldList
    {
        $fields = $item->getCMSFields();
        $fields->removeByName(array_filter([$foreignKey, preg_replace('/ID$/', '', $foreignKey), $sort]));
        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function itemValues(DataObject $item, string $foreignKey, ?string $sort): array
    {
        $fields = $this->itemFields($item, $foreignKey, $sort);
        $form = Form::create(null, 'Item', $fields, \SilverStripe\Forms\FieldList::create());
        $form->loadDataFrom($item);
        $values = [];
        foreach ($fields->dataFields() as $name => $field) {
            $values[$name] = $field->getSchemaState()['value'] ?? null;
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $fields field name => spec
     */
    private function sortField(array $fields): ?string
    {
        foreach (self::SORT_FIELDS as $name) {
            if (isset($fields[$name])) {
                return $name;
            }
        }
        return null;
    }

    private function builder(): SchemaBuilder
    {
        return SchemaBuilder::create(AdminLight::config()->get('show_if') ?: []);
    }
}
