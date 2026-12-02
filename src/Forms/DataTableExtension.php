<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Forms;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\GridField\GridField;

/**
 * GridFields of section and item forms (ModelAdmin, Security, nested
 * relations in records edited there) as data tables: renderer "data-table",
 * data from GridFieldData. Needs the form path in the SchemaBuilder context;
 * the pages editor keeps its inline relation editors.
 */
class DataTableExtension extends Extension
{
    protected function customFieldSchema(?array &$custom, FormField $field): void
    {
        if ($custom !== null || !$field instanceof GridField) {
            return;
        }
        $context = $this->getOwner()->getContext();
        if (empty($context['formPath'])) {
            return;
        }
        // Elemental's area is a GridField too, with its own editor.
        if (is_a($field, 'DNADesign\Elemental\Forms\ElementalAreaField')) {
            return;
        }
        $data = GridFieldData::singleton();
        $state = $context['gridState'][$field->getName()] ?? null;
        if (is_array($state)) {
            $data->applyState($field, $state);
        }
        $path = $context['formPath'] . '/' . ($context['formName'] ?? 'EditForm') . '/field/' . $field->getName();
        $custom = [
            'id' => $field->ID(),
            'name' => $field->getName(),
            'title' => $field->Title(),
            'component' => null,
            'schemaType' => 'Custom',
            'renderer' => 'data-table',
            // The table renders its own heading.
            'holder' => false,
            'hasData' => false,
            'readOnly' => $field->isReadonly(),
            'value' => null,
            'data' => $data->describe($field, $path) + [
                // Extra request parameters for the table's requests (report filters).
                'params' => $context['gridParams'] ?? [],
            ],
        ];
    }
}
