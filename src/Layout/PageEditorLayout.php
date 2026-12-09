<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Layout;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\ToggleCompositeField;

/**
 * Where the page editor puts the tabs and actions Silverstripe defines.
 *
 * Silverstripe describes a page with two forms (getCMSFields() and
 * getSettingsFields(), each with its own tabs) plus the history. The classic
 * admin shows them in two rows: Content/Settings/History above the form's own
 * tabs. A layout profile maps them onto one row instead: every entry names a
 * Silverstripe tab by form and tab name, may rename it and may move it into the
 * row's "More" menu. Fields can be moved into a tab of their own before the form
 * is built (they keep their names, so saving is unaffected).
 *
 * Tabs a profile does not name are appended (in the row or the menu, see
 * "unknown"), so tabs added by modules or Silverstripe updates never vanish.
 * The "classic" profile (structure: classic) keeps the classic two rows; the
 * Behat tests use it to tell "works differently" from "broken".
 *
 * Profile keys:
 *   structure: tabs | classic
 *   tabs:      key => {form: content|settings|history, tab: <tab name>, title, menu: bool}
 *              (null removes an entry of an inherited profile)
 *   moves:     form => {<field name> => {tab, title, unwrap: bool}}
 *   unknown:   tabs | menu
 *   actions:   {main: [names], menu: [names], hidden: [names]}
 *   extends:   another profile whose settings this one starts from
 */
class PageEditorLayout
{
    use Configurable;
    use Injectable;

    /**
     * The active profile (a key of $profiles).
     */
    private static string $profile = 'default';

    /**
     * @var array<string, array<string, mixed>>
     */
    private static array $profiles = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $resolved = null;

    /**
     * Tabs that replace a collapsible section (ToggleCompositeField), per form.
     *
     * @var array<string, array<string, bool>>
     */
    private array $toggleTabs = [];

    /**
     * The settings of the active profile, with its "extends" chain applied.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        if ($this->resolved === null) {
            $this->resolved = $this->resolve((string) static::config()->get('profile'), []);
        }
        return $this->resolved;
    }

    /**
     * True when the page editor keeps the classic two rows of tabs.
     */
    public function isClassic(): bool
    {
        return ($this->settings()['structure'] ?? 'tabs') === 'classic';
    }

    /**
     * Moves the profile's fields into their tabs ("moves" of this form).
     */
    public function applyMoves(FieldList $fields, string $form): void
    {
        if ($this->isClassic()) {
            return;
        }
        foreach ((array) ($this->settings()['moves'][$form] ?? []) as $name => $move) {
            if (!is_array($move) || empty($move['tab'])) {
                continue;
            }
            $field = $this->findField($fields, (string) $name);
            if (!$field) {
                continue;
            }
            $tabPath = 'Root.' . $move['tab'];
            // A move within its own tab only puts the field last (e.g. the blocks
            // under the page's other fields); the tab keeps its title.
            $ownTab = $fields->findTab($tabPath);
            $sameTab = $ownTab && $this->findField($ownTab->getChildren(), (string) $name) === $field;
            $fields->removeByName((string) $name);
            if ($field instanceof ToggleCompositeField) {
                $this->toggleTabs[$form][(string) $move['tab']] = true;
            }
            $moved = !empty($move['unwrap']) && $field instanceof CompositeField
                ? $field->getChildren()->toArray()
                : [$field];
            $fields->addFieldsToTab($tabPath, $moved);
            $tab = $fields->findTab($tabPath);
            if (!$tab || $sameTab) {
                continue;
            }
            if (!empty($move['title'])) {
                $tab->setTitle($this->translate('MOVE_' . $move['tab'], (string) $move['title']));
            } elseif ($field->Title() && $tab->Title() === $move['tab']) {
                // A new tab is titled after the field it holds ("Metadata").
                $tab->setTitle((string) $field->Title());
            }
        }
    }

