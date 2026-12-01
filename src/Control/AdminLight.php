<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Control;

use Atwx\AdminLight\Forms\SchemaBuilder;
use SilverStripe\Admin\AdminRootController;
use SilverStripe\Admin\CMSMenu;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Admin\SingleRecordAdmin;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\ListboxField;
use Atwx\SiteTreeLight\Admin\IndexNodeBuilder;
use Atwx\SiteTreeLight\Index\SiteTreeIndex;
use SilverStripe\CMS\Controllers\CMSMain;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Forms\Schema\FormSchema;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;
use SilverStripe\i18n\i18n;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\Versioned\Versioned;
use TractorCow\Fluent\Model\Locale;
use TractorCow\Fluent\State\FluentState;

/**
 * Admin shell: a Vue client (client/dist) talking to a small JSON API. Forms come
 * from getCMSFields()/getSettingsFields() or a LeftAndMain's getEditForm() as
 * schema; validation and saving stay on the server.
 *
 * With take_over_admin it serves /admin: the sections listed in light_sections
 * (and the JSON API) are handled here, every other request goes to the classic
 * admin (AdminRootController) unchanged, so sections without a light version
 * keep working.
 */
class AdminLight extends Controller
{
    private static string $url_segment = 'light';

    /**
     * Serve /admin instead of /light. Also needs the Director rule
     * 'admin' => AdminLight (see _config/takeover.yml).
     */
    private static bool $take_over_admin = false;

    /**
     * Sections the light admin renders, by url_segment of their LeftAndMain:
     * "pages" (tree and page editor) or "form" (the controller's getEditForm()
     * for one record, e.g. SingleRecordAdmin). Other menu items link to the
     * classic admin.
     *
     * @var array<string, string|null>
     */
    private static array $light_sections = [
        'pages' => 'pages',
        'settings' => 'form',
        'myprofile' => 'form',
    ];

    private static string $required_permission = 'CMS_ACCESS_CMSMain';

    /**
     * Field components loaded at runtime: PHP field class or schema component
     * name => module resource of an ES module (default export: Vue component).
     *
     * @var array<string, string>
     */
    private static array $components = [];

    /**
     * Shared ES modules for the import map: specifier => module resource.
     *
     * @var array<string, string>
     */
    private static array $import_map = [
        'vue' => 'atwx/silverstripe-admin-light:client/dist/vendor/vue.esm-browser.prod.js',
        'wunderbaum' => 'atwx/silverstripe-admin-light:client/dist/vendor/wunderbaum.esm.min.js',
        'admin-light' => 'atwx/silverstripe-admin-light:client/dist/admin-light.js',
    ];

    /**
     * Show a field only while another field has one of the given values
     * (what entwine scripts do in the classic admin):
     * field name => [other field name => value|list of values]
     *
     * @var array<string, array<string, string|list<string>>>
     */
    private static array $show_if = [
        'ParentID' => ['ParentType' => 'subpage'],
        'ViewerGroups' => ['CanViewType' => 'OnlyTheseUsers'],
        'ViewerMembers' => ['CanViewType' => 'OnlyTheseMembers'],
        'EditorGroups' => ['CanEditType' => 'OnlyTheseUsers'],
        'EditorMembers' => ['CanEditType' => 'OnlyTheseMembers'],
        'CreateTopLevelGroups' => ['CanCreateTopLevelType' => 'OnlyTheseUsers'],
        'CreateTopLevelMembers' => ['CanCreateTopLevelType' => 'OnlyTheseMembers'],
    ];

    private static array $allowed_actions = [
        'index',
        'apiTree',
        'apiRecord',
        'apiSection',
    ];

    private static array $url_handlers = [
        'api/tree' => 'apiTree',
        'api/record/$ID!' => 'apiRecord',
        'api/section/$Segment!' => 'apiSection',
        '$Section//$Action/$Sub/$ID' => 'index',
    ];

