<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Forms;

use Atwx\SiteTreeLight\Index\SiteTreeIndex;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\ToggleCompositeField;
use SilverStripe\Forms\ConfirmedPasswordField;
use SilverStripe\Forms\PasswordField;
use SilverStripe\Security\PermissionCheckboxSetField;
use DOMDocument;
use DOMXPath;
use SilverStripe\Forms\FieldGroup;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Forms\ListboxField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TreeDropdownField;
use SilverStripe\Forms\TreeMultiselectField;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use Throwable;

/**
 * Turns a FieldList into the nested JSON the client renders.
 *
 * Builds on the field schema Silverstripe already provides for its React
 * forms (getSchemaData/getSchemaState), but walks the structure itself so a
 * single field without a client component degrades to a placeholder instead
 * of failing the whole form.
 *
 * Node kinds: tabset (tabs), tab (children), group (children), field.
 */
class SchemaBuilder
{
    use Extensible;
    use Injectable;

    /**
     * @param array<string, array<string, string|list<string>>> $showIf
     */
    public function __construct(private readonly array $showIf = [])
    {
    }

    /**
     * Where the form lives, for extensions that need it: "formPath" (light path
     * of the form, e.g. "security/users" or an item path), "formName"
     * ("EditForm"/"ItemEditForm"), "gridState" (client state per GridField name).
     * Without a formPath (the pages editor), relation GridFields are edited inline.
     *
     * @var array<string, mixed>
     */
    private array $context = [];

