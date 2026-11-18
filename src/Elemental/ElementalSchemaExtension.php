<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Elemental;

use DNADesign\Elemental\Forms\ElementalAreaField;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FormField;

/**
 * Describes ElementalAreaField for the light admin: the client loads the
 * blocks itself (api/area), so the heavy React schema is skipped and the
 * field is not submitted with the page.
 */
class ElementalSchemaExtension extends Extension
{
    protected function customFieldSchema(?array &$custom, FormField $field): void
    {
        if (!$field instanceof ElementalAreaField) {
            return;
        }
        $area = $field->getArea();
        $custom = [
            'id' => $field->ID(),
            'title' => $field->Title(),
            'component' => null,
            'schemaType' => 'Custom',
            'hasData' => false,
            'readOnly' => $field->isReadonly(),
            'data' => [
                'areaId' => (int) $area->ID,
                'types' => ElementalApiExtension::typeList(array_keys($field->getTypes())),
            ],
        ];
    }
}