    public function handleRequest(HTTPRequest $request): HTTPResponse
    {
        if (static::config()->get('take_over_admin') && !$this->isLightRequest($request)) {
            return Injector::inst()->create(AdminRootController::class)->handleRequest($request);
        }
        return parent::handleRequest($request);
    }

    /**
     * The JSON API, and page loads of light sections: /admin, /admin/pages,
     * /admin/pages/edit/show/1, /admin/settings. Form submissions, schema and
     * GridField requests of the classic admin go to the classic admin.
     */
    protected function isLightRequest(HTTPRequest $request): bool
    {
        $path = trim((string) $request->remaining(), '/');
        if ($path === 'api' || str_starts_with($path, 'api/')) {
            return true;
        }
        if (!$request->isGET() || $request->isAjax() || $request->getHeader('X-Pjax')) {
            return false;
        }
        if ($path === '') {
            return true;
        }
        $parts = explode('/', $path);
        $kind = static::config()->get('light_sections')[$parts[0]] ?? null;
        return match ($kind) {
            'pages' => count($parts) === 1 || (bool) preg_match('#^pages/edit/show/\d+$#', $path),
            'form' => count($parts) === 1,
            default => false,
        };
    }

    protected function init(): void
    {
        parent::init();
        if (!Permission::check(static::config()->get('required_permission'))) {
            Security::permissionFailure($this);
            return;
        }
        Versioned::set_stage(Versioned::DRAFT);
        $this->applyLocale();
        // Interface language follows the member like in the classic admin, not the
        // content locale (Fluent's middleware sets i18n to the content locale).
        $member = Security::getCurrentUser();
        if (!empty($member?->Locale)) {
            i18n::set_locale($member->Locale);
        }
    }

    /**
     * Language of the admin UI for <html lang> (the CMS locale of the member).
     */
    public function ContentLocale(): string
    {
        return i18n::convert_rfc1766(i18n::get_locale());
    }

    public function Link($action = null): string
    {
        $segment = static::config()->get('take_over_admin') ? 'admin' : static::config()->get('url_segment');
        return Controller::join_links(Director::baseURL(), $segment, $action);
    }

    /**
     * The shell page; the client handles the section routes itself.
     */
    public function index(HTTPRequest $request): HTTPResponse|string|\SilverStripe\ORM\FieldType\DBHTMLText
    {
        $menu = $this->menu();
        if (!$request->param('Section')) {
            // Like the classic admin: /admin opens the first section.
            $first = array_values(array_filter($menu, fn (array $item): bool => $item['kind'] !== 'external'))[0] ?? null;
            if ($first) {
                return $this->redirect($first['link']);
            }
        }
        $boot = [
            'menu' => $menu,
            'takeover' => (bool) static::config()->get('take_over_admin'),
            'logout' => SecurityToken::inst()->addToUrl(Controller::join_links(Director::baseURL(), Security::logout_url())),
            'base' => $this->Link(),
            'api' => $this->Link('api'),
            'classicAdmin' => $this->classicLink(),
            'securityID' => SecurityToken::inst()->getValue(),
            'siteTitle' => SiteConfig::current_site_config()->Title,
            'member' => Security::getCurrentUser()?->getName(),
            'locales' => $this->locales(),
            'locale' => $this->currentLocale(),
            'components' => $this->resourceMap(static::config()->get('components')),
        ];
        $importMap = ['imports' => $this->resourceMap(static::config()->get('import_map'))];
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
        return $this->customise(ArrayData::create([
            'SiteTitle' => $boot['siteTitle'],
            'ImportMap' => DBField::create_field('HTMLFragment', json_encode($importMap, $flags)),
            'Boot' => DBField::create_field('HTMLFragment', json_encode($boot, $flags)),
            'Stylesheet' => ModuleResourceLoader::resourceURL('atwx/silverstripe-admin-light:client/dist/admin-light.css'),
        ]))->renderWith(static::class);
    }

