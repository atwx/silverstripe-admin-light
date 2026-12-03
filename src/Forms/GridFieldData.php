<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Forms;

use SilverStripe\Forms\GridField\GridFieldPrintButton;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridField_ActionMenuItem;
use SilverStripe\Forms\GridField\GridField_ActionMenuLink;
use SilverStripe\Forms\GridField\GridField_DataManipulator;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\Forms\GridField\GridFieldImportButton;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\GridField\GridFieldDetailForm;
use SilverStripe\Forms\GridField\GridFieldEditButton;
use SilverStripe\Forms\GridField\GridFieldViewButton;
use SilverStripe\Forms\GridField\GridFieldFilterHeader;
use SilverStripe\Forms\GridField\GridFieldPaginator;
use SilverStripe\Forms\GridField\GridFieldSortableHeader;
use SilverStripe\Forms\GridField\GridState_Data;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\RelationList;
use SilverStripe\Model\List\SS_List;
use SilverStripe\Model\ModelData;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Forms\GridField\FormAction\StateStore;
use Throwable;

/**
 * Describes a GridField as a data table for the light admin, using the
 * GridField's own components: data columns (cell HTML), filter header (search
 * form and query), sortable header, paginator, detail form (row links, "add"),
 * and action menu items (row actions such as unlink/delete/archive).
 *
 * The client keeps a small state ({filter, sort, dir, page}) and sends it back;
 * it is applied to the GridState, so the components do the actual work.
 *
 * Row actions are executed like the classic admin does it: the action's
 * "name" carries a StateID whose action and arguments live in the GridField's
 * StateStore (see GridField::gridFieldAlterAction()).
 */
class GridFieldData
{
    use Injectable;