    /**
     * @param array<string, mixed> $context
     */
    public function setContext(array $context): static
    {
        $this->context = $context;
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function build(FieldList $fields): array
    {
        $nodes = [];
        foreach ($fields as $field) {
            if ($node = $this->node($field)) {
                $nodes[] = $node;
            }
        }
        return $nodes;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function node(FormField $field): ?array
    {
        // The classic preview switcher (archived records); the light admin has its own preview.
        if ($field->getName() === 'SilverStripeNavigator') {
            return null;
        }
        if ($field instanceof TabSet) {
            $tabs = [];
            foreach ($field->getChildren() as $tab) {
                $node = $this->node($tab);
                if ($node && ($node['kind'] !== 'tab' || $node['children'])) {
                    $tabs[] = $node;
                }
            }
            return $tabs ? ['kind' => 'tabset', 'name' => $field->getName(), 'tabs' => $tabs] : null;
        }
        if ($field instanceof Tab) {
            return [
                'kind' => 'tab',
                'name' => $field->getName(),
                // "Root_Main" like the classic tab panels (Behat steps look for them).
                'id' => $field->ID(),
                'title' => $field->Title(),
                'extraClass' => $field->extraClass() ?: null,
                'children' => $this->build($field->getChildren()),
            ];
        }
        if ($field instanceof CompositeField && !$this->isDataComposite($field)) {
            $children = $this->build($field->getChildren());
            if (!$children) {
                return null;
            }
            if ($field instanceof ToggleCompositeField) {
                // Collapsible section ("Metadata" of pages).
                return [
                    'kind' => 'toggle',
                    'name' => $field->getName(),
                    'id' => $field->ID(),
                    'title' => $field->Title() ?: $field->getName(),
                    'startClosed' => (bool) $field->getStartClosed(),
                    'children' => $children,
                ];
            }
            return [
                'kind' => 'group',
                'name' => $field->getName(),
                'holderId' => $field->HolderID(),
                'class' => get_class($field),
                'title' => $field->Title() ?: null,
                'horizontal' => $field instanceof FieldGroup,
                'extraClass' => $field->extraClass(),
                'children' => $children,
            ];
        }
        return $this->field($field);
    }

    /**
     * Composite fields that hold a value of their own are rendered as one field.
     */
    private function isDataComposite(CompositeField $field): bool
    {
        return $field->hasData() && $field->getName() && !$field->getChildren()->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function field(FormField $field): array
    {
        $node = [
            'kind' => 'field',
            'name' => $field->getName(),
            'class' => get_class($field),
            'classes' => array_values(array_merge([get_class($field)], class_parents($field))),
            'hidden' => $field instanceof HiddenField,
            'hasData' => $field->hasData(),
            // Also for fields that extensions describe (the React schema has it too).
            'holderId' => $field->HolderID(),
        ];
        if (isset($this->showIf[$field->getName()])) {
            $node['showIf'] = array_map(fn ($values): array => array_map('strval', (array) $values), $this->showIf[$field->getName()]);
        }
        // Extensions can describe a field completely and skip its (React) schema.
        $custom = null;
        $this->extend('customFieldSchema', $custom, $field);
        if (is_array($custom)) {
            return $custom + $node;
        }
        try {
            $schema = $field->getSchemaData();
            $state = $field->getSchemaState();
        } catch (Throwable $e) {
            // The field needs a context the light admin does not provide.
            return $node + ['component' => null, 'schemaType' => null, 'title' => $field->Title(), 'error' => $e->getMessage()];
        }
        unset($schema['name'], $schema['children']);
        $node += $schema;
        $node['value'] = $state['value'] ?? null;
        // Select fields send their options with the state.
        if (array_key_exists('source', $state)) {
            $node['source'] = $state['source'];
        }
        $node['message'] = $state['message'] ?? null;
        $node['stateData'] = $state['data'] ?? [];
        $node['required'] = !empty($schema['validation']['required']);

        // Password + confirmation (and current password): its inputs, posted as
        // Name[_Password], Name[_ConfirmPassword], … ("showOnClick": behind a button).
        if ($field instanceof ConfirmedPasswordField) {
            $inputs = [];
            foreach ($field->getChildren() as $child) {
                if ($child instanceof PasswordField && preg_match('/\[(_\w+)\]$/', $child->getName(), $m)) {
                    $inputs[] = ['key' => $m[1], 'title' => (string) $child->Title(), 'id' => $child->ID()];
                }
            }
            $node['hasData'] = true;
            $node['holder'] = false;
            $node['value'] = null;
            $node['data'] = [
                'inputs' => $inputs,
                'showOnClick' => (bool) (fn () => $this->showOnClick)->call($field),
                'showOnClickTitle' => $field->getShowOnClickTitle() ?: _t(ConfirmedPasswordField::class . '.SHOWONCLICKTITLE', 'Change Password'),
            ];
            // Live strength feedback through the field's own "strength" endpoint.
            $minStrength = (int) (fn () => $this->getMinPasswordStrengthForEvaluation())->call($field);
            if ($minStrength !== -1 && $field->getForm()) {
                $node['data']['minStrength'] = $minStrength;
                $node['data']['strengthUrl'] = Controller::join_links(Director::baseURL(), $field->Link('strength'));
            }
        }
        // Permission checkboxes: categories, inherited (disabled) codes and help
        // come from the field's own HTML, so all its rules stay in one place.
        if ($field instanceof PermissionCheckboxSetField) {
            $node['hasData'] = true;
            $node['data'] = ['categories' => $this->permissionCategories((string) $field->Field())];
            $value = [];
            foreach ($node['data']['categories'] as $category) {
                foreach ($category['items'] as $item) {
                    if ($item['checked'] && !$item['disabled']) {
                        $value[$item['code']] = $item['code'];
                    }
                }
            }
            $node['value'] = $value ?: null;
        }
        // URL segment: shown as the page URL, edited behind "Edit".
        if (is_a($field, 'SilverStripe\\CMS\\Forms\\SiteTreeURLSegmentField')) {
            $node['data'] = array_merge($node['data'] ?? [], [
                'prefix' => (string) $field->getURLPrefix(),
                'suffix' => (string) $field->getURLSuffix(),
                'help' => (string) $field->getHelpText(),
                // Segment of a page that was never named ("new-page"): follows the title.
                'defaultUrl' => (string) $field->getDefaultURL(),
            ]);
        }
        // ListboxField uses the combobox of the searchable dropdowns: same value
        // format ({value, label} items) and inline options.
        if ($field instanceof ListboxField) {
            $node['options'] = array_map(fn (array $o): array => ['value' => $o['value'], 'label' => $o['title'], 'disabled' => $o['disabled'] ?? false], $state['source'] ?? []);
            $node['value'] = array_map(fn (array $o): array => ['value' => $o['Value'], 'label' => $o['Title']], (array) ($state['value'] ?? []));
            $node['lazyLoad'] = false;
        }
        if ($field instanceof TreeDropdownField) {
            $node['data'] = array_merge($node['data'] ?? [], $this->treeData($field));
        }
        // ArchiveAdmin's content type dropdown opens the archive of the chosen
        // model (<archive link>/<Model-Class>): the light path of that link.
        if ($url = $field->getAttribute('data-others-archive-url')) {
            $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
            $node['navigateOnChange'] = preg_replace('#^(.*/)?admin/#', '', $path . '/');
        }
        // Extensions add data for their field types (see Elemental support).
        $this->extend('updateFieldSchema', $node, $field);
        return $node;
    }

    /**
     * @return list<array{title: string, items: list<array<string, mixed>>}>
     */
    private function permissionCategories(string $html): array
    {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        $xpath = new DOMXPath($doc);
        $categories = [];
        foreach ($xpath->query('//ul/li') as $li) {
            $heading = $xpath->query('./h5', $li)->item(0);
            if ($heading) {
                $categories[] = ['title' => trim($heading->textContent), 'items' => []];
                continue;
            }
            $input = $xpath->query('./input[@type="checkbox"]', $li)->item(0);
            $label = $xpath->query('./label', $li)->item(0);
            if (!$input || !$label || !$categories) {
                continue;
            }
            $note = $xpath->query('./small', $label)->item(0);
            $noteText = $note ? trim($note->textContent) : '';
            $categories[array_key_last($categories)]['items'][] = [
                'code' => $input->getAttribute('value'),
                'id' => $input->getAttribute('id'),
                'title' => trim(substr(trim($label->textContent), 0, strlen(trim($label->textContent)) - strlen($noteText))),
                'note' => trim($noteText, ' ()'),
                'help' => $label->getAttribute('title'),
                'checked' => $input->hasAttribute('checked'),
                'disabled' => $input->hasAttribute('disabled'),
            ];
        }
        return array_values(array_filter($categories, fn (array $c): bool => (bool) $c['items']));
    }

    /**
     * Data for tree dropdowns: page trees use the tree API of the light admin,
     * other sources (groups, folders) get their options inline.
     *
     * @return array<string, mixed>
     */
    private function treeData(TreeDropdownField $field): array
    {
        $source = $field->getSourceObject();
        $multiple = $field instanceof TreeMultiselectField;
        if (is_a($source, SiteTree::class, true) && $field->getKeyField() === 'ID') {
            $index = SiteTreeIndex::forCurrentState(SiteTree::class);
            $ids = $multiple ? array_map('intval', (array) $field->getItems()->column('ID')) : [(int) $field->dataValue()];
            $selected = [];
            foreach (array_filter($ids) as $id) {
                if ($index->has($id)) {
                    $path = array_map(fn (int $p): string => $index->title($p), $index->path($id));
                    $selected[] = ['id' => $id, 'title' => $index->title($id), 'path' => $path];
                }
            }
            return ['source' => 'sitetree', 'multiple' => $multiple, 'selected' => $selected];
        }
        $options = [];
        foreach ($source::get()->limit(500) as $item) {
            $options[] = ['id' => $item->{$field->getKeyField()}, 'title' => (string) $item->{$field->getTitleField()}];
        }
        $value = $multiple ? array_values((array) $field->getItems()->column('ID')) : $field->dataValue();
        return ['source' => 'options', 'multiple' => $multiple, 'options' => $options, 'selectedIds' => $value];
    }
}