    /**
     * Tree nodes from the sitetree-light index: ?ParentID=, ?CurrentID= or ?IDs=1,2
     */
    public function apiTree(HTTPRequest $request): HTTPResponse
    {
        $builder = $this->nodeBuilder($request);
        if ($ids = (string) $request->getVar('IDs')) {
            $nodes = $builder->nodes(array_values(array_filter(array_map('intval', explode(',', $ids)))));
        } elseif ($request->getVar('CurrentID') !== null) {
            $nodes = $builder->treeTo((int) $request->getVar('CurrentID'));
        } else {
            $nodes = $builder->children((int) $request->getVar('ParentID'));
        }
        return $this->json(['nodes' => $nodes, 'types' => $builder->types()]);
    }

    /**
     * GET: record info and form schema (?form=content|settings).
     * POST: _action=save|publish|unpublish with the field values the client
     * renders (_fields[]); other fields keep their stored values.
     */
    public function apiRecord(HTTPRequest $request): HTTPResponse
    {
        $record = SiteTree::get()->byID((int) $request->param('ID'));
        if (!$record || !$record->canView()) {
            return $this->json(['error' => 'Page not found'], 404);
        }
        $which = $request->requestVar('form') === 'settings' ? 'settings' : 'content';
        if (!$request->isPOST()) {
            return $this->json($this->payload($record, $this->buildForm($record, $which), $which));
        }

        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }
        $action = (string) $request->postVar('_action');
        if (!$record->canEdit()) {
            return $this->json(['error' => 'No permission to edit this page'], 403);
        }
        if ($action === 'publish' && !$record->canPublish()) {
            return $this->json(['error' => 'No permission to publish this page'], 403);
        }

        $form = $this->buildForm($record, $which);
        $result = $this->submitForm($request, $form, $record, function (Form $form, array &$editable): void {
            // ParentType is no database field; "root" means no parent.
            if (in_array('ParentType', $editable, true) && $form->Fields()->dataFieldByName('ParentType')?->dataValue() === 'root') {
                $form->Fields()->dataFieldByName('ParentID')?->setValue(0);
                $editable[] = 'ParentID';
            }
        }, function (SiteTree $record) use ($action): void {
            if ($action === 'publish') {
                $record->publishRecursive();
            } elseif ($action === 'unpublish' && $record->canUnpublish()) {
                $record->doUnpublish();
            }
        });
        if (!$result->isValid()) {
            // Keep the submitted values in the returned form.
            return $this->json(['errors' => FormSchema::singleton()->getErrors($result)] + $this->payload($record, $form, $which), 422);
        }