    /**
     * The tabs of the page editor's row.
     *
     * @param array<string, list<array{name: string, title: string}>> $formTabs root tabs per form ("content", "settings")
     * @return list<array{key: string, title: string, sourceTitle: ?string, form: string, tab: ?string, menu: bool, extraClass?: ?string}>
     */
    public function tabs(array $formTabs, bool $history): array
    {
        $settings = $this->settings();
        $result = [];
        $used = [];
        foreach ((array) ($settings['tabs'] ?? []) as $key => $def) {
            if (!is_array($def) || empty($def['form'])) {
                continue;
            }
            $form = (string) $def['form'];
            $title = isset($def['title']) ? $this->translate('TAB_' . $key, (string) $def['title']) : null;
            if ($form === 'history') {
                if ($history) {
                    $result[] = ['key' => (string) $key, 'title' => $title ?? 'History', 'sourceTitle' => 'History', 'form' => 'history', 'tab' => null, 'menu' => !empty($def['menu'])];
                }
                continue;
            }
            foreach ($formTabs[$form] ?? [] as $tab) {
                if ($tab['name'] === ($def['tab'] ?? null)) {
                    $result[] = [
                        'key' => (string) $key,
                        'title' => $title ?? $tab['title'],
                        'sourceTitle' => $tab['title'],
                        'form' => $form,
                        'tab' => $tab['name'],
                        // "Root_Main": the tab panel's ID, as in the classic forms.
                        'id' => $tab['id'] ?? null,
                        'menu' => !empty($def['menu']),
                        // The class of the classic toggle header it replaces (Behat steps click it).
                        'extraClass' => !empty($this->toggleTabs[$form][$tab['name']]) ? 'ui-accordion-header' : null,
                    ];
                    $used[$form . '.' . $tab['name']] = true;
                    break;
                }
            }
        }
        $unknownInMenu = ($settings['unknown'] ?? 'tabs') === 'menu';
        foreach ($formTabs as $form => $tabs) {
            foreach ($tabs as $tab) {
                if (empty($used[$form . '.' . $tab['name']])) {
                    $result[] = [
                        'key' => $form . '-' . $tab['name'],
                        'title' => $tab['title'],
                        'sourceTitle' => $tab['title'],
                        'form' => $form,
                        'tab' => $tab['name'],
                        'id' => $tab['id'] ?? null,
                        'menu' => $unknownInMenu,
                    ];
                }
            }
        }
        return $result;
    }

    /**
     * The root tabs of a field list that have fields.
     *
     * @return list<array{name: string, title: string, id: string}>
     */
    public function rootTabs(FieldList $fields): array
    {
        $root = $fields->first();
        if (!$root instanceof TabSet) {
            return [];
        }
        $tabs = [];
        foreach ($root->getChildren() as $tab) {
            if ($tab instanceof Tab && $tab->Fields()->count()) {
                $tabs[] = ['name' => $tab->getName(), 'title' => (string) $tab->Title(), 'id' => $tab->ID()];
            }
        }
        return $tabs;
    }

    /**
     * Applies the profile's action placement to the editor's actions. "main"
     * takes an action out of its menu, "menu" puts it into "More options",
     * "hidden" removes it.
     *
     * @param list<array<string, mixed>> $actions as returned by AdminLight::formActions()
     * @return list<array<string, mixed>>
     */
    public function placeActions(array $actions): array
    {
        if ($this->isClassic()) {
            return $actions;
        }
        $placement = (array) ($this->settings()['actions'] ?? []);
        $in = fn (string $kind, string $name): bool => in_array($name, (array) ($placement[$kind] ?? []), true);
        $result = [];
        foreach ($actions as $action) {
            $name = (string) $action['name'];
            if ($in('hidden', $name)) {
                continue;
            }
            if ($in('main', $name)) {
                $action['group'] = null;
            } elseif ($in('menu', $name)) {
                $action['group'] = $action['group'] ?: 'More options';
            }
            $result[] = $action;
        }
        return $result;
    }

    /**
     * @param list<string> $seen
     * @return array<string, mixed>
     */
    private function resolve(string $name, array $seen): array
    {
        $profiles = (array) static::config()->get('profiles');
        $profile = (array) ($profiles[$name] ?? []);
        if (!empty($profile['extends']) && !in_array($profile['extends'], $seen, true)) {
            $base = $this->resolve((string) $profile['extends'], [...$seen, $name]);
            unset($profile['extends']);
            $profile = $this->merge($base, $profile);
        }
        return $profile;
    }

    /**
     * Merges maps recursively; lists and scalars of $over replace those of $base.
     *
     * @param array<mixed> $base
     * @param array<mixed> $over
     * @return array<mixed>
     */
    private function merge(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            if (is_array($value) && !array_is_list($value) && is_array($base[$key] ?? null) && !array_is_list($base[$key])) {
                $base[$key] = $this->merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    private function findField(iterable $fields, string $name): ?FormField
    {
        foreach ($fields as $field) {
            if ($field->getName() === $name) {
                return $field;
            }
            if ($field instanceof CompositeField) {
                $found = $this->findField($field->getChildren(), $name);
                if ($found) {
                    return $found;
                }
            }
        }
        return null;
    }

    private function translate(string $key, string $default): string
    {
        return _t(self::class . '.' . preg_replace('/[^A-Za-z0-9_]/', '_', $key), $default);
    }
}
