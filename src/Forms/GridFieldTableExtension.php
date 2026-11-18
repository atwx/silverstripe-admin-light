<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Forms;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldDataColumns;

/**
 * Fallback for GridFields no other extension describes: a read-only table of
 * the GridField's data columns (cell HTML from GridFieldDataColumns, so
 * formatting callbacks keep working). Row actions are left out.
 *
 * The node gets `renderer: "grid-table"`; a module registered under another
 * renderer name in the "components" config can replace it. Extensions that
 * want a specific GridField rendered differently set their own `$custom`
 * (and renderer) before this one runs.
 */
class GridFieldTableExtension extends Extension
{
    /** Rows sent with the form; the rest is counted only. */
    private const MAX_ROWS = 100;

    protected function customFieldSchema(?array &$custom, FormField $field): void
    {
        if ($custom !== null || !$field instanceof GridField) {
            return;
        }
        $columns = $field->getConfig()->getComponentByType(GridFieldDataColumns::class);
        if (!$columns) {
            return;
        }
        $list = $field->getList();
        $names = array_keys($columns->getDisplayFields($field));
        $titles = [];
        foreach ($names as $name) {
            $titles[] = ['name' => $name, 'title' => (string) ($columns->getColumnMetadata($field, $name)['title'] ?? $name)];
        }
        $rows = [];
        foreach ($list->limit(self::MAX_ROWS) as $item) {
            if ($item->hasMethod('canView') && !$item->canView()) {
                continue;
            }
            $cells = [];
            foreach ($names as $name) {
                $cells[] = (string) $columns->getColumnContent($field, $item, $name);
            }
            $rows[] = [
                'id' => (int) $item->ID,
                'cells' => $cells,
                // Pages open in the light admin, anything else in the classic one.
                'pageId' => $item instanceof SiteTree ? (int) $item->ID : null,
                'editLink' => !$item instanceof SiteTree && $item->hasMethod('CMSEditLink') ? (string) $item->CMSEditLink() : null,
            ];
        }
        $custom = [
            'id' => $field->ID(),
            'title' => $field->Title(),
            'component' => null,
            'schemaType' => 'Custom',
            'renderer' => 'grid-table',
            'hasData' => false,
            'readOnly' => true,
            'value' => null,
            'data' => [
                'columns' => $titles,
                'rows' => $rows,
                'total' => $list->count(),
            ],
        ];
    }
}