        $record = SiteTree::get()->byID($record->ID);
        $message = match ($action) {
            'publish' => _t(self::class . '.PUBLISHED', 'Published'),
            'unpublish' => _t(self::class . '.UNPUBLISHED', 'Unpublished'),
            default => _t(self::class . '.SAVED', 'Saved'),
        };
        return $this->json(['message' => $message] + $this->payload($record, $this->buildForm($record, $which), $which));
    }

    /**
     * A "form" section: the LeftAndMain's own edit form (one record, e.g. site
     * settings). GET returns schema and actions; POST runs one of the form's
     * actions (_action) on the controller, as a classic form submission would.
     */
    public function apiSection(HTTPRequest $request): HTTPResponse
    {
        $segment = (string) $request->param('Segment');
        if ((static::config()->get('light_sections')[$segment] ?? null) !== 'form') {
            return $this->json(['error' => 'Unknown section'], 404);
        }
        $controller = $this->sectionController($segment, $request);
        if (!$controller || !$controller->canView()) {
            return $this->json(['error' => 'No access to this section'], 403);
        }
        $form = $controller->getEditForm();
        if (!$form instanceof Form) {
            return $this->json(['error' => 'This section has no form'], 404);
        }
        if (!$request->isPOST()) {
            return $this->json($this->sectionPayload($controller, $form));
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }

        $action = (string) $request->postVar('_action');
        $actions = array_filter($this->formActions($form), fn (array $a): bool => $a['name'] === $action);
        if (!$actions || !$controller->hasMethod($action)) {
            return $this->json(['error' => 'Unknown action'], 400);
        }

        // Fields the client renders get the submitted values, all others keep the
        // record's values (the form was loaded from the record).
        $submitted = array_filter((array) $request->postVar('_fields'), 'is_string');
        $editable = [];
        foreach ($form->Fields()->dataFields() as $name => $field) {
            if (in_array($name, $submitted, true) && !$field->isReadonly() && !$field->isDisabled()) {
                $editable[] = $name;
            }
        }
        $form->loadDataFrom($this->submittedData($request, $form), Form::MERGE_CLEAR_MISSING | Form::MERGE_AS_SUBMITTED_VALUE, $editable);
        $result = $form->validate();
        if (!$result->isValid()) {
            return $this->json(['errors' => FormSchema::singleton()->getErrors($result)] + $this->sectionPayload($controller, $form), 422);
        }

        $data = $form->getData();
        try {
            $response = $controller->$action($data, $form);
        } catch (ValidationException $e) {
            return $this->json(['errors' => FormSchema::singleton()->getErrors($e->getResult())] + $this->sectionPayload($controller, $form), 422);
        }
        if ($response instanceof HTTPResponse && $response->getStatusCode() >= 400) {
            return $this->json(['error' => $response->getStatusDescription() ?: 'Action failed'], $response->getStatusCode());
        }
        $message = $response instanceof HTTPResponse ? rawurldecode((string) $response->getHeader('X-Status')) : '';

        // Fresh form: the record (and permissions) may have changed.
        $controller = $this->sectionController($segment, $request);
        return $this->json(['message' => $message ?: _t(self::class . '.SAVED', 'Saved')] + $this->sectionPayload($controller, $controller->getEditForm()));
    }

    protected function sectionController(string $segment, HTTPRequest $request): ?LeftAndMain
    {
        foreach (AdminRootController::rules() as $pattern => $class) {
            if (strtok($pattern, '/') === $segment) {
                /** @var LeftAndMain $controller */
                $controller = Injector::inst()->create($class);
                $controller->setRequest($request);
                // The response negotiator renders the edit form only for this header.
                $request->addHeader('X-Pjax', 'CurrentForm');
                return $controller;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function sectionPayload(LeftAndMain $controller, Form $form): array
    {
        $record = $form->getRecord();
        return [
            'section' => [
                'title' => $controller->SectionTitle() ?: $controller->getTitle(),
                'recordTitle' => $record?->getTitle(),
                'classicLink' => Controller::join_links(Director::baseURL(), $controller->Link()),
            ],
            'actions' => $this->formActions($form),
            'fields' => $this->schema($form),
        ];
    }

    /**
     * Buttons of a form (FormActions, also inside composite fields such as the
     * "more options" group), without the unsaved-changes indicator.
     *
     * @return list<array{name: string, title: string, primary: bool, disabled: bool}>
     */
    protected function formActions(Form $form): array
    {
        $actions = [];
        foreach ($form->Actions()->flattenFields() as $field) {
            if (!$field instanceof FormAction || $field->isReadonly()) {
                continue;
            }
            $actions[] = [
                'name' => (string) $field->actionName(),
                'title' => (string) $field->Title(),
                'primary' => str_contains((string) $field->extraClass(), 'btn-primary'),
                'disabled' => (bool) $field->isDisabled(),
            ];
        }
        return $actions;
    }

    /**
     * The classic admin's menu, with the kind of each section: "pages" and
     * "form" are rendered here, "external" items link to the classic admin.
     *
     * @return list<array{code: string, title: string, link: string, icon: ?string, kind: string, segment: ?string}>
     */
    protected function menu(): array
    {
        $sections = static::config()->get('light_sections');
        $items = [];
        foreach (CMSMenu::get_viewable_menu_items() as $code => $item) {
            $segment = $item->controller ? Config::forClass($item->controller)->get('url_segment') : null;
            $kind = $segment && isset($sections[$segment]) ? $sections[$segment] : 'external';
            if ($kind === 'form' && !is_a($item->controller, SingleRecordAdmin::class, true)) {
                $kind = 'external';
            }
            $classic = Controller::join_links(Director::baseURL(), $item->url);
            $items[] = [
                'code' => (string) $code,
                'title' => (string) $item->title,
                'link' => $kind === 'external' ? $classic : $this->Link($segment),
                'icon' => $item->iconClass ?: null,
                'kind' => $kind,
                'segment' => $segment,
            ];
        }
        return $items;
    }

    protected function buildForm(SiteTree $record, string $which): Form
    {
        $fields = $which === 'settings' ? $record->getSettingsFields() : $record->getCMSFields();
        if ($which !== 'settings') {
            $this->moveMetadataToTab($fields);
        }
        $form = $this->dataForm($record, $fields, 'EditForm');
        $this->extend('updateEditForm', $form, $record, $which);
        return $form;
    }

    /**
     * SiteTree puts the meta fields into a collapsed "Metadata" group at the end of
     * the main tab. Give them a tab of their own (after the main tab) instead.
     */
    protected function moveMetadataToTab(FieldList $fields): void
    {
        $group = $fields->fieldByName('Root.Main.Metadata');
        $root = $fields->fieldByName('Root');
        if (!$group instanceof CompositeField || !$root instanceof TabSet) {
            return;
        }
        $fields->removeByName('Metadata');
        $tab = Tab::create('Metadata', $group->Title());
        $root->insertAfter('Main', $tab);
        foreach ($group->getChildren() as $child) {
            $tab->push($child);
        }
    }

    /**
     * A form for any record, loaded with its data; readonly without edit permission.
     * The form name prefixes the field IDs, so give every form on a screen its own.
     */
    public function dataForm(DataObject $record, FieldList $fields, string $name): Form
    {
        $form = Form::create($this, $name, $fields, FieldList::create());
        $form->setValidator($record->getCMSCompositeValidator());
        $form->loadDataFrom($record);
        if (!$record->canEdit()) {
            $form->makeReadonly();
        }
        return $form;
    }

    /**
     * The POST data in the format the form fields expect. The combobox posts
     * {value, label} items; ListboxField only takes plain values (or "Value" keys).
     *
     * @return array<string, mixed>
     */
    private function submittedData(HTTPRequest $request, Form $form): array
    {
        $data = $request->postVars();
        foreach ($form->Fields()->dataFields() as $name => $field) {
            if ($field instanceof ListboxField && isset($data[$name]) && is_array($data[$name])) {
                $data[$name] = array_values(array_filter(
                    array_map(fn ($item) => is_array($item) ? ($item['value'] ?? null) : $item, $data[$name]),
                    fn ($value) => $value !== null && $value !== ''
                ));
            }
        }
        return $data;
    }

    /**
     * Save the fields the client submitted (_fields[]) into a record.
     * Fields the client does not render keep their stored values.
     *
     * @param callable(Form, array<int, string>&): void|null $prepare runs before validation
     * @param callable(DataObject): void|null $afterWrite runs after write, e.g. publish
     */
    public function submitForm(HTTPRequest $request, Form $form, DataObject $record, ?callable $prepare = null, ?callable $afterWrite = null): ValidationResult
    {
        $submitted = array_filter((array) $request->postVar('_fields'), 'is_string');
        $editable = [];
        foreach ($form->Fields()->dataFields() as $name => $field) {
            if (in_array($name, $submitted, true) && !$field->isReadonly() && !$field->isDisabled()) {
                $editable[] = $name;
            }
        }
        $form->loadDataFrom($this->submittedData($request, $form), Form::MERGE_CLEAR_MISSING | Form::MERGE_AS_SUBMITTED_VALUE, $editable);
        if ($prepare) {
            $prepare($form, $editable);
        }
        $this->extend('beforeSubmitForm', $form, $record, $editable, $request);

        $result = $form->validate();
        if (!$result->isValid()) {
            return $result;
        }
        try {
            $form->saveInto($record, $editable);
            $record->write();
            $this->extend('afterSubmitForm', $form, $record, $editable, $request);
            if ($afterWrite) {
                $afterWrite($record);
            }
        } catch (ValidationException $e) {
            return $e->getResult();
        }
        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function schema(Form $form): array
    {
        return SchemaBuilder::create(static::config()->get('show_if') ?: [])->build($form->Fields());
    }

    /**
     * Root-relative link into the classic Pages admin (CMSMain::Link() is relative
     * to the base URL). The client adds the current locale (?l=).
     */
    public function classicLink(?string $action = null): string
    {
        return Controller::join_links(Director::baseURL(), CMSMain::singleton()->Link($action));
    }

    public function checkToken(HTTPRequest $request): bool
    {
        return SecurityToken::inst()->checkRequest($request);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(SiteTree $record, Form $form, string $which): array
    {
        $index = SiteTreeIndex::forCurrentState(SiteTree::class);
        $id = (int) $record->ID;
        $flags = $index->has($id) ? $index->statusFlags($id, $record->i18n_singular_name()) : [];
        $published = $record->hasMethod('isPublishedInLocale') ? $record->isPublishedInLocale() : $record->isPublished();
        $nodes = $this->nodeBuilder($this->getRequest())->nodes([$id]);
        return [
            'record' => [
                'id' => $id,
                'title' => $record->Title,
                'type' => $record->i18n_singular_name(),
                'className' => $record->ClassName,
                'path' => $index->has($id) ? array_map(fn (int $p): array => ['id' => $p, 'title' => $index->title($p)], $index->path($id)) : [],
                'link' => $record->Link(),
                // Draft of the current locale, like the classic admin's preview.
                'previewLink' => Controller::join_links($record->PreviewLink(), '?stage=Stage&CMSPreview=1'),
                'classicLink' => $this->classicLink('edit/show/' . $id),
                'flags' => array_map(fn (string $key, array $f): array => ['key' => $key] + $f, array_keys($flags), $flags),
                'canEdit' => (bool) $record->canEdit(),
                'canPublish' => (bool) $record->canPublish(),
                'canUnpublish' => $published && $record->canUnpublish(),
                'isPublished' => (bool) $published,
            ],
            'form' => $which,
            'fields' => $this->schema($form),
            'node' => $nodes[0] ?? null,
        ];
    }

    protected function nodeBuilder(HTTPRequest $request): IndexNodeBuilder
    {
        $cms = CMSMain::create();
        $cms->setRequest($request);
        return new IndexNodeBuilder($cms, SiteTreeIndex::forCurrentState(SiteTree::class));
    }

    public function json(array $data, int $status = 200): HTTPResponse
    {
        return HTTPResponse::create(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $status)
            ->addHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /**
     * @param array<string, string> $map
     * @return array<string, string>
     */
    private function resourceMap(array $map): array
    {
        return array_map(fn (string $resource): string => ModuleResourceLoader::resourceURL($resource), array_filter($map));
    }

    private function applyLocale(): void
    {
        if (!class_exists(FluentState::class)) {
            return;
        }
        $code = (string) $this->getRequest()->getVar('l');
        $locale = $code ? Locale::getByLocale($code) : null;
        FluentState::singleton()->setLocale(($locale ?: Locale::getDefault())?->Locale);
    }

    private function currentLocale(): ?string
    {
        return class_exists(FluentState::class) ? FluentState::singleton()->getLocale() : null;
    }

    /**
     * @return list<array{code: string, title: string}>
     */
    private function locales(): array
    {
        if (!class_exists(Locale::class)) {
            return [];
        }
        $locales = [];
        foreach (Locale::getCached() as $locale) {
            $locales[] = ['code' => $locale->Locale, 'title' => $locale->getTitle()];
        }
        return $locales;
    }
}
