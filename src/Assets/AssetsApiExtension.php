<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Assets;

use SilverStripe\AssetAdmin\Forms\UploadField;
use Atwx\AdminLight\Control\AdminLight;
use Atwx\AdminLight\Forms\SchemaBuilder;
use SilverStripe\AssetAdmin\Controller\AssetAdmin;
use SilverStripe\AssetAdmin\Controller\AssetAdminOpen;
use SilverStripe\AssetAdmin\Model\ImageEditor;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Folder;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormSchema;
use SilverStripe\ORM\ValidationException;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Versioned\Versioned;

/**
 * The Files section of the light admin. The work is done by the classic
 * controllers: AssetAdminOpen lists folders, AssetAdmin builds the file forms
 * (FormFactory) and runs their actions and its JSON endpoints.
 *
 *   GET  api/assets/folder/<id>?page=&sort=&filter[...]  folder, breadcrumbs, children
 *   GET  api/assets/file/<id>                         edit form of a file or folder
 *   POST api/assets/file/<id> _action=save|publish|unpublish|delete
 *   POST api/assets/create-folder Name, ParentID
 *   POST api/assets/upload    Upload (file), ParentID
 *   POST api/assets/edit-image JSON {fileId, flip, rotate, crop, resize, backupOriginal}
 *   POST api/assets/replace   Upload (file), ID, Name: new content for a file, applied on save
 *   POST api/assets/bulk      _action=delete|publish|unpublish|move, ids[], folderID
 *   GET  api/assets/folders   all folders (move targets)
 *   GET  api/assets/history/<id>[?Version=N]  versions of a file, or one version's form
 *
 * @extends Extension<AdminLight>
 */
class AssetsApiExtension extends Extension
{
    private static array $allowed_actions = [
        'apiAssetFolder',
        'apiAssetFile',
        'apiAssetCreateFolder',
        'apiAssetUpload',
        'apiAssetReplace',
        'apiAssetEditImage',
        'apiAssetBulk',
        'apiAssetFolders',
        'apiAssetThumbnails',
        'apiAssetHistory',
    ];

    private static array $url_handlers = [
        'api/assets/folder/$ID' => 'apiAssetFolder',
        'api/assets/file/$ID!' => 'apiAssetFile',
        'api/assets/create-folder' => 'apiAssetCreateFolder',
        'api/assets/upload' => 'apiAssetUpload',
        'api/assets/replace' => 'apiAssetReplace',
        'api/assets/edit-image' => 'apiAssetEditImage',
        'api/assets/bulk' => 'apiAssetBulk',
        'api/assets/folders' => 'apiAssetFolders',
        'api/assets/thumbnails' => 'apiAssetThumbnails',
        'api/assets/history/$ID!' => 'apiAssetHistory',
    ];