    /**
     * @param array{filter?: array<string, mixed>, sort?: ?string, dir?: ?string, page?: int} $state
     */
    public function applyState(GridField $gridField, array $state): void
    {
        $gridState = $gridField->getState();
        if ($this->filterHeader($gridField)) {
            $columns = [];
            foreach ((array) ($state['filter'] ?? []) as $name => $value) {
                if ($value === '' || $value === null || $value === []) {
                    continue;
                }
                $columns[preg_replace('/^Search__/', '', (string) $name)] = $value;
            }
            $gridState->GridFieldFilterHeader->Columns = $columns;
        }
        $sortable = $gridField->getConfig()->getComponentByType(GridFieldSortableHeader::class);
        $sort = (string) ($state['sort'] ?? '');
        if ($sortable && $sort !== '' && in_array($sort, $this->sortableColumns($gridField), true)) {
            $gridState->GridFieldSortableHeader->SortColumn = $sort;
            $gridState->GridFieldSortableHeader->SortDirection = ($state['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        }
        if (isset($state['page'])) {
            $gridState->GridFieldPaginator->currentPage = max(1, (int) $state['page']);
        }
    }

    /**
     * @param string $path Light path of the GridField: <form path>/<form name>/field/<name>
     * @return array<string, mixed>
     */
    public function describe(GridField $gridField, string $path): array
    {
        $config = $gridField->getConfig();
        // Lets the components augment the columns; GridFieldDataColumns picks its
        // status flag column (Title/Name) here.
        $gridField->getColumns();
        $columns = $config->getComponentByType(GridFieldDataColumns::class);
        $names = $columns ? array_keys($columns->getDisplayFields($gridField)) : [];
        $sortable = $this->sortableColumns($gridField);
        $state = $gridField->getState();

        $list = $gridField->getList();
        foreach ($gridField->getComponents() as $component) {
            if ($component instanceof GridField_DataManipulator && !$component instanceof GridFieldPaginator) {
                $list = $component->getManipulatedData($gridField, $list);
            }
        }
        $total = $list->count();
        $paginator = $config->getComponentByType(GridFieldPaginator::class);
        $perPage = 0;
        $page = 1;
        if ($paginator) {
            $perPage = (int) $paginator->getItemsPerPage();
            $page = max(1, (int) $state->GridFieldPaginator->currentPage);
            if ($perPage && ($page - 1) * $perPage >= $total) {
                $page = max(1, (int) ceil($total / $perPage));
                $state->GridFieldPaginator->currentPage = $page;
            }
            $list = $paginator->getManipulatedData($gridField, $list);
        }

        $detail = $config->getComponentByType(GridFieldDetailForm::class);
        $rows = [];
        foreach ($list as $record) {
            if ($record->hasMethod('canView') && !$record->canView()) {
                continue;
            }
            $cells = [];
            foreach ($names as $name) {
                $cells[] = $this->thumbnail($record, $name) ?? (string) $columns->getColumnContent($gridField, $record, $name);
            }
            $id = $record->ID ?? null;
            $rows[] = [
                'id' => $id,
                'cells' => $cells,
                'link' => $detail && $id ? $path . '/item/' . $id : null,
                // "View" where the record cannot be edited here (e.g. archived records).
                'openLabel' => $config->getComponentByType(GridFieldEditButton::class) && (!$record->hasMethod('canEdit') || $record->canEdit())
                    ? _t('SilverStripe\\Forms\\GridField\\GridFieldEditButton.EDIT', 'Edit')
                    : _t('SilverStripe\\Forms\\GridField\\GridFieldViewButton.VIEW', 'View'),
                'actions' => $this->rowActions($gridField, $record, $detail && $id ? $path . '/item/' . $id : null),
            ];
        }

        return [
            'id' => $gridField->ID(),
            'name' => $gridField->getName(),
            'title' => $gridField->Title(),
            'path' => $path,
            'columns' => array_map(fn (string $name): array => [
                'name' => $name,
                'title' => (string) ($columns->getColumnMetadata($gridField, $name)['title'] ?? $name),
                'sortable' => in_array($name, $sortable, true),
            ], $names),
            'sort' => [
                'column' => $state->GridFieldSortableHeader->SortColumn ?: null,
                'dir' => $state->GridFieldSortableHeader->SortDirection ?: 'asc',
            ],
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'add' => $detail ? $this->addButton($gridField, $path) : null,
            'linkExisting' => $this->linkExisting($gridField),
            // CSV import of ModelAdmin (its ImportForm, see AdminLight::apiImport()).
            'import' => ($button = $gridField->getConfig()->getComponentByType(GridFieldImportButton::class)) && $button->getImportForm()
                ? ['title' => _t('SilverStripe\\Admin\\ModelAdmin.IMPORT_CSV', 'Import CSV')]
                : null,
            'search' => $this->search($gridField),
            // CSV export and print view (AdminLight::apiGridExport()).
            'export' => $gridField->getConfig()->getComponentByType(GridFieldExportButton::class)
                ? _t('SilverStripe\\Forms\\GridField\\GridField.CSVEXPORT', 'Export to CSV')
                : null,
            'print' => $gridField->getConfig()->getComponentByType(GridFieldPrintButton::class)
                ? _t('SilverStripe\\Forms\\GridField\\GridField.Print', 'Print')
                : null,
            'readOnly' => $gridField->isReadonly(),
            // Drag and drop sorting (GridFieldOrderableRows), while no column sort is active.
            'orderable' => $this->orderable($gridField),
        ];
    }

    private const ORDERABLE_ROWS = 'Symbiote\\GridFieldExtensions\\GridFieldOrderableRows';

    /**
     * Whether the rows can be sorted by drag and drop (symbiote's GridFieldOrderableRows).
     */
    public function orderable(GridField $gridField): bool
    {
        if (!class_exists(self::ORDERABLE_ROWS) || $gridField->isReadonly()) {
            return false;
        }
        $component = $gridField->getConfig()->getComponentByType(self::ORDERABLE_ROWS);
        return $component
            && $component->getImmediateUpdate()
            && !$gridField->getState()->GridFieldSortableHeader->SortColumn
            && singleton($gridField->getModelClass())->canEdit();
    }

    /**
     * New order of the rows of the current page, saved like GridFieldOrderableRows'
     * own reorder request does (its sort field, pages before kept in place).
     *
     * @param list<int> $ids
     */
    public function reorder(GridField $gridField, array $ids): bool
    {
        if (!$this->orderable($gridField) || !$ids) {
            return false;
        }
        $component = $gridField->getConfig()->getComponentByType(self::ORDERABLE_ROWS);
        $ids = array_values(array_map('intval', $ids));
        // executeReorder() is protected; it is what handleReorder() runs.
        return (bool) (function (GridField $grid, array $sortedIDs) {
            return $this->executeReorder($grid, $sortedIDs);
        })->call($component, $gridField, $ids);
    }

    /**
     * The page (1-based) of the filtered and sorted list that holds a record.
     */
    public function pageOf(GridField $gridField, int $id): ?int
    {
        $paginator = $gridField->getConfig()->getComponentByType(GridFieldPaginator::class);
        $perPage = $paginator ? (int) $paginator->getItemsPerPage() : 0;
        if (!$perPage) {
            return null;
        }
        $list = $gridField->getList();
        foreach ($gridField->getComponents() as $component) {
            if ($component instanceof GridField_DataManipulator && !$component instanceof GridFieldPaginator) {
                $list = $component->getManipulatedData($gridField, $list);
            }
        }
        $index = array_search($id, array_map('intval', $list->column('ID')), true);
        return $index === false ? null : intdiv($index, $perPage) + 1;
    }

    /**
     * Executes a row action by its StateID name ("action_gridFieldAlterAction?StateID=…").
     *
     * @return bool false if the action is unknown (expired state)
     */
    public function runAction(GridField $gridField, string $name, array $data = []): bool
    {
        if (!preg_match('/^action_gridFieldAlterAction\?StateID=(.+)$/', $name, $matches)) {
            return false;
        }
        /** @var StateStore $store */
        $store = Injector::inst()->create(StateStore::class . '.' . $gridField->getName());
        $stateChange = $store->load($matches[1]);
        if (!is_array($stateChange) || empty($stateChange['actionName'])) {
            return false;
        }
        $gridField->handleAlterAction($stateChange['actionName'], $stateChange['args'] ?? [], $data);
        return true;
    }

    /**
     * Records that can be linked to the relation (GridFieldAddExistingAutocompleter's
     * own search): list of {value: ID, label}.
     *
     * @return list<array{value: int, label: string}>
     */
    public function searchLinkable(GridField $gridField, string $term): array
    {
        $component = $gridField->getConfig()->getComponentByType(GridFieldAddExistingAutocompleter::class);
        if (!$component || $gridField->isReadonly() || trim($term) === '') {
            return [];
        }
        $response = $component->doSearch($gridField, new HTTPRequest('GET', '', ['gridfield_relationsearch' => $term]));
        $results = json_decode((string) $response->getBody(), true) ?: [];
        return array_map(fn (array $r): array => ['value' => (int) $r['id'], 'label' => (string) $r['label']], $results);
    }

    /**
     * Adds an existing record to the relation, the way the autocompleter does
     * (its data manipulator picks the ID up from the GridState).
     */
    public function link(GridField $gridField, int $id): bool
    {
        $component = $gridField->getConfig()->getComponentByType(GridFieldAddExistingAutocompleter::class);
        if (!$component || $gridField->isReadonly() || !$id) {
            return false;
        }
        $gridField->State->GridFieldAddRelation = $id;
        $component->getManipulatedData($gridField, $gridField->getList());
        return true;
    }

    /**
     * Columns the sortable header can sort by (same rules as its template).
     *
     * @return list<string>
     */
    public function sortableColumns(GridField $gridField): array
    {
        $sortable = $gridField->getConfig()->getComponentByType(GridFieldSortableHeader::class);
        $columns = $gridField->getConfig()->getComponentByType(GridFieldDataColumns::class);
        $list = $gridField->getList();
        if (!$sortable || !$columns || !$list instanceof SS_List || !$list->hasMethod('canSortBy')) {
            return [];
        }
        $mapping = $sortable->getFieldSorting();
        $result = [];
        foreach (array_keys($columns->getDisplayFields($gridField)) as $name) {
            $sortField = $mapping[$name] ?? $name;
            if ($sortField === $name && $list->canSortBy($name)) {
                $result[] = $name;
            }
        }
        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowActions(GridField $gridField, ModelData $record, ?string $link): array
    {
        $actions = [];
        foreach ($gridField->getComponents() as $component) {
            if (!$component instanceof GridField_ActionMenuItem) {
                continue;
            }
            try {
                $group = $component->getGroup($gridField, $record, 'Actions');
                if ($group === null) {
                    continue;
                }
                $title = (string) $component->getTitle($gridField, $record, 'Actions');
                $extra = (array) ($component->getExtraData($gridField, $record, 'Actions') ?? []);
            } catch (Throwable $e) {
                continue;
            }
            // View opens the record form like Edit (its readonly version).
            if ($component instanceof GridFieldEditButton || $component instanceof GridFieldViewButton) {
                if ($link) {
                    $actions[] = ['type' => 'edit', 'title' => $title, 'link' => $link, 'group' => $group];
                }
            } elseif ($component instanceof GridField_ActionMenuLink) {
                $actions[] = ['type' => 'url', 'title' => $title, 'url' => (string) $component->getUrl($gridField, $record, 'Actions'), 'group' => $group];
            } elseif (isset($extra['name']) && str_starts_with((string) $extra['name'], 'action_gridFieldAlterAction')) {
                $actions[] = [
                    'type' => 'action',
                    'title' => $title,
                    'name' => (string) $extra['name'],
                    'classes' => (string) ($extra['classNames'] ?? ''),
                    'group' => $group,
                ];
            }
        }
        return $actions;
    }

    /**
     * @return array{placeholder: string, title: string}|null
     */
    private function linkExisting(GridField $gridField): ?array
    {
        $component = $gridField->getConfig()->getComponentByType(GridFieldAddExistingAutocompleter::class);
        if (!$component || $gridField->isReadonly()) {
            return null;
        }
        return [
            'placeholder' => (string) $component->getPlaceholderText($gridField->getModelClass()),
            'title' => _t('SilverStripe\\Forms\\GridField\\GridField.LinkExisting', 'Link Existing'),
        ];
    }

    /**
     * @return array{title: string, link: string}|null
     */
    private function addButton(GridField $gridField, string $path): ?array
    {
        $button = $gridField->getConfig()->getComponentByType(GridFieldAddNewButton::class);
        if (!$button || $gridField->isReadonly()) {
            return null;
        }
        $singleton = DataObject::singleton($gridField->getModelClass());
        $context = [];
        if ($gridField->getList() instanceof RelationList && ($parent = $gridField->getForm()?->getRecord()) instanceof DataObject) {
            $context['Parent'] = $parent;
        }
        if (!$singleton->canCreate(null, $context)) {
            return null;
        }
        // The button name is set while rendering its fragment.
        $button->getHTMLFragments($gridField);
        $title = (fn () => $this->buttonName)->call($button);
        return ['title' => (string) $title, 'link' => $path . '/item/new'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function search(GridField $gridField): ?array
    {
        $header = $this->filterHeader($gridField);
        if (!$header || !$header->canFilterAnyColumns($gridField)) {
            return null;
        }
        $form = $header->getSearchForm($gridField);
        if (!$form) {
            return null;
        }
        $schema = $form->getSchemaData();
        $filters = [];
        foreach ((array) $gridField->getState()->GridFieldFilterHeader->Columns->toArray() as $name => $value) {
            $filters['Search__' . $name] = $value;
        }
        $form->loadDataFrom($filters);
        return [
            'generalField' => 'Search__' . $form->getSearchField(),
            'placeholder' => (string) ($schema['placeholder'] ?? ''),
            'filters' => $filters,
            'fields' => SchemaBuilder::create()->build($form->Fields()),
        ];
    }

    private function filterHeader(GridField $gridField): ?GridFieldFilterHeader
    {
        return $gridField->getConfig()->getComponentByType(GridFieldFilterHeader::class);
    }

    /**
     * "Image.CMSThumbnail" columns: CMSThumbnail crops to a square (Fill), which
     * cuts logos and landscape images. A thumbnail that keeps the whole image
     * instead (vector images as they are).
     */
    private function thumbnail(object $record, string $column): ?string
    {
        if (!preg_match('/^(.+)\.(CMSThumbnail|StripThumbnail)$/', $column, $m) || !method_exists($record, 'relObject')) {
            return null;
        }
        try {
            $image = $record->relObject($m[1]);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$image instanceof \SilverStripe\Assets\Image || !$image->exists()) {
            return null;
        }
        $thumb = $image->getIsImage() ? ($image->FitMax(192, 96) ?: $image) : $image;
        return sprintf(
            '<img src="%s" alt="%s" loading="lazy">',
            htmlspecialchars((string) $thumb->getURL(), ENT_QUOTES),
            htmlspecialchars((string) $image->Title, ENT_QUOTES)
        );
    }
}
