<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Control;

use SilverStripe\Forms\GridField\GridFieldPrintButton;
use SilverStripe\Forms\GridField\GridFieldExportButton;
use SilverStripe\Reports\Report;
use SilverStripe\Reports\ReportAdmin;
use SilverStripe\Security\Member;
use SilverStripe\Security\CMSSecurity;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Admin\CMSBatchAction;
use SilverStripe\Core\Environment;
use Atwx\AdminLight\Forms\SchemaBuilder;
use Atwx\AdminLight\Layout\PageEditorLayout;
use SilverStripe\Admin\AdminRootController;
use SilverStripe\Admin\CMSMenu;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Admin\Forms\UnsavedChangesIndicator;
use Atwx\AdminLight\Forms\GridFieldData;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\Forms\GridField\GridFieldDetailForm;
use SilverStripe\Forms\GridField\GridFieldDetailForm_ItemRequest;
use Throwable;
use SilverStripe\Admin\SingleRecordAdmin;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\ListboxField;
use Atwx\SiteTreeLight\Admin\IndexNodeBuilder;
use Atwx\SiteTreeLight\Index\SiteTreeIndex;
use SilverStripe\CMS\Controllers\CMSMain;
use SilverStripe\CMS\Forms\CMSMainAddForm;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\PopoverField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\SelectField;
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
use SilverStripe\VersionedAdmin\Controllers\HistoryViewerController;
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
     * "pages" (tree and page editor), "form" (the controller's getEditForm()
     * for one record, e.g. SingleRecordAdmin) or "model" (ModelAdmin: data
     * tables and record forms). "classic" keeps a section in the classic admin.
     * Sections not listed get their kind from the controller class
     * (SingleRecordAdmin: form, ModelAdmin: model); all others link to the
     * classic admin.
     *
     * @var array<string, string|null>
     */
    private static array $light_sections = [
        'pages' => 'pages',
    ];

    private const ASSET_ADMIN = 'SilverStripe\\AssetAdmin\\Controller\\AssetAdmin';
    private const ARCHIVE_ADMIN = 'SilverStripe\\VersionedAdmin\\ArchiveAdmin';

    /** Path segment of the archive's "Other" tab (?others=1 in the classic admin). */
    private const ARCHIVE_OTHERS = 'others';

    /**
     * Permission for the pages section and its API. The shell itself is open to
     * everyone who may see at least one admin section (like the classic admin);
     * each section checks its own controller's canView().
     */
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
        // RedirectorPage: the target field of the chosen redirection type
        'LinkToID' => ['RedirectionType' => 'Internal'],
        'ExternalURL' => ['RedirectionType' => 'External'],
        'LinkToFile' => ['RedirectionType' => 'File'],
    ];

    /**
     * Skin of the admin (html[data-skin], client/src/style.css): "classic" (close to
     * the classic Silverstripe admin) or "modern". Another name works with extra_css
     * that defines html[data-skin="<name>"].
     */
    private static string $skin = 'classic';

    /**
     * Design tokens to override, without the "--al-" prefix, e.g.
     * { primary: '#7a2e8c', nav-width: '220px', font: 'Inter, sans-serif' }.
     *
     * @var array<string, string>
     */
    private static array $theme = [];

    /**
     * Stylesheets loaded after the admin's own: module resources
     * ("vendor/module:client/admin.css") or URLs.
     *
     * @var list<string>
     */
    private static array $extra_css = [];

    /**
     * Also load the stylesheets other modules add to the classic admin
     * (LeftAndMain.extra_requirements_css), e.g. icon sets.
     */
    private static bool $include_leftandmain_css = true;

    /**
     * Stylesheets of LeftAndMain.extra_requirements_css left out: those of the
     * classic admin's own UI, which admin-light replaces (prefixes of module
     * resources or paths).
     *
     * @var list<string>
     */
    private static array $leftandmain_css_exclude = [
        'silverstripe/',
        'dnadesign/',
        'symbiote/',
        'tractorcow/',
    ];

    private static array $allowed_actions = [
        'index',
        'apiTree',
        'apiRecord',
        'apiSection',
        'apiForm',
        'apiGrid',
        'apiGridAction',
        'apiGridSearch',
        'apiImport',
        'apiAddPage',
        'apiPageSearch',
        'apiPageMenu',
        'apiDuplicatePage',
        'apiMovePage',
        'apiBatchAction',
        'apiHistory',
        'apiGridExport',
        'apiUrlSegment',
    ];

    private static array $url_handlers = [
        'api/tree' => 'apiTree',
        'api/record/$ID!' => 'apiRecord',
        'api/section/$Segment!' => 'apiSection',
        'api/form' => 'apiForm',
        'api/grid-action' => 'apiGridAction',
        'api/grid-export' => 'apiGridExport',
        'api/grid-search' => 'apiGridSearch',
        'api/import' => 'apiImport',
        'api/add-page' => 'apiAddPage',
        'api/page-search' => 'apiPageSearch',
        'api/page-menu/$ID!' => 'apiPageMenu',
        'api/duplicate-page/$ID!' => 'apiDuplicatePage',
        'api/move-page' => 'apiMovePage',
        'api/batch-action' => 'apiBatchAction',
        'api/history/$ID!' => 'apiHistory',
        'api/url-segment/$ID!' => 'apiUrlSegment',
        'api/grid' => 'apiGrid',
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
        return match ($this->sectionKind($parts[0])) {
            'pages' => count($parts) === 1 || (bool) preg_match('#^pages/(edit/show/\d+|add)$#', $path),
            'form' => count($parts) === 1,
            // Report list and one report: <segment>[/show/<Report-Class>]
            // Folder and file: assets[/show/<folder>[/edit/<file>]]
            'files' => count($parts) === 1 || (bool) preg_match('#^[\w-]+/show/\d+(/edit/\d+)?$#', $path),
            'report' => count($parts) === 1 || (bool) preg_match('#^[\w-]+/show/[\w-]+$#', $path),
            // List and record forms: <segment>[/<tab>][/EditForm/field/<grid>/item/<id>[/ItemEditForm/field/…]][/edit]
            'model' => (bool) preg_match('#^[\w-]+(/(?!EditForm/)[\w-]+)?((/(EditForm|ItemEditForm)/field/[\w-]+/item/(\d+|new))+(/edit)?)?$#', $path),
            default => false,
        };
    }

    protected function init(): void
    {
        parent::init();
        if (!Security::getCurrentUser() && $this->isApiRequest()) {
            // Session expired: the client shows the CMS login dialog and repeats
            // the request (classic ajax requests get the same answer).
            $response = $this->json(['error' => 'Not logged in'], 403);
            if (CMSSecurity::singleton()->enabled()) {
                $response->addHeader('X-Reauthenticate', '1');
            }
            $this->setResponse($response);
            return;
        }
        if (!Security::getCurrentUser() || !CMSMenu::get_viewable_menu_items()) {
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

    /** A request to the JSON API (below <segment>/api). */
    private function isApiRequest(): bool
    {
        return (bool) preg_match('#^[^/]+/api(/|$)#', (string) $this->getRequest()->getURL());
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
        // Record paths can be deeper than the URL rule (nested GridField items);
        // the client routes them, so the rest of the URL counts as handled.
        while (!$request->allParsed()) {
            $request->shift();
        }
        $menu = $this->menu();
        if (!$request->param('Section')) {
            // Like the classic admin: /admin opens the first section.
            $first = array_values(array_filter($menu, fn (array $item): bool => $item['kind'] !== 'external'))[0] ?? null;
            if ($first) {
                return $this->redirect($first['link']);
            }
        }
        // Classic link of the archive's "Other" tab (?others=1).
        $segment = (string) $request->param('Section');
        if ($request->getVar('others') && !$request->param('Action') && is_a((string) $this->sectionClass($segment), self::ARCHIVE_ADMIN, true)) {
            return $this->redirect($this->Link($segment . '/' . self::ARCHIVE_OTHERS));
        }
        // All sections the light admin renders, also those without a menu item (my profile).
        $sections = [];
        foreach (array_keys(AdminRootController::rules()) as $pattern) {
            $segment = (string) strtok($pattern, '/');
            if ($segment !== '' && ($kind = $this->sectionKind($segment))) {
                $sections[$segment] = $kind;
            }
        }
        $boot = [
            'menu' => $menu,
            'sections' => $sections,
            // Reminder about unsaved changes after these minutes (classic indicator config).
            'unsavedChanges' => Config::inst()->get(UnsavedChangesIndicator::class, 'minutes') ?: ['notice' => 5, 'warning' => 10],
            'profile' => isset($sections['myprofile']) ? $this->Link('myprofile') : null,
            'takeover' => (bool) static::config()->get('take_over_admin'),
            // Back to the admin after logging in again (LeftAndMain::LogoutURL()).
            'logout' => SecurityToken::inst()->addToUrl(Controller::join_links(
                Director::baseURL(),
                Security::logout_url(),
                '?' . http_build_query(['BackURL' => AdminRootController::admin_url()])
            )),
            'base' => $this->Link(),
            'api' => $this->Link('api'),
            'classicAdmin' => $this->classicLink(),
            'securityID' => SecurityToken::inst()->getValue(),
            'siteTitle' => SiteConfig::current_site_config()->Title,
            // The site name links to the website, like the classic admin's.
            'siteUrl' => Director::baseURL(),
            'member' => Security::getCurrentUser()?->getName(),
            // Lets the login dialog after a session expiry ask only for the password.
            'tempID' => Security::getCurrentUser()?->TempIDHash,
            'cmsLogin' => CMSSecurity::singleton()->enabled() ? CMSSecurity::singleton()->Link('login') : null,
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
            'Skin' => (string) static::config()->get('skin') ?: 'classic',
            'ThemeStyle' => $this->themeStyle(),
            'ExtraStylesheets' => ArrayList::create(array_map(
                fn (string $css): ArrayData => ArrayData::create(['URL' => str_contains($css, ':') && !preg_match('#^(https?:)?//#', $css) ? ModuleResourceLoader::resourceURL($css) : $css]),
                $this->extraStylesheets()
            )),
        ]))->renderWith(static::class);
    }

    /**
     * Stylesheets after the admin's own: those modules add to the classic admin
     * (LeftAndMain.extra_requirements_css, e.g. icon sets for page types and
     * blocks), unless include_leftandmain_css is off, then AdminLight.extra_css.
     *
     * @return list<string>
     */
    protected function extraStylesheets(): array
    {
        $sheets = [];
        if (static::config()->get('include_leftandmain_css')) {
            foreach ((array) Config::inst()->get(LeftAndMain::class, 'extra_requirements_css') as $key => $value) {
                // A list of paths, or path => options (media …).
                $path = is_string($key) ? $key : $value;
                if (is_string($path) && $path !== '' && !$this->excludedStylesheet($path)) {
                    $sheets[] = $path;
                }
            }
        }
        foreach ((array) static::config()->get('extra_css') as $path) {
            if (is_string($path) && $path !== '') {
                $sheets[] = $path;
            }
        }
        return array_values(array_unique($sheets));
    }

    private function excludedStylesheet(string $path): bool
    {
        $normalised = ltrim(preg_replace('#^vendor/#', '', $path), '/');
        foreach ((array) static::config()->get('leftandmain_css_exclude') as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($normalised, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The theme overrides as inline custom properties of the html element.
     */
    protected function themeStyle(): string
    {
        $declarations = [];
        foreach ((array) static::config()->get('theme') as $name => $value) {
            // Token names only; values without characters that could end the declaration.
            if (is_string($name) && preg_match('/^[a-z0-9-]+$/', $name) && is_scalar($value)) {
                $declarations[] = '--al-' . $name . ': ' . str_replace([';', '{', '}', '<', '>', '"', '\\'], '', (string) $value);
            }
        }
        return implode('; ', $declarations);
    }

    /**
     * Tree nodes from the sitetree-light index: ?ParentID=, ?CurrentID= or ?IDs=1,2
     */
    public function apiTree(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        $builder = $this->nodeBuilder($request);
        if ($ids = (string) $request->getVar('IDs')) {
            $nodes = $builder->nodes(array_values(array_filter(array_map('intval', explode(',', $ids)))));
        } elseif ($request->getVar('CurrentID') !== null) {
            $nodes = $builder->treeTo((int) $request->getVar('CurrentID'));
        } else {
            $nodes = $builder->children((int) $request->getVar('ParentID'));
        }
        $data = ['nodes' => $nodes, 'types' => $builder->types()];
        // For drag and drop: may the tree be reorganised, which types go where.
        $cms = $this->sectionController('pages', $request);
        if ($cms instanceof CMSMain && !$request->getVar('IDs')) {
            $data['canOrganise'] = (bool) $cms->canOrganiseTree();
            $data['hints'] = json_decode((string) $cms->TreeHints(), true) ?: [];
        }
        return $this->json($data);
    }

    /**
     * Moves a page (drag and drop in the tree): new ParentID and the order of
     * its new siblings (SiblingIDs[]), saved by CMSMain::savetreenode().
     */
    public function apiMovePage(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        if (!$request->isPOST() || !SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }
        $cms = $this->sectionController('pages', $request);
        if (!$cms instanceof CMSMain) {
            return $this->json(['error' => 'No pages section'], 404);
        }
        try {
            $response = $cms->savetreenode($request);
        } catch (HTTPResponse_Exception $e) {
            $response = $e->getResponse();
            return $this->json(['error' => $response->getBody() ?: $response->getStatusDescription()], $response->getStatusCode());
        } catch (ValidationException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        }
        if ($response->getStatusCode() >= 400) {
            return $this->json(['error' => $response->getStatusDescription() ?: 'The page could not be moved'], $response->getStatusCode());
        }
        $status = $response->getHeader('X-Status') ?: $cms->getResponse()->getHeader('X-Status');
        return $this->json(['toast' => rawurldecode((string) $status) ?: null]);
    }

    /**
     * GET: record info and form schema (?form=content|settings).
     * POST: _action=save|publish|unpublish with the field values the client
     * renders (_fields[]); other fields keep their stored values.
     */
    public function apiRecord(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        $record = $this->findPage((int) $request->param('ID'));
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
        // Other record actions (archive, restore, unpublish, rollback …) run on
        // CMSMain like a classic form submission.
        if (!in_array($action, ['save', 'publish'], true)) {
            return $this->runPageAction($request, $record, $action, $which);
        }
        if (!$record->canEdit()) {
            return $this->json(['error' => 'No permission to edit this page'], 403);
        }
        if ($action === 'publish' && !$record->canPublish()) {
            return $this->json(['error' => 'No permission to publish this page'], 403);
        }

        $form = $this->buildForm($record, $which);
        // A new page type: continue with an instance of that class (like CMSMain::save()).
        $className = $request->postVar('ClassName');
        $classField = $form->Fields()->dataFieldByName('ClassName');
        if (is_string($className) && $className !== $record->ClassName
            && in_array('ClassName', (array) $request->postVar('_fields'), true)
            && $classField instanceof SelectField && !$classField->isReadonly()
            && array_key_exists($className, (array) $classField->getSource())
        ) {
            $record = $record->newClassInstance($className);
            $form = $this->buildForm($record, $which);
        }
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

        $record = $this->findPage((int) $record->ID);
        $message = match ($action) {
            'publish' => _t(self::class . '.PUBLISHED', 'Published'),
            'unpublish' => _t(self::class . '.UNPUBLISHED', 'Unpublished'),
            default => _t(self::class . '.SAVED', 'Saved'),
        };
        // The toast of the classic admin (CMSMain::save()).
        $toast = match ($action) {
            'publish' => _t(LeftAndMain::class . '.PUBLISHED_RECORD', 'Published {name} "{title}"', ['name' => $record->i18n_singular_name(), 'title' => $record->Title]),
            'unpublish' => _t(LeftAndMain::class . '.UNPUBLISHED_RECORD', 'Unpublished {name} "{title}"', ['name' => $record->i18n_singular_name(), 'title' => $record->Title]),
            default => _t(LeftAndMain::class . '.SAVED_RECORD', 'Saved {name} "{title}"', ['name' => $record->i18n_singular_name(), 'title' => $record->Title]),
        };
        return $this->json(['message' => $message, 'toast' => $toast] + $this->payload($record, $this->buildForm($record, $which), $which));
    }

    /**
     * A "form" section: the LeftAndMain's own edit form (one record, e.g. site
     * settings). GET returns schema and actions; POST runs one of the form's
     * actions (_action) on the controller, as a classic form submission would.
     */
    public function apiSection(HTTPRequest $request): HTTPResponse
    {
        $segment = (string) $request->param('Segment');
        if ($this->sectionKind($segment) !== 'form') {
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
        $actions = array_filter($this->formActions($form), fn (array $a): bool => $a['name'] === $action && empty($a['readonly']));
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

    /**
     * The section's controller, set up as if the classic admin had routed the
     * request to it. ModelAdmins are initialised for the given model tab.
     */
    protected function sectionController(string $segment, HTTPRequest $request, ?string $tab = null): ?LeftAndMain
    {
        $class = $this->sectionClass($segment);
        if (!$class) {
            return null;
        }
        /** @var LeftAndMain $controller */
        $controller = Injector::inst()->create($class);
        $controller->setRequest($request);
        // The response negotiator renders the edit form only for this header.
        $request->addHeader('X-Pjax', 'CurrentForm');
        // Classic admin requests are Ajax; only then do redirects keep the
        // response headers (X-Status: the toast message), see AdminController::redirect().
        $request->addHeader('X-Requested-With', 'XMLHttpRequest');
        if ($controller instanceof ModelAdmin) {
            $request->setRouteParams(['ModelClass' => $tab]);
        }
        // init() sets the controller up (ModelAdmin: model tab, CMSProfileController:
        // current member) and checks access; it is protected.
        (fn () => $this->doInit())->call($controller);
        return $controller;
    }

    /**
     * @return class-string<LeftAndMain>|null
     */
    protected function sectionClass(string $segment): ?string
    {
        foreach (AdminRootController::rules() as $pattern => $class) {
            if (strtok($pattern, '/') === $segment) {
                return $class;
            }
        }
        return null;
    }

    /**
     * The request with additional query parameters (for controllers that read
     * them from their request, such as ArchiveAdmin's ?others=1).
     */
    protected function withGetVars(HTTPRequest $request, array $vars): HTTPRequest
    {
        $copy = new HTTPRequest($request->httpMethod(), $request->getURL(), $vars + $request->getVars(), $request->postVars(), $request->getBody());
        foreach ($request->getHeaders() as $name => $value) {
            $copy->addHeader($name, $value);
        }
        $copy->setSession($request->getSession());
        $copy->setIP($request->getIP());
        $copy->setScheme($request->getScheme());
        return $copy;
    }

    /**
     * Whether an archive list shows the "Other" tab: ?others=1, or one of the
     * models listed there (chosen in its dropdown).
     */
    protected function isArchiveOthers(LeftAndMain $controller, ?string $tab): bool
    {
        if (!is_a($controller, self::ARCHIVE_ADMIN)) {
            return false;
        }
        if ($tab === self::ARCHIVE_OTHERS) {
            return true;
        }
        $class = str_replace('-', '\\', (string) $tab);
        return $class !== '' && in_array($class, $controller->getVersionedModels('other'), true);
    }

    /**
     * How the light admin shows a section: pages, form, model, or null (classic).
     */
    protected function sectionKind(string $segment): ?string
    {
        $configured = static::config()->get('light_sections')[$segment] ?? null;
        if ($configured) {
            return $configured === 'classic' ? null : $configured;
        }
        $class = $this->sectionClass($segment);
        return match (true) {
            $class === null => null,
            is_a($class, self::ASSET_ADMIN, true) => 'files',
            is_a($class, SingleRecordAdmin::class, true) => 'form',
            is_a($class, ReportAdmin::class, true) => 'report',
            is_a($class, ModelAdmin::class, true) => 'model',
            default => null,
        };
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
     * @return list<array{name: string, title: string, primary: bool, disabled: bool, group: ?string}>
     */
    public function formActions(Form $form): array
    {
        $actions = [];
        $collect = function (iterable $fields, ?string $group) use (&$collect, &$actions): void {
            foreach ($fields as $field) {
                if ($field instanceof FormAction) {
                    // Read-only actions (e.g. until sudo mode is verified) stay visible.
                    $actions[] = [
                        'name' => (string) $field->actionName(),
                        'title' => (string) $field->Title(),
                        'primary' => (bool) preg_match('/(^|\s)btn-primary(\s|$)/', (string) $field->extraClass()),
                        // Clean state outlined; the alternate state (text, icon) once there are changes.
                        'outline' => str_contains((string) $field->extraClass(), 'btn-outline-primary'),
                        'icon' => $field->getIcon() ?: null,
                        'iconAlternate' => $field->getAttribute('data-icon-alternate') ?: null,
                        'textAlternate' => $field->getAttribute('data-text-alternate') ?: null,
                        'disabled' => (bool) $field->isDisabled() || $field->isReadonly(),
                        'readonly' => $field->isReadonly(),
                        'group' => $group,
                        // Popup actions of s2hub/silverstripe-cms-popup open a dialog instead of posting.
                        'modal' => $this->modalOf($field),
                    ];
                } elseif ($field instanceof CompositeField) {
                    // Actions in a popover or an action menu tab ("More options",
                    // versioned records) stay together in a menu.
                    $menu = match (true) {
                        // The popover's tooltip names it ("Other actions" in the file editor).
                        $field instanceof PopoverField => (string) ($field->getButtonTooltip() ?: 'More options'),
                        $field instanceof Tab => (string) $field->Title() ?: 'More options',
                        default => $group,
                    };
                    $collect($field->getChildren(), $menu);
                }
            }
        };
        $collect($form->Actions(), null);
        return $actions;
    }

    /**
     * Dialog of a popup action (s2hub/silverstripe-cms-popup): only batch
     * actions (CmsModalBatch) are supported, the dialog calls their endpoints.
     *
     * @return array{component: string, title: string, data: array<string, mixed>}|null
     */
    protected function modalOf(FormAction $field): ?array
    {
        if (!is_a($field, 'S2Hub\\CmsPopup\\Forms\\CmsModalAction')
            || $field->getModalComponent() !== 'CmsModalBatch'
        ) {
            return null;
        }
        return [
            'component' => $field->getModalComponent(),
            'title' => $field->getModalTitle(),
            'data' => $field->getModalData(),
        ];
    }

    /**
     * The classic admin's menu, with the kind of each section: "pages" and
     * "form" are rendered here, "external" items link to the classic admin.
     *
     * @return list<array{code: string, title: string, link: string, icon: ?string, iconUrl: ?string, kind: string, segment: ?string}>
     */
    protected function menu(): array
    {
        $items = [];
        foreach (CMSMenu::get_viewable_menu_items() as $code => $item) {
            $segment = $item->controller ? Config::forClass($item->controller)->get('url_segment') : null;
            $kind = ($segment ? $this->sectionKind($segment) : null) ?? 'external';
            $classic = Controller::join_links(Director::baseURL(), $item->url);
            $items[] = [
                'code' => (string) $code,
                'title' => (string) $item->title,
                'link' => $kind === 'external' ? $classic : $this->Link($segment),
                // Font icon of the section (menu_icon_class), or an image (menu_icon).
                'icon' => $item->iconClass ?: ($item->controller ? LeftAndMain::menu_icon_class_for_class($item->controller) : null) ?: null,
                'iconUrl' => $item->controller && ($image = Config::forClass($item->controller)->get('menu_icon'))
                    ? ModuleResourceLoader::resourceURL($image) : null,
                'kind' => $kind,
                'segment' => $segment,
            ];
        }
        return $items;
    }

    /**
     * A section or record form by its light path (the classic admin URL without
     * "admin/"): "security", "security/users",
     * "security/groups/EditForm/field/groups/item/3",
     * ".../item/3/ItemEditForm/field/Members/item/1", ".../item/new".
     *
     * GET ?path=&state= returns the form; POST (path, _action, fields) runs one
     * of its actions. "state" is a JSON object: GridField name => table state.
     */
    public function apiForm(HTTPRequest $request): HTTPResponse
    {
        $path = trim((string) $request->requestVar('path'), '/');
        $gridState = $this->gridStateFromRequest($request);
        $resolved = $this->resolveFormPath($path, $request, $gridState);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        if (!$request->isPOST()) {
            return $this->json($this->formPayload($resolved, $gridState));
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }

        /** @var Form $form */
        $form = $resolved['form'];
        $handler = $resolved['itemRequest'] ?? $resolved['controller'];
        $action = (string) $request->postVar('_action');
        $known = array_filter($this->formActions($form), fn (array $a): bool => $a['name'] === $action && empty($a['readonly']));
        if (!$known || !$handler->hasMethod($action)) {
            return $this->json(['error' => 'Unknown action'], 400);
        }

        $submitted = array_filter((array) $request->postVar('_fields'), 'is_string');
        $editable = [];
        foreach ($form->Fields()->dataFields() as $name => $field) {
            if (in_array($name, $submitted, true) && !$field->isReadonly() && !$field->isDisabled()) {
                $editable[] = $name;
            }
        }
        $form->loadDataFrom($this->submittedData($request, $form), Form::MERGE_CLEAR_MISSING | Form::MERGE_AS_SUBMITTED_VALUE, $editable);
        $isDelete = in_array($action, ['doDelete', 'doArchive'], true);
        if (!$isDelete) {
            $result = $form->validate();
            if (!$result->isValid()) {
                return $this->json(['errors' => FormSchema::singleton()->getErrors($result)] + $this->formPayload($resolved, $gridState), 422);
            }
        }

        $record = $form->getRecord();
        $wasNew = $record && !$record->isInDB();
        try {
            $response = $handler->$action($form->getData(), $form);
        } catch (ValidationException $e) {
            return $this->json(['errors' => FormSchema::singleton()->getErrors($e->getResult())] + $this->formPayload($resolved, $gridState), 422);
        } catch (HTTPResponse_Exception $e) {
            $response = $e->getResponse();
        }
        if ($response instanceof HTTPResponse && $response->getStatusCode() >= 400) {
            return $this->json(['error' => $response->getStatusDescription() ?: $response->getBody() ?: 'Action failed'], $response->getStatusCode());
        }
        /** @var LeftAndMain $controller */
        $controller = $resolved['controller'];
        $toast = rawurldecode((string) ($controller->getResponse()->getHeader('X-Status') ?? ''));
        $message = $form->getMessage() ? ['text' => (string) $form->getMessage(), 'type' => (string) $form->getMessageType()] : null;
        $form->clearFormState();
        // Actions that go back to the list leave their message there
        // (ArchiveRestoreAction::doRestore()).
        $editForm = $controller->getEditForm();
        $listMessage = $editForm?->getMessage() ? ['text' => (string) $editForm->getMessage(), 'type' => (string) $editForm->getMessageType()] : null;
        $editForm?->clearFormState();

        // Where to go next: the new record, the same form, or the parent list.
        $next = $path;
        if ($wasNew && $record?->isInDB()) {
            $next = preg_replace('#/item/new$#', '/item/' . $record->ID, $path);
        } elseif ($record && !$record->isInDB() || $isDelete) {
            $next = $this->parentFormPath($path);
        }
        $fresh = $this->resolveFormPath($next, $request, $gridState);
        if ($fresh instanceof HTTPResponse) {
            // The record left the list (e.g. a filter): back to the parent.
            $next = $this->parentFormPath($next);
            $fresh = $this->resolveFormPath($next, $request, $gridState);
            if ($fresh instanceof HTTPResponse) {
                return $fresh;
            }
        }
        return $this->json([
            'toast' => $toast ?: null,
            // After "Create" the message belongs to the new record's form.
            'message' => $next === $path || $wasNew ? $message : ($message ?? $listMessage),
            'redirect' => $next !== $path ? $next : null,
        ] + $this->formPayload($fresh, $gridState));
    }

    /**
     * One page of a data table: GET ?path=<form path>/<form name>/field/<name>&state=
     */
    public function apiGrid(HTTPRequest $request): HTTPResponse
    {
        $resolved = $this->resolveGridPath((string) $request->getVar('path'), $request);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        return $this->json(GridFieldData::singleton()->describe($resolved['gridField'], $resolved['gridPath']));
    }

    /**
     * CSV export (format=csv) or print view (format=print) of a data table, with
     * its current filter and sort (GridFieldExportButton, GridFieldPrintButton).
     * Not JSON: the file or the page itself.
     */
    public function apiGridExport(HTTPRequest $request): HTTPResponse
    {
        $resolved = $this->resolveGridPath((string) $request->getVar('path'), $request);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        $gridField = $resolved['gridField'];
        if ($request->getVar('format') === 'print') {
            $button = $gridField->getConfig()->getComponentByType(GridFieldPrintButton::class);
            if (!$button) {
                return $this->json(['error' => 'This table cannot be printed'], 404);
            }
            return HTTPResponse::create((string) $button->handlePrint($gridField, $request))
                ->addHeader('Content-Type', 'text/html; charset=utf-8');
        }
        $button = $gridField->getConfig()->getComponentByType(GridFieldExportButton::class);
        if (!$button) {
            return $this->json(['error' => 'This table cannot be exported'], 404);
        }
        return $button->handleExport($gridField, $request) ?? $this->json(['error' => 'Nothing to export'], 404);
    }

    /**
     * A row action of a data table (unlink, delete, archive, …):
     * POST path=<grid path>, state=, action=<the action's StateID name>
     */
    public function apiGridAction(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST() || !SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }
        $resolved = $this->resolveGridPath((string) $request->postVar('path'), $request);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        $gridField = $resolved['gridField'];
        $data = GridFieldData::singleton();
        try {
            // Drag and drop sorting: the IDs of the page's rows in their new order.
            if ((string) $request->postVar('action') === 'reorder') {
                if (!$data->reorder($gridField, (array) $request->postVar('ids'))) {
                    return $this->json(['error' => 'These records cannot be sorted here'], 400);
                }
            } elseif ((string) $request->postVar('action') === 'link') {
                if (!$data->link($gridField, (int) $request->postVar('id'))) {
                    return $this->json(['error' => 'Cannot link records here'], 400);
                }
            } elseif (!$data->runAction($gridField, (string) $request->postVar('action'), $request->postVars())) {
                return $this->json(['error' => 'This action has expired, please reload'], 400);
            }
        } catch (ValidationException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        } catch (HTTPResponse_Exception $e) {
            return $this->json(['error' => $e->getResponse()->getBody() ?: 'Action failed'], $e->getResponse()->getStatusCode());
        }
        $toast = rawurldecode((string) ($resolved['controller']->getResponse()->getHeader('X-Status') ?? ''));
        return $this->json(['toast' => $toast ?: null] + $data->describe($gridField, $resolved['gridPath']));
    }

    /**
     * Page search with CMSMain's search form and the page search context
     * (title, page type, last edited, page status).
     * GET without q: the form's fields. GET ?q[Search__…]=…: the matches.
     */
    public function apiPageSearch(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        /** @var CMSMain $cms */
        $cms = $this->sectionController('pages', $request);
        $form = $cms->getSearchForm();
        $params = array_filter((array) $request->getVar('q'), fn ($v) => $v !== '' && $v !== null && $v !== []);
        if (!$params && !$request->getVar('all')) {
            return $this->json([
                'generalField' => 'Search__' . $form->getSearchField(),
                'fields' => SchemaBuilder::create()->build($form->Fields()),
            ]);
        }
        // Field names without the Search__ prefix, as the search context expects them.
        $values = [];
        foreach ($params as $name => $value) {
            $values[preg_replace('/^Search__/', '', (string) $name)] = $value;
        }
        $list = SiteTree::singleton()->getDefaultSearchContext()->getQuery($form->prepareValuesForSearchContext($values));
        $total = $list->count();
        $rows = [];
        foreach ($list->limit(100) as $page) {
            if (!$page->canView()) {
                continue;
            }
            $ancestors = [];
            foreach ($page->getAncestors()->reverse() as $ancestor) {
                $ancestors[] = (string) ($ancestor->MenuTitle ?: $ancestor->Title);
            }
            $rows[] = [
                'id' => (int) $page->ID,
                'title' => (string) ($page->MenuTitle ?: $page->Title),
                'type' => $page->i18n_singular_name(),
                'path' => $ancestors,
                'lastEdited' => $page->dbObject('LastEdited')->FormatFromSettings(),
                'flags' => (string) $page->getStatusFlagMarkup(),
                // Archived pages open read-only with "Restore".
                'archived' => $page->isArchived(),
            ];
        }
        return $this->json(['rows' => $rows, 'total' => $total]);
    }

    /**
     * "Add new" page, through CMSMain's own AddForm and doAdd().
     * GET ?ParentID=: where pages may be created, the page types (with the
     * ones the parent does not allow) and the parent picker's schema.
     * POST ParentModeField (top|child), ParentID, RecordType: creates the page.
     */
    public function apiAddPage(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        /** @var CMSMain $cms */
        $cms = $this->sectionController('pages', $request);
        if (!$cms instanceof CMSMain) {
            return $this->json(['error' => 'No pages section'], 404);
        }
        $form = $cms->AddForm();
        $parentID = (int) $request->requestVar('ParentID');
        $parent = $parentID ? SiteTree::get()->byID($parentID) : null;

        if ($request->isPOST()) {
            if (!SecurityToken::inst()->checkRequest($request)) {
                return $this->json(['error' => 'Session expired, please reload'], 400);
            }
            $data = [
                'RecordType' => (string) $request->postVar('RecordType'),
                'ParentID' => $request->postVar('ParentModeField') === 'child' && $parent ? $parent->ID : 0,
            ];
            if (!array_key_exists($data['RecordType'], $form->Fields()->dataFieldByName('RecordType')->getSource())) {
                return $this->json(['error' => 'Unknown page type'], 400);
            }
            if (!$data['ParentID'] && !$cms->canCreateTopLevel()) {
                return $this->json(['error' => 'You cannot create pages at the top level'], 403);
            }
            $form->loadDataFrom($data);
            // Validate like a regular submission of the add form (extensions add fields).
            $result = $form->validate();
            if (!$result->isValid()) {
                return $this->json(['errors' => FormSchema::singleton()->getErrors($result)], 422);
            }
            $response = $form->doAdd($data, $form);
            // Ajax redirects carry the URL in X-ControllerURL (see AdminController::redirect()).
            $target = (string) ($response->getHeader('X-ControllerURL') ?: $response->getHeader('Location'));
            if (!preg_match('#/show/(\d+)#', $target, $m)) {
                return $this->json(['error' => $response->getStatusDescription() ?: 'Could not create the page'], $response->getStatusCode() >= 400 ? $response->getStatusCode() : 400);
            }
            return $this->json([
                'id' => (int) $m[1],
                'toast' => rawurldecode((string) ($cms->getResponse()->getHeader('X-Status') ?? '')) ?: null,
            ]);
        }

        // Page types the chosen parent (or the top level) does not allow.
        $disallowed = [];
        if ($parent) {
            // Same check as CMSMain::childfilter(); getAllowedSubClasses() is protected.
            foreach ((fn () => $this->getAllowedSubClasses())->call($cms) as $class) {
                if (!singleton($class)->canCreate(null, ['Parent' => $parent])) {
                    $disallowed[] = $class;
                }
            }
        } else {
            $disallowed = json_decode($cms->TreeHints(), true)['Root']['disallowedChildren'] ?? [];
        }
        $recordType = $form->Fields()->dataFieldByName('RecordType');
        $types = [];
        foreach ($recordType->getSource() as $class => $title) {
            $types[] = [
                'value' => $class,
                'title' => (string) $title,
                'name' => singleton($class)->i18n_singular_name(),
                // The type's icon classes (cms_icon_class), as in the tree.
                'icon' => (string) $cms->getRecordIconCssClass($class),
                'disabled' => in_array($class, $disallowed, true),
            ];
        }
        $parentField = $form->Fields()->dataFieldByName('ParentID');
        if ($parent) {
            $parentField->setValue($parent->ID);
        }
        return $this->json([
            'canCreateTopLevel' => $cms->canCreateTopLevel(),
            'parentMode' => $parent || !$cms->canCreateTopLevel() ? 'child' : 'top',
            'titles' => [
                'mode' => _t(CMSMainAddForm::class . '.ChooseParentMode', 'Choose where to create this record'),
                'top' => _t(CMSMainAddForm::class . '.ParentMode_top', 'Top level'),
                'child' => _t(CMSMainAddForm::class . '.ParentMode_child', 'Under another {type}', ['type' => 'page']),
                'types' => _t(CMSMainAddForm::class . '.ChooseRecordType', 'Choose {model} type', ['model' => 'page']),
                'restricted' => _t(CMSMainAddForm::class . '.AddRecordRestriction', 'Note: Some {model} types are not allowed for this selection', ['model' => 'page']),
            ],
            'parentField' => SchemaBuilder::create()->build(new FieldList($parentField))[0] ?? null,
            'types' => $types,
            'selected' => (string) $recordType->getValue(),
        ]);
    }

    /**
     * CSV import of a ModelAdmin list (its ImportForm and import action).
     * GET ?path=<list path>: field descriptions; POST (multipart): _CsvFile,
     * EmptyBeforeImport → the form's message.
     */
    public function apiImport(HTTPRequest $request): HTTPResponse
    {
        $resolved = $this->resolveFormPath((string) $request->requestVar('path'), $request);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        $controller = $resolved['controller'];
        $form = $controller instanceof ModelAdmin && !$resolved['itemRequest'] ? $controller->ImportForm() : null;
        if (!$form instanceof Form) {
            return $this->json(['error' => 'No import here'], 404);
        }
        if (!$request->isPOST()) {
            $spec = '';
            foreach ($form->Fields() as $field) {
                if ($field instanceof LiteralField) {
                    $spec .= $field->getContent();
                }
            }
            return $this->json(['spec' => $spec, 'replaceTitle' => (string) $form->Fields()->dataFieldByName('EmptyBeforeImport')?->Title()]);
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }
        $form->loadDataFrom($request->postVars());
        try {
            $controller->import($form->getData(), $form);
        } catch (HTTPResponse_Exception $e) {
            $form->sessionMessage($e->getResponse()->getBody() ?: 'Import failed', 'error');
        }
        $message = ['text' => (string) $form->getMessage(), 'type' => (string) $form->getMessageType()];
        $form->clearFormState();
        return $this->json(['message' => $message]);
    }

    /**
     * Records to link to a relation table: GET ?path=<grid path>&term=
     */
    public function apiGridSearch(HTTPRequest $request): HTTPResponse
    {
        $resolved = $this->resolveGridPath((string) $request->getVar('path'), $request);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        // A plain list of {value, label}, as the combobox expects it.
        return $this->json(GridFieldData::singleton()->searchLinkable($resolved['gridField'], (string) $request->getVar('term')));
    }

    /**
     * @return array{controller: LeftAndMain, gridField: GridField, gridPath: string}|HTTPResponse
     */
    protected function resolveGridPath(string $gridPath, HTTPRequest $request): array|HTTPResponse
    {
        $gridPath = trim($gridPath, '/');
        if (!preg_match('#^(.+)/(EditForm|ItemEditForm)/field/([\w-]+)$#', $gridPath, $m)) {
            return $this->json(['error' => 'Invalid path'], 400);
        }
        $gridState = $this->gridStateFromRequest($request);
        $resolved = $this->resolveFormPath($m[1], $request, $gridState);
        if ($resolved instanceof HTTPResponse) {
            return $resolved;
        }
        $gridField = $resolved['form']->Fields()->dataFieldByName($m[3]);
        if (!$gridField instanceof GridField) {
            return $this->json(['error' => 'Not found'], 404);
        }
        if (isset($gridState[$m[3]])) {
            GridFieldData::singleton()->applyState($gridField, $gridState[$m[3]]);
        }
        return ['controller' => $resolved['controller'], 'gridField' => $gridField, 'gridPath' => $gridPath];
    }

    /**
     * Walks a form path like the classic request handlers would: section
     * controller → its edit form → GridField → GridFieldDetailForm item request
     * → item edit form → nested GridField → …
     *
     * @param array<string, array<string, mixed>> $gridState
     * @return array{controller: LeftAndMain, form: Form, formName: string, path: string, itemRequest: ?GridFieldDetailForm_ItemRequest, gridPath: ?string}|HTTPResponse
     */
    protected function resolveFormPath(string $path, HTTPRequest $request, array $gridState = []): array|HTTPResponse
    {
        $parts = explode('/', preg_replace('#/edit$#', '', trim($path, '/')));
        $segment = array_shift($parts);
        $kind = $this->sectionKind((string) $segment);
        if (!in_array($kind, ['model', 'form', 'report'], true)) {
            return $this->json(['error' => 'Unknown section'], 404);
        }
        if ($kind === 'report') {
            return $this->resolveReportPath((string) $segment, $parts, $request);
        }
        $tab = ($parts && $parts[0] !== 'EditForm') ? array_shift($parts) : null;
        // The archive's "Other" tab is ?others=1 in the classic admin.
        if ($tab === self::ARCHIVE_OTHERS && is_a((string) $this->sectionClass((string) $segment), self::ARCHIVE_ADMIN, true)) {
            $request = $this->withGetVars($request, ['others' => '1']);
        }
        try {
            $controller = $this->sectionController((string) $segment, $request, $tab === self::ARCHIVE_OTHERS ? null : $tab);
        } catch (Throwable $e) {
            return $this->json(['error' => 'Not found'], 404);
        }
        if (!$controller || !$controller->canView()) {
            return $this->json(['error' => 'No access to this section'], 403);
        }
        // Canonical paths name the model tab, like the classic admin's links.
        if ($tab === null && $controller instanceof ModelAdmin) {
            // ArchiveAdmin picks its model (SiteTree) after ModelAdmin set the
            // model tab its Link() uses.
            $tab = is_a($controller, self::ARCHIVE_ADMIN)
                ? str_replace('\\', '-', $controller->getModelClass())
                : basename($this->lightPath($controller->Link()));
        }
        $form = $controller->getEditForm();
        if (!$form instanceof Form) {
            return $this->json(['error' => 'This section has no form'], 404);
        }
        $formPath = $segment . ($tab !== null ? '/' . $tab : '');
        $formName = 'EditForm';
        $itemRequest = null;
        $gridPath = null;
        while ($parts) {
            $step = array_splice($parts, 0, 5);
            if (count($step) !== 5 || $step[0] !== $formName || $step[1] !== 'field' || $step[3] !== 'item') {
                return $this->json(['error' => 'Invalid path'], 400);
            }
            [, , $fieldName, , $id] = $step;
            $gridField = $form->Fields()->dataFieldByName($fieldName);
            $detail = $gridField instanceof GridField ? $gridField->getConfig()->getComponentByType(GridFieldDetailForm::class) : null;
            if (!$detail) {
                return $this->json(['error' => 'Not found'], 404);
            }
            if (isset($gridState[$fieldName])) {
                GridFieldData::singleton()->applyState($gridField, $gridState[$fieldName]);
            }
            if ($id === 'new') {
                $record = Injector::inst()->create($gridField->getModelClass());
            } else {
                $record = $gridField->getList()->byID((int) $id);
            }
            if (!$record) {
                return $this->json(['error' => 'That record was not found'], 404);
            }
            if ($record->hasMethod('canView') && $record->isInDB() && !$record->canView()) {
                return $this->json(['error' => 'No access to this record'], 403);
            }
            $owner = $form->getController();
            // Same as GridFieldDetailForm::handleItem() (protected there).
            $itemRequest = (fn () => $this->getItemRequestHandler($gridField, $record, $owner))->call($detail);
            if (!$detail->getValidator() && $record->hasMethod('getCMSCompositeValidator')) {
                $detail->setValidator($record->getCMSCompositeValidator());
            }
            try {
                $itemForm = $itemRequest->ItemEditForm();
            } catch (HTTPResponse_Exception $e) {
                return $this->json(['error' => $e->getResponse()->getBody() ?: 'No access'], $e->getResponse()->getStatusCode());
            }
            if (!$itemForm instanceof Form) {
                return $this->json(['error' => 'No access to this record'], 403);
            }
            // Archived records can only be viewed (and restored): readonly fields
            // instead of inputs without a save action.
            if ($record->hasMethod('isArchived') && $record->isInDB() && $record->isArchived()) {
                $itemForm->setFields($itemForm->Fields()->makeReadonly());
            }
            $gridPath = $formPath . '/' . $formName . '/field/' . $fieldName;
            $formPath = $gridPath . '/item/' . $id;
            $form = $itemForm;
            $formName = 'ItemEditForm';
        }
        return [
            'controller' => $controller,
            'form' => $form,
            'formName' => $formName,
            'path' => $formPath,
            'itemRequest' => $itemRequest,
            'gridPath' => $gridPath,
        ];
    }

    /**
     * The list (or parent record) a record form belongs to.
     */
    protected function parentFormPath(string $path): string
    {
        return preg_replace('#/(EditForm|ItemEditForm)/field/[\w-]+/item/[^/]+$#', '', $path) ?? $path;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function gridStateFromRequest(HTTPRequest $request): array
    {
        $state = json_decode((string) $request->requestVar('state'), true);
        return is_array($state) ? array_filter($state, 'is_array') : [];
    }

    /**
     * @param array{controller: LeftAndMain, form: Form, formName: string, path: string, itemRequest: ?GridFieldDetailForm_ItemRequest, gridPath: ?string} $resolved
     * @param array<string, array<string, mixed>> $gridState
     * @return array<string, mixed>
     */
    /**
     * Reports: the list of reports, or one report (show/<Report-Class>) with
     * its filters (filters[...] in the request, like the classic report form).
     *
     * @param list<string> $parts
     */
    protected function resolveReportPath(string $segment, array $parts, HTTPRequest $request): array|HTTPResponse
    {
        $controller = $this->sectionController($segment, $request);
        if (!$controller instanceof ReportAdmin || !$controller->canView()) {
            return $this->json(['error' => 'No access to this section'], 403);
        }
        $path = $segment;
        if ($parts) {
            if (count($parts) !== 2 || $parts[0] !== 'show') {
                return $this->json(['error' => 'Invalid path'], 400);
            }
            $class = str_replace('-', '\\', $parts[1]);
            $report = Report::get_reports()[$class] ?? null;
            if (!$report) {
                return $this->json(['error' => 'Not found'], 404);
            }
            if (!$report->canView()) {
                return $this->json(['error' => 'No access to this report'], 403);
            }
            // What ReportAdmin::handleAction() sets for show/<class>.
            (function () use ($class, $report) {
                $this->reportClass = $class;
                $this->reportObject = $report;
            })->call($controller);
            $path .= '/show/' . $parts[1];
        }
        $form = $controller->getEditForm();
        return [
            'controller' => $controller,
            'form' => $form,
            'formName' => 'EditForm',
            'itemRequest' => null,
            'gridPath' => null,
            'path' => $path,
            'title' => isset($report) ? (string) $report->title() : null,
        ];
    }

    protected function formPayload(array $resolved, array $gridState): array
    {
        $controller = $resolved['controller'];
        $form = $resolved['form'];
        $itemRequest = $resolved['itemRequest'];
        $segment = (string) strtok($resolved['path'], '/');

        $tabs = [];
        if ($controller instanceof ModelAdmin) {
            // The tabs the classic ModelAdmin shows (ArchiveAdmin: Pages, Blocks,
            // Files and "Other" instead of every versioned model).
            $modelTabs = (fn () => $this->getManagedModelTabs())->call($controller);
            if ($modelTabs->count() > 1) {
                $parts = explode('/', $resolved['path']);
                $current = $parts[0] . '/' . ($this->isArchiveOthers($controller, $parts[1] ?? null) ? self::ARCHIVE_OTHERS : ($parts[1] ?? ''));
                foreach ($modelTabs as $modelTab) {
                    $link = (string) $modelTab->Link;
                    $path = $this->lightPath($link);
                    if (str_contains($link, 'others=')) {
                        $path .= '/' . self::ARCHIVE_OTHERS;
                    }
                    $tabs[] = ['title' => (string) $modelTab->Title, 'path' => $path, 'current' => $path === $current];
                }
            }
        }

        $breadcrumbs = [];
        $nav = null;
        if ($itemRequest) {
            foreach ($itemRequest->Breadcrumbs() as $crumb) {
                $breadcrumbs[] = ['title' => (string) $crumb->Title, 'path' => $crumb->Link ? $this->lightPath((string) $crumb->Link) : null];
            }
            $detail = $itemRequest->getGridField()->getConfig()->getComponentByType(GridFieldDetailForm::class);
            $record = $itemRequest->getRecord();
            // Status flags (draft, modified, custom) next to the record's crumb.
            if ($breadcrumbs && $record->isInDB() && $record->hasMethod('getStatusFlagMarkup')) {
                $breadcrumbs[array_key_last($breadcrumbs)]['flags'] = (string) $record->getStatusFlagMarkup();
            }
            $nav = ['prev' => null, 'next' => null, 'add' => null];
            if ($record->isInDB() && $detail->getShowPagination()) {
                // Adjacent records are looked up around the paginator's page: use
                // the page that holds this record (the client's page may be stale).
                $page = GridFieldData::singleton()->pageOf($itemRequest->getGridField(), (int) $record->ID);
                if ($page) {
                    $itemRequest->getGridField()->getState()->GridFieldPaginator->currentPage = $page;
                }
                $prev = $itemRequest->getPreviousRecordID();
                $next = $itemRequest->getNextRecordID();
                $nav['prev'] = $prev ? $resolved['gridPath'] . '/item/' . $prev : null;
                $nav['next'] = $next ? $resolved['gridPath'] . '/item/' . $next : null;
            }
            // Only where the list can add records (not e.g. the archive).
            $canAdd = false;
            foreach ($itemRequest->getGridField()->getConfig()->getComponents() as $component) {
                $canAdd = $canAdd || $component instanceof GridFieldAddNewButton || str_contains(get_class($component), 'AddNew');
            }
            if ($record->isInDB() && $detail->getShowAdd() && $record->canCreate() && $canAdd) {
                $nav['add'] = $resolved['gridPath'] . '/item/new';
            }
            // The list page of this record, so "back to the list" shows it after
            // previous/next went across a page boundary.
            if ($record->isInDB()) {
                $page = GridFieldData::singleton()->pageOf($itemRequest->getGridField(), (int) $record->ID);
                if ($page) {
                    $nav['list'] = ['grid' => $itemRequest->getGridField()->getName(), 'page' => $page];
                }
            }
        }

        $message = $form->getMessage() ? ['text' => (string) $form->getMessage(), 'type' => (string) $form->getMessageType()] : null;
        $form->clearFormState();

        // Report filters (filters[...]): the report's table needs them on every request.
        $gridParams = [];
        foreach ((array) $this->getRequest()->requestVar('filters') as $key => $value) {
            if (is_scalar($value) && $value !== '') {
                $gridParams["filters[$key]"] = (string) $value;
            }
        }
        $schema = SchemaBuilder::create(static::config()->get('show_if') ?: [])
            ->setContext(['formPath' => $resolved['path'], 'formName' => $resolved['formName'], 'gridState' => $gridState, 'gridParams' => $gridParams])
            ->build($form->Fields());

        return [
            'path' => $resolved['path'],
            'kind' => $itemRequest ? 'item' : 'list',
            'section' => [
                'title' => $controller->SectionTitle() ?: $controller->getTitle(),
                'segment' => $segment,
                'tabs' => $tabs,
                'classicLink' => Controller::join_links(Director::baseURL(), 'admin', $resolved['path']),
            ],
            'title' => !empty($resolved['title']) ? $resolved['title'] : ($itemRequest ? (string) ($breadcrumbs ? end($breadcrumbs)['title'] : $form->getRecord()?->getTitle()) : ($controller->SectionTitle() ?: $controller->getTitle())),
            'breadcrumbs' => $breadcrumbs,
            'nav' => $nav,
            'actions' => $this->formActions($form),
            'fields' => $schema,
            'formMessage' => $message,
        ];
    }

    /**
     * Light path of a classic admin link: without base URL, "admin/", query
     * string and the trailing "/edit".
     */
    protected function lightPath(string $link): string
    {
        $path = (string) parse_url($link, PHP_URL_PATH);
        $base = rtrim(Director::baseURL(), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $path = trim($path, '/');
        $path = preg_replace('#^admin(/|$)#', '', $path);
        return preg_replace('#/edit$#', '', $path);
    }

    protected function buildForm(SiteTree $record, string $which): Form
    {
        $form = $this->dataForm($record, $this->pageFields($record, $which), 'EditForm');
        $this->extend('updateEditForm', $form, $record, $which);
        return $form;
    }

    /**
     * The fields of a page form ("content" or "settings"), arranged by the layout profile.
     */
    protected function pageFields(SiteTree $record, string $which): FieldList
    {
        $fields = $which === 'settings' ? $record->getSettingsFields() : $record->getCMSFields();
        PageEditorLayout::singleton()->applyMoves($fields, $which);
        return $fields;
    }

    /**
     * The page editor's tab row (null: the classic structure). Needs the root
     * tabs of both forms; the one not shown is built for its tab names only.
     *
     * @return array{tabs: list<array<string, mixed>>}|null
     */
    protected function pageLayout(SiteTree $record, Form $form, string $which): ?array
    {
        $layout = PageEditorLayout::singleton();
        if ($layout->isClassic()) {
            return null;
        }
        $other = $which === 'settings' ? 'content' : 'settings';
        $formTabs = [
            $which => $layout->rootTabs($form->Fields()),
            $other => $layout->rootTabs($this->pageFields($record, $other)),
        ];
        // Content first: unknown tabs are appended in this order.
        ksort($formTabs);
        return ['tabs' => $layout->tabs($formTabs, $record->hasExtension(Versioned::class))];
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
     * History of a versioned record (the classic history viewer), ?class= (a
     * versioned DataObject class, "-" as namespace separator; default SiteTree).
     * GET: the versions; ?Version=N that version's fields (readonly);
     * ?From=N&To=M the comparison of two versions (diff).
     * POST Version=N: roll the draft back to that version.
     */
    public function apiHistory(HTTPRequest $request): HTTPResponse
    {
        $class = $this->historyClass((string) $request->requestVar('class'));
        if (!$class) {
            return $this->json(['error' => 'Not a versioned record class'], 400);
        }
        if (is_a($class, SiteTree::class, true) && !Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        $id = (int) $request->param('ID');
        $latest = $id ? Versioned::get_latest_version($class, $id) : null;
        if (!$latest || !$latest->canView()) {
            return $this->json(['error' => 'Record not found'], 404);
        }
        $version = (int) $request->requestVar('Version');

        // Revert: the draft becomes a copy of the version (like the classic history viewer).
        if ($request->isPOST()) {
            if (!SecurityToken::inst()->checkRequest($request)) {
                return $this->json(['error' => 'Session expired, please reload'], 400);
            }
            if (!$latest->canEdit()) {
                return $this->json(['error' => 'No permission to edit this record'], 403);
            }
            if (!$version || !Versioned::get_version($class, $id, $version)) {
                return $this->json(['error' => 'Unknown version'], 400);
            }
            $latest->rollbackRecursive($version);
            return $this->json([
                'message' => sprintf('Successfully reverted to version %s', $version),
            ]);
        }

        // One version (readonly) or the comparison of two (diff), as the
        // classic history viewer builds them.
        $from = (int) $request->requestVar('From');
        $to = (int) $request->requestVar('To');
        if ($version || ($from && $to)) {
            $viewer = HistoryViewerController::create();
            $viewer->setRequest($request);
            try {
                $form = $version
                    ? $viewer->getVersionForm(['RecordClass' => $class, 'RecordID' => $id, 'RecordVersion' => $version])
                    : $viewer->getCompareForm([
                        'RecordClass' => $class,
                        'RecordID' => $id,
                        'RecordVersionFrom' => min($from, $to),
                        'RecordVersionTo' => max($from, $to),
                    ]);
            } catch (HTTPResponse_Exception $e) {
                return $this->json(['error' => 'Unknown version'], $e->getResponse()->getStatusCode());
            }
            if (!$form) {
                return $this->json(['error' => 'Unknown version'], 404);
            }
            return $this->json([
                'formId' => $form->FormName(),
                'fields' => $this->schema($form),
            ]);
        }

        $limit = 100;
        $page = max(1, (int) $request->getVar('page'));
        $list = Versioned::get_all_versions($class, $id);
        $total = $list->count();
        $versions = [];
        foreach ($list->sort('Version', 'DESC')->limit($limit, ($page - 1) * $limit) as $item) {
            $author = $item->AuthorID ? Member::get()->byID($item->AuthorID) : null;
            $versions[] = [
                'version' => (int) $item->Version,
                'deleted' => (bool) $item->WasDeleted,
                'draft' => (bool) $item->WasDraft,
                'published' => (bool) $item->WasPublished,
                'liveVersion' => (bool) $item->isLiveVersion(),
                'latestDraftVersion' => (bool) $item->isLatestDraftVersion(),
                'lastEdited' => (string) $item->LastEdited,
                'author' => $author ? $author->getName() : null,
            ];
        }
        return $this->json([
            'versions' => $versions,
            'total' => $total,
            'pageSize' => $limit,
            'title' => $latest->getTitle(),
            'canRevert' => (bool) $latest->canEdit(),
        ]);
    }

    /**
     * The record class for the history API: a versioned DataObject subclass,
     * SiteTree by default.
     *
     * @return class-string<DataObject>|null
     */
    protected function historyClass(string $class): ?string
    {
        $class = $class === '' ? SiteTree::class : str_replace('-', '\\', $class);
        if (!class_exists($class) || !is_a($class, DataObject::class, true) || !DataObject::has_extension($class, Versioned::class)) {
            return null;
        }
        return $class;
    }

    /**
     * Batch actions of the pages section (CMSBatchActionHandler).
     * GET lists the actions; POST runs one (action, ids[]) on the pages it applies to.
     */
    public function apiBatchAction(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        $cms = $this->sectionController('pages', $request);
        if (!$cms instanceof CMSMain) {
            return $this->json(['error' => 'No pages section'], 404);
        }
        $actions = [];
        foreach ($cms->batchactions()->batchActions() as $segment => $definition) {
            $action = CMSBatchAction::singleton($definition['class']);
            if ($action->canView()) {
                $actions[$segment] = $action;
            }
        }
        if (!$request->isPOST()) {
            $list = [];
            foreach ($actions as $segment => $action) {
                $list[] = ['value' => $segment, 'title' => (string) $action->getActionTitle()];
            }
            return $this->json(['actions' => $list]);
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }
        $action = $actions[(string) $request->postVar('action')] ?? null;
        if (!$action) {
            return $this->json(['error' => 'Unknown batch action'], 400);
        }
        $ids = array_values(array_filter(array_map('intval', (array) $request->postVar('ids'))));
        $ids = $ids ? (array) $action->applicablePages($ids) : [];
        $pages = $ids ? Versioned::get_including_deleted(SiteTree::class)->byIDs($ids) : ArrayList::create();
        $response = $action->run($pages);
        return $this->json([
            'toast' => $response->getStatusDescription(),
            'status' => json_decode((string) $response->getBody(), true),
        ], $response->getStatusCode() >= 400 ? $response->getStatusCode() : 200);
    }

    /**
     * Items of the tree's context menu for one page: the page types that can be
     * added under it and whether it can be duplicated (like the classic tree menu).
     */
    /**
     * GET api/url-segment/{id}?value=…: the URL segment the page would get for a
     * text (a title or a typed segment), cleaned and unique among its siblings,
     * like SiteTreeURLSegmentField::suggest() of the classic admin.
     */
    public function apiUrlSegment(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        $record = $this->findPage((int) $request->param('ID'));
        if (!$record || !$record->canEdit()) {
            return $this->json(['error' => 'Page not found'], 404);
        }
        $value = trim((string) $request->getVar('value'));
        if ($value === '') {
            return $this->json(['error' => _t(
                'SilverStripe\\CMS\\Forms\\SiteTreeURLSegmentField.EMPTY',
                'Please enter a URL segment or click cancel'
            )], 400);
        }
        // A copy: the record itself stays unchanged.
        $page = clone $record;
        $page->URLSegment = $page->generateURLSegment($value);
        $count = 2;
        while (!$page->validURLSegment()) {
            $page->URLSegment = preg_replace('/-[0-9]+$/', '', (string) $page->URLSegment) . '-' . $count;
            $count++;
        }
        return $this->json(['value' => (string) $page->URLSegment]);
    }

    public function apiPageMenu(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        $record = SiteTree::get()->byID((int) $request->param('ID'));
        if (!$record) {
            return $this->json(['error' => 'Page not found'], 404);
        }
        // Only the page types the add form offers (it hides base and hidden classes).
        $cms = $this->sectionController('pages', $request);
        $offered = $cms instanceof CMSMain
            ? (array) $cms->AddForm()->Fields()->dataFieldByName('RecordType')?->getSource()
            : [];
        $childTypes = [];
        foreach ((array) $record->allowedChildren() as $class) {
            if (array_key_exists($class, $offered) && singleton($class)->canCreate(null, ['Parent' => $record])) {
                $childTypes[] = ['value' => $class, 'name' => singleton($class)->i18n_singular_name()];
            }
        }
        $parent = $record->getParent() ?? SiteTree::singleton();
        return $this->json([
            'id' => (int) $record->ID,
            'canEdit' => (bool) $record->canEdit(),
            'childTypes' => $childTypes,
            'canDuplicate' => (bool) $record->canCreate(null, ['Parent' => $parent]),
            'hasChildren' => $record->AllChildrenIncludingDeleted()->exists(),
            // Keyboard alternative to drag and drop.
            'canMove' => $cms instanceof CMSMain && $cms->canOrganiseTree() && $record->canEdit(),
            'titles' => [
                'edit' => _t(self::class . '.EditThisPage', 'Edit this page'),
                'add' => _t(self::class . '.AddPageHere', 'Add new page here'),
                'duplicate' => _t(self::class . '.Duplicate', 'Duplicate'),
                'only' => _t(self::class . '.DuplicateOnly', 'This page only'),
                'children' => _t(self::class . '.DuplicateWithChildren', 'This page and subpages'),
                'up' => _t(self::class . '.MoveUp', 'Move up'),
                'down' => _t(self::class . '.MoveDown', 'Move down'),
            ],
        ]);
    }

    /**
     * Duplicates a page, with its subpages on "children=1" (CMSMain::duplicate()
     * and duplicatewithchildren()).
     */
    public function apiDuplicatePage(HTTPRequest $request): HTTPResponse
    {
        if (!Permission::check(static::config()->get('required_permission'))) {
            return $this->json(['error' => 'No access to pages'], 403);
        }
        if (!$request->isPOST() || !SecurityToken::inst()->checkRequest($request)) {
            return $this->json(['error' => 'Session expired, please reload'], 400);
        }
        $record = SiteTree::get()->byID((int) $request->param('ID'));
        if (!$record) {
            return $this->json(['error' => 'Page not found'], 404);
        }
        if (!$record->canCreate(null, ['Parent' => $record->getParent() ?? SiteTree::singleton()])) {
            return $this->json(['error' => 'No permission to duplicate this page'], 403);
        }
        $withChildren = (bool) $request->postVar('children');
        if ($withChildren) {
            Environment::increaseTimeLimitTo();
            $new = $record->duplicateWithChildren();
            $toast = _t(LeftAndMain::class . '.DUPLICATED_RECORD_WITH_CHILDREN', 'Duplicated {name} "{title}" and children', [
                'name' => $new->i18n_singular_name(),
                'title' => $new->Title,
            ]);
        } else {
            $new = $record->duplicate();
            $toast = _t(LeftAndMain::class . '.DUPLICATED_RECORD', 'Duplicated {name} "{title}"', [
                'name' => $new->i18n_singular_name(),
                'title' => $new->Title,
            ]);
        }
        $this->uniqueLocalisedSegments($new, $withChildren);
        return $this->json(['id' => (int) $new->ID, 'toast' => $toast]);
    }

    /**
     * With Fluent, duplicate() makes the URL segment unique only in the base
     * table: the localised rows keep the original's segment, so the copy has
     * the original's URL in those locales (its preview showed the original
     * page) until it is saved there. Gives the copy, and with $withChildren its
     * descendants, a unique segment in every locale it exists in.
     */
    private function uniqueLocalisedSegments(SiteTree $page, bool $withChildren): void
    {
        if (!class_exists(FluentState::class) || !$page->hasExtension(\TractorCow\Fluent\Extension\FluentExtension::class)) {
            return;
        }
        $ids = [(int) $page->ID];
        if ($withChildren) {
            for ($parents = $ids; $parents;) {
                $parents = SiteTree::get()->filter('ParentID', $parents)->column('ID');
                $ids = array_merge($ids, $parents);
            }
        }
        foreach (Locale::getLocales() as $locale) {
            FluentState::singleton()->withState(function (FluentState $state) use ($locale, $ids): void {
                $state->setLocale($locale->Locale);
                foreach ($ids as $id) {
                    $copy = SiteTree::get()->byID($id);
                    if (!$copy || !$copy->existsInLocale($locale->Locale)) {
                        continue;
                    }
                    $base = (string) $copy->URLSegment;
                    for ($count = 2; !$copy->validURLSegment(); $count++) {
                        $copy->URLSegment = $base . '-' . $count;
                    }
                    if ($copy->URLSegment !== $base) {
                        $copy->write();
                    }
                }
            });
        }
    }

    protected function findPage(int $id): ?SiteTree
    {
        if (!$id) {
            return null;
        }
        // Same lookup as the classic editor: draft, then live, then the archive.
        $cms = CMSMain::create();
        $cms->setRequest($this->getRequest());
        $record = $cms->getRecord($id);
        return $record instanceof SiteTree ? $record : null;
    }

    /**
     * Runs one of the page's CMS actions (getCMSActions()) on CMSMain.
     */
    protected function runPageAction(HTTPRequest $request, SiteTree $record, string $action, string $which): HTTPResponse
    {
        $known = array_filter($this->actionsOf($record->getCMSActions()), fn (array $a): bool => $a['name'] === $action && empty($a['readonly']));
        /** @var CMSMain $cms */
        $cms = $this->sectionController('pages', $request);
        // Form actions are not in CMSMain's allowed_actions; being one of the
        // record's own CMS actions is what allows them (as for a form submission).
        if (!$known || !$cms instanceof CMSMain || !$cms->hasMethod($action)) {
            return $this->json(['error' => 'Unknown action'], 400);
        }
        $cms->setCurrentRecordID($record->ID);
        $form = $cms->getEditForm($record->ID);
        try {
            $response = $cms->$action(['ID' => $record->ID] + (array) $form->getData(), $form);
        } catch (ValidationException $e) {
            return $this->json(['error' => $e->getMessage()], 422);
        } catch (HTTPResponse_Exception $e) {
            $response = $e->getResponse();
        }
        if ($response instanceof HTTPResponse && $response->getStatusCode() >= 400) {
            return $this->json(['error' => $response->getStatusDescription() ?: 'Action failed'], $response->getStatusCode());
        }
        $toast = rawurldecode((string) ($cms->getResponse()->getHeader('X-Status') ?? ''));
        $record = $this->findPage((int) $record->ID);
        if (!$record) {
            return $this->json(['toast' => $toast ?: null, 'deleted' => true]);
        }
        return $this->json(['toast' => $toast ?: null] + $this->payload($record, $this->buildForm($record, $which), $which));
    }

    /**
     * @return list<array{name: string, title: string, primary: bool, disabled: bool, readonly: bool, group: ?string}>
     */
    protected function actionsOf(FieldList $actions): array
    {
        return $this->formActions(Form::create($this, 'ActionsOnly', FieldList::create(), $actions));
    }

    /**
     * Notes in the "More options" menu of a page (e.g. its publish state).
     */
    protected function moreOptionsInfo(FieldList $actions): string
    {
        $html = '';
        $tab = $actions->findTab('ActionMenus.MoreOptions');
        if ($tab) {
            foreach ($tab->Fields()->flattenFields() as $field) {
                if ($field instanceof LiteralField) {
                    $html .= $field->getContent();
                }
            }
        }
        return $html;
    }

    /**
     * SiteTree sets the publish button from the page's own record (stagesDiffer()),
     * so a saved but unpublished block left it at "Published". Blocks and other
     * owned records count too: then it is in its "Publish" state.
     *
     * @param list<array<string, mixed>> $actions
     * @return list<array<string, mixed>>
     */
    protected function publishState(SiteTree $record, array $actions): array
    {
        foreach ($actions as &$action) {
            if ($action['name'] === 'publish' && !empty($action['outline'])
                && $record->hasMethod('stagesDifferRecursive') && $record->stagesDifferRecursive()
            ) {
                $action['title'] = $action['textAlternate'] ?: $action['title'];
                $action['icon'] = $action['iconAlternate'] ?: $action['icon'];
                $action['primary'] = true;
                $action['outline'] = false;
            }
        }
        return $actions;
    }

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
            // The page's own CMS actions (save, publish, More options …).
            'actions' => PageEditorLayout::singleton()->placeActions($this->publishState($record, $this->actionsOf($cmsActions = $record->getCMSActions()))),
            'moreInfo' => $this->moreOptionsInfo($cmsActions),
            'fields' => $this->schema($form),
            'layout' => $this->pageLayout($record, $form, $which),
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