    public function apiAssetFolder(HTTPRequest $request): HTTPResponse
    {
        $id = (int) $request->param('ID');
        $folder = $id ? Folder::get()->byID($id) : null;
        if ($id && (!$folder || !$folder->canView())) {
            return $this->owner->json(['error' => 'Folder not found'], 404);
        }
        $open = Injector::inst()->create(AssetAdminOpen::class);
        $inner = new HTTPRequest('GET', 'api/read/' . $id, $request->getVars());
        $inner->setRouteParams(['ID' => (string) $id]);
        $inner->setSession($request->getSession());
        $open->setRequest($inner);
        try {
            $response = $open->apiRead($inner);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        $data = json_decode((string) $response->getBody(), true) ?: [];
        $data['id'] = $id;
        $data['title'] = $folder?->Title;
        $data['parentId'] = $folder ? (int) $folder->ParentID : null;
        $data['canCreate'] = (bool) Folder::singleton()->canCreate(null, ['Parent' => $folder]);
        $data['canUpload'] = (bool) File::singleton()->canCreate(null, ['Parent' => $folder]);
        $data['canEdit'] = $folder ? (bool) $folder->canEdit() : true;
        $data['pageSize'] = (int) AssetAdminOpen::config()->get('page_length');
        $data['versioned'] = File::singleton()->hasExtension(Versioned::class);
        return $this->owner->json($data);
    }

    public function apiAssetFile(HTTPRequest $request): HTTPResponse
    {
        $id = (int) $request->param('ID');
        $admin = $this->assetAdmin($request);
        try {
            $form = $admin->getFileEditForm($id);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        // The editor shows the preview and title from the record data itself.
        $form->Fields()->removeByName(['PreviewImage', 'AssetEditorHeaderFieldGroup']);
        if (!$request->isPOST()) {
            return $this->owner->json($this->filePayload($admin, $form));
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->owner->json(['error' => 'Session expired, please reload'], 400);
        }
        /** @var File $record */
        $record = $form->getRecord();
        $action = (string) $request->postVar('_action');
        $known = array_column($this->owner->formActions($form), 'name');
        if (!in_array($action, $known, true) || !in_array($action, ['save', 'publish', 'unpublish', 'delete'], true)) {
            return $this->owner->json(['error' => 'Unknown action'], 400);
        }
        $name = $record instanceof Folder ? 'folder' : 'file';

        if ($action === 'delete') {
            if (!$record->canDelete()) {
                return $this->owner->json(['error' => 'You do not have permission to delete this ' . $name], 403);
            }
            $parentId = (int) $record->ParentID;
            $record->hasExtension(Versioned::class) ? $record->doArchive() : $record->delete();
            return $this->owner->json(['deleted' => true, 'parentId' => $parentId, 'toast' => '1 folders/files were successfully deleted.']);
        }

        if ($action !== 'unpublish') {
            $submitted = array_filter((array) $request->postVar('_fields'), 'is_string');
            $editable = [];
            foreach ($form->Fields()->dataFields() as $fieldName => $field) {
                if (in_array($fieldName, $submitted, true) && !$field->isReadonly() && !$field->isDisabled()) {
                    $editable[] = $fieldName;
                }
            }
            $form->loadDataFrom($request->postVars(), Form::MERGE_CLEAR_MISSING | Form::MERGE_AS_SUBMITTED_VALUE, $editable);
            $result = $form->validate();
            if (!$result->isValid()) {
                return $this->owner->json(['errors' => FormSchema::singleton()->getErrors($result)] + $this->filePayload($admin, $form), 422);
            }
        }
        try {
            $admin->$action($form->getData(), $form);
        } catch (ValidationException $e) {
            return $this->owner->json(['errors' => FormSchema::singleton()->getErrors($e->getResult())] + $this->filePayload($admin, $form), 422);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        $fresh = $admin->getFileEditForm($id);
        $fresh->Fields()->removeByName(['PreviewImage', 'AssetEditorHeaderFieldGroup']);
        $title = (string) $fresh->getRecord()?->Title;
        $toast = match ($action) {
            'publish' => sprintf('Published %s "%s"', $name, $title),
            'unpublish' => sprintf('Unpublished %s "%s"', $name, $title),
            default => sprintf('Saved %s "%s"', $name, $title),
        };
        return $this->owner->json(['toast' => $toast] + $this->filePayload($admin, $fresh));
    }

    public function apiAssetCreateFolder(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST() || !SecurityToken::inst()->checkRequest($request)) {
            return $this->owner->json(['error' => 'Session expired, please reload'], 400);
        }
        $admin = $this->assetAdmin($request);
        $parentId = (int) $request->postVar('ParentID');
        $form = $admin->getFolderCreateForm($parentId);
        // createfolder() saves every field of the form: start from a new folder's
        // defaults (permission types "Inherit"), then the name.
        $form->loadDataFrom(Folder::create());
        $form->loadDataFrom(['Name' => (string) $request->postVar('Name'), 'ParentID' => $parentId], Form::MERGE_DEFAULT, ['Name', 'ParentID']);
        $result = $form->validate();
        if (!$result->isValid()) {
            return $this->owner->json(['errors' => FormSchema::singleton()->getErrors($result)], 422);
        }
        try {
            $response = $admin->createfolder($form->getData(), $form);
        } catch (\InvalidArgumentException $e) {
            return $this->owner->json(['error' => 'You do not have permission to create a folder here'], 403);
        } catch (ValidationException $e) {
            return $this->owner->json(['errors' => FormSchema::singleton()->getErrors($e->getResult())], 422);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        $data = json_decode((string) $response->getBody(), true) ?: [];
        return $this->owner->json(['record' => $data['record'] ?? null]);
    }

    /**
     * AssetAdmin::apiCreateFile() with this request (Upload, ParentID, SecurityID).
     */
    public function apiAssetUpload(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST()) {
            return $this->owner->json(['error' => 'Upload failed'], 400);
        }
        $admin = $this->assetAdmin($request);
        try {
            $response = $admin->apiCreateFile($request);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        $data = json_decode((string) $response->getBody(), true) ?: [];
        $info = $data[0] ?? null;
        $file = $info ? File::get()->byID((int) $info['id']) : null;
        if ($file) {
            // The fields the gallery needs (as AssetAdminOpen lists files).
            $info += [
                'type' => 'file',
                'name' => (string) $file->Name,
                'parentId' => (int) $file->ParentID,
                'canEdit' => (bool) $file->canEdit(),
                'canDelete' => (bool) $file->canDelete(),
                'lastEdited' => (string) $file->LastEdited,
            ];
        }
        return $this->owner->json(['file' => $info]);
    }

    /**
     * AssetAdmin::apiUploadFile() with this request: stores the upload and
     * returns its tuple (Filename, Hash, Variant, Name), which the edit form
     * saves into the record.
     */
    public function apiAssetReplace(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST()) {
            return $this->owner->json(['error' => 'Upload failed'], 400);
        }
        $file = File::get()->byID((int) $request->postVar('ID'));
        if (!$file || !$file->canEdit()) {
            return $this->owner->json(['error' => 'You do not have permission to replace this file'], 403);
        }
        $admin = $this->assetAdmin($request);
        try {
            $response = $admin->apiUploadFile($request);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        return $this->owner->json(['tuple' => json_decode((string) $response->getBody(), true) ?: null]);
    }

    /**
     * AssetAdmin::apiEditImage() (ImageEditor: replaces the image's bytes,
     * optionally backing up the original beside it).
     */
    public function apiAssetEditImage(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST() || !SecurityToken::inst()->checkRequest($request)) {
            return $this->owner->json(['error' => 'Session expired, please reload'], 400);
        }
        $body = json_decode((string) $request->postVar('payload'), true);
        if (!is_array($body)) {
            return $this->owner->json(['error' => 'Invalid request'], 400);
        }
        $inner = new HTTPRequest('POST', 'api/editImage', [], [], json_encode($body));
        $inner->addHeader('X-SecurityID', SecurityToken::inst()->getValue());
        $inner->addHeader('Content-Type', 'application/json');
        $inner->setSession($request->getSession());
        try {
            $response = $this->assetAdmin($inner)->apiEditImage($inner);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        return $this->owner->json(['record' => json_decode((string) $response->getBody(), true) ?: null]);
    }

    /**
     * The JSON endpoints of AssetAdmin for several files at once.
     */
    public function apiAssetBulk(HTTPRequest $request): HTTPResponse
    {
        $action = (string) $request->postVar('_action');
        $method = ['delete' => 'apiDelete', 'publish' => 'apiPublish', 'unpublish' => 'apiUnpublish', 'move' => 'apiMove'][$action] ?? null;
        if (!$request->isPOST() || !$method) {
            return $this->owner->json(['error' => 'Unknown action'], 400);
        }
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->owner->json(['error' => 'Session expired, please reload'], 400);
        }
        $ids = array_values(array_map('intval', array_filter((array) $request->postVar('ids'), 'is_numeric')));
        $body = ['ids' => $ids];
        $folder = null;
        if ($action === 'move') {
            $body['folderID'] = (int) $request->postVar('folderID');
            $folder = $body['folderID'] ? Folder::get()->byID($body['folderID']) : null;
        }
        // Publishing skips folders (AssetAdmin::getFilesByIDs() with $includeFolders false).
        $count = $action === 'publish' || $action === 'unpublish'
            ? File::get()->filter('ID', $ids ?: [0])->exclude('ClassName', Folder::class)->count()
            : count($ids);
        $inner = new HTTPRequest('POST', 'api/' . $action, [], [], json_encode($body));
        $inner->addHeader('X-SecurityID', SecurityToken::inst()->getValue());
        $inner->addHeader('Content-Type', 'application/json');
        $inner->setSession($request->getSession());
        $admin = $this->assetAdmin($inner);
        try {
            $admin->$method($inner);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        // Wording of the classic bulk actions.
        $toast = match ($action) {
            'delete' => sprintf('%s folders/files were successfully deleted.', $count),
            'publish' => sprintf('%s folders/files were successfully published.', $count),
            'unpublish' => sprintf('%s folders/files were successfully unpublished.', $count),
            'move' => sprintf('Moved %s item(s) to %s', $count, $folder ? $folder->Title : 'Files'),
        };
        return $this->owner->json(['toast' => $toast, 'folderID' => $body['folderID'] ?? null]);
    }

    public function apiAssetHistory(HTTPRequest $request): HTTPResponse
    {
        $id = (int) $request->param('ID');
        $version = (int) $request->getVar('Version');
        try {
            if ($version) {
                $admin = $this->assetAdmin($request);
                $form = $admin->getFileHistoryForm(['RecordID' => $id, 'RecordVersion' => $version]);
                $form->Fields()->removeByName(['PreviewImage', 'AssetEditorHeaderFieldGroup']);
                return $this->owner->json([
                    'formId' => $form->FormName(),
            'backupOriginalByDefault' => (bool) ImageEditor::config()->get('backup_original_by_default'),
                    'fields' => SchemaBuilder::create([])->build($form->Fields()->makeReadonly()),
                ]);
            }
            $inner = new HTTPRequest('GET', 'api/history', ['fileId' => (string) $id]);
            $inner->setSession($request->getSession());
            $response = $this->assetAdmin($inner)->apiHistory($inner);
        } catch (HTTPResponse_Exception $e) {
            return $this->error($e->getResponse());
        }
        return $this->owner->json(['versions' => json_decode((string) $response->getBody(), true) ?: []]);
    }

    /**
     * Thumbnails the gallery lacks. The folder listing (AssetAdminOpen) only
     * returns thumbnails that exist, so images that did not come in through the
     * admin have none; the client asks for those in small batches.
     */
    public function apiAssetThumbnails(HTTPRequest $request): HTTPResponse
    {
        $ids = array_slice(array_filter(array_map('intval', explode(',', (string) $request->getVar('ids')))), 0, 20);
        $generator = Injector::inst()->get('SilverStripe\\AssetAdmin\\Model\\ThumbnailGenerator.assetadmin');
        $width = (int) AssetAdmin::config()->get('thumbnail_width');
        $height = (int) AssetAdmin::config()->get('thumbnail_height');
        $smallWidth = (int) UploadField::config()->uninherited('thumbnail_width');
        $smallHeight = (int) UploadField::config()->uninherited('thumbnail_height');
        $thumbnails = [];
        foreach ($ids ? File::get()->byIDs($ids) : [] as $file) {
            if (!$file->canView() || !$file->getIsImage()) {
                continue;
            }
            $thumbnails[(int) $file->ID] = [
                'thumbnail' => $generator->generateThumbnailLink($file, $width, $height),
                'smallThumbnail' => $generator->generateThumbnailLink($file, $smallWidth, $smallHeight),
            ];
        }
        return $this->owner->json(['thumbnails' => $thumbnails]);
    }

    public function apiAssetFolders(HTTPRequest $request): HTTPResponse
    {
        $folders = [];
        foreach (Folder::get()->sort('FileFilename', 'ASC')->limit(2000) as $folder) {
            if ($folder->canView()) {
                $folders[] = ['id' => (int) $folder->ID, 'parentId' => (int) $folder->ParentID, 'title' => (string) $folder->Title, 'path' => (string) $folder->getFilename(), 'canEdit' => (bool) $folder->canEdit()];
            }
        }
        return $this->owner->json(['folders' => $folders]);
    }

    /**
     * @return array<string, mixed>
     */
    private function filePayload(AssetAdmin $admin, Form $form): array
    {
        /** @var File $record */
        $record = $form->getRecord();
        return [
            'record' => $admin->getObjectFromData($record) + [
                'type' => $record instanceof Folder ? 'folder' : 'file',
                'parentId' => (int) $record->ParentID,
                'url' => $record instanceof Folder ? null : $record->getURL(),
                'canEdit' => (bool) $record->canEdit(),
            ],
            'formId' => $form->FormName(),
            'actions' => $this->owner->formActions($form),
            // Without AdminLight.show_if: its conditions are about page fields (ParentID).
            'fields' => SchemaBuilder::create([])->build($form->Fields()),
        ];
    }

    private function assetAdmin(HTTPRequest $request): AssetAdmin
    {
        /** @var AssetAdmin $admin */
        $admin = Injector::inst()->create(AssetAdmin::class);
        $admin->setRequest($request);
        // AssetAdmin::canView() allows its API to JSON requests only.
        $request->addHeader('Accept', 'application/json');
        (fn () => $this->doInit())->call($admin);
        return $admin;
    }

    /**
     * A jsonError() of the classic controllers as a light error response.
     */
    private function error(HTTPResponse $response): HTTPResponse
    {
        $body = json_decode((string) $response->getBody(), true);
        $message = $body['errors'][0]['value'] ?? $body['message'] ?? null;
        if (!is_string($message) || $message === '') {
            $message = $response->getStatusDescription() ?: 'Request failed';
        }
        return $this->owner->json(['error' => $message], $response->getStatusCode() ?: 400);
    }
}
