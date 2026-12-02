<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Forms;

use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Upload;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FormField;
use SilverStripe\LinkField\Form\LinkField;
use SilverStripe\LinkField\Models\EmailLink;
use SilverStripe\LinkField\Models\ExternalLink;
use SilverStripe\LinkField\Models\Link;
use SilverStripe\LinkField\Models\PhoneLink;
use SilverStripe\LinkField\Models\SiteTreeLink;
use SilverStripe\ORM\DataObject;

/**
 * Image fields (UploadField, single images) and links (silverstripe/linkfield)
 * for the light admin.
 *
 *   GET  api/files?q=&folder=   images to choose from
 *   POST api/upload             upload an image (file, folder)
 *   POST api/link               create/update/remove a has_one link of a record
 *
 * Applied to SchemaBuilder (describe) and AdminLight (endpoints).
 */
class AssetLinkFieldsExtension extends Extension
{
    private const LINK_TYPES = [
        'sitetree' => SiteTreeLink::class,
        'external' => ExternalLink::class,
        'email' => EmailLink::class,
        'phone' => PhoneLink::class,
    ];

    private static array $allowed_actions = ['apiFiles', 'apiUpload', 'apiLink'];

    private static array $url_handlers = [
        'api/files' => 'apiFiles',
        'api/upload' => 'apiUpload',
        'api/link' => 'apiLink',
    ];

    /**
     * SchemaBuilder hook.
     */
    protected function customFieldSchema(?array &$custom, FormField $field): void
    {
        if ($custom !== null) {
            return;
        }
        if (class_exists(UploadField::class) && $field instanceof UploadField) {
            $multiple = $field->getIsMultiUpload();
            $files = $multiple ? $field->getItems()->toArray() : array_filter([$field->getItems()->first()]);
            // Images get thumbnails and an image picker, other relations any file.
            $relationClass = $field->getRecord()?->getRelationClass($field->getName());
            $kind = !$relationClass || is_a($relationClass, Image::class, true) ? 'image' : 'file';
            $custom = [
                'id' => $field->ID(),
                'title' => $field->Title(),
                'component' => null,
                'schemaType' => 'Custom',
                'hasData' => true,
                'readOnly' => $field->isReadonly(),
                'value' => ['Files' => array_values(array_map(fn (File $file): int => (int) $file->ID, $files))],
                'data' => [
                    'kind' => $kind,
                    'multiple' => $multiple,
                    'folder' => $field->getFolderName(),
                    // The picker opens in the field's folder (if it exists yet).
                    // Created on demand like the classic field does (UploadField::getFolderID()).
                    'folderId' => $field->isReadonly() ? 0 : (int) Folder::find_or_make((string) $field->getFolderName())?->ID,
                    'files' => array_values(array_map(fn (File $file): array => self::fileInfo($file), $files)),
                ],
            ];
        } elseif (class_exists(LinkField::class) && $field instanceof LinkField) {
            $record = $field->getForm()?->getRecord();
            $link = $field->dataValue() ? Link::get()->byID((int) $field->dataValue()) : null;
            $custom = [
                'id' => $field->ID(),
                'title' => $field->Title(),
                'component' => null,
                'schemaType' => 'Custom',
                // Saved directly on the owner by api/link, like the React field does.
                'hasData' => false,
                'readOnly' => $field->isReadonly() || !$record?->canEdit(),
                'value' => $link ? (int) $link->ID : null,
                'data' => [
                    'kind' => 'link',
                    'owner' => $record ? ['class' => $record->ClassName, 'id' => (int) $record->ID, 'relation' => $field->getName()] : null,
                    'link' => $link ? self::linkInfo($link) : null,
                ],
            ];
        }
    }

    public function apiFiles(HTTPRequest $request): HTTPResponse
    {
        // Images (default) or any file (kind=file); folders are no files to link.
        $images = $request->getVar('kind') === 'file'
            ? File::get()->exclude('ClassName', Folder::class)->sort('LastEdited', 'DESC')
            : Image::get()->sort('LastEdited', 'DESC');
        if ($q = trim((string) $request->getVar('q'))) {
            $images = $images->filterAny(['Title:PartialMatch' => $q, 'Name:PartialMatch' => $q]);
        }
        $files = [];
        foreach ($images->limit(60) as $image) {
            if ($image->canView()) {
                $files[] = self::fileInfo($image);
            }
        }
        return $this->getOwner()->json(['files' => $files]);
    }

    public function apiUpload(HTTPRequest $request): HTTPResponse
    {
        $controller = $this->getOwner();
        if (!$request->isPOST() || !$controller->checkToken($request)) {
            return $controller->json(['error' => 'Session expired, please reload'], 400);
        }
        $tmp = $request->postVar('file');
        if (!is_array($tmp) || empty($tmp['tmp_name']) || !File::singleton()->canCreate()) {
            return $controller->json(['error' => 'No file uploaded'], 400);
        }
        $folderName = trim(preg_replace('#[^\w/-]#', '', (string) $request->postVar('folder')), '/') ?: null;
        $upload = Upload::create();
        if ($request->postVar('kind') === 'file') {
            // Any file type the site allows (File.allowed_extensions, the validator's default).
            $class = File::get_class_for_file_extension(File::get_file_extension((string) ($tmp['name'] ?? '')));
            $file = Injector::inst()->create($class);
        } else {
            $upload->getValidator()->setAllowedExtensions(['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg']);
            $file = Image::create();
        }
        if (!$upload->loadIntoFile($tmp, $file, $folderName)) {
            return $controller->json(['error' => implode(' ', $upload->getErrors()) ?: 'Upload failed'], 422);
        }
        return $controller->json(['file' => self::fileInfo($file)]);
    }

    /**
     * POST OwnerClass, OwnerID, OwnerRelation, Type (sitetree|external|email|phone|none),
     * PageID, ExternalUrl, Email, Phone, LinkText, OpenInNew
     */
    public function apiLink(HTTPRequest $request): HTTPResponse
    {
        $controller = $this->getOwner();
        if (!$request->isPOST() || !$controller->checkToken($request)) {
            return $controller->json(['error' => 'Session expired, please reload'], 400);
        }
        $ownerClass = (string) $request->postVar('OwnerClass');
        $relation = (string) $request->postVar('OwnerRelation');
        $owner = is_a($ownerClass, DataObject::class, true) ? $ownerClass::get()->byID((int) $request->postVar('OwnerID')) : null;
        $hasOne = $owner ? DataObject::getSchema()->hasOneComponent($owner::class, $relation) : null;
        if (!$owner || !$hasOne || !is_a($hasOne, Link::class, true) || !$owner->canEdit()) {
            return $controller->json(['error' => 'Link owner not found'], 404);
        }
        $current = $owner->{$relation}();
        $type = (string) $request->postVar('Type');

        if ($type === 'none') {
            $owner->{$relation . 'ID'} = 0;
            $owner->write();
            if ($current?->exists() && $current->canDelete()) {
                $current->delete();
            }
            return $controller->json(['link' => null]);
        }
        $class = self::LINK_TYPES[$type] ?? null;
        if (!$class) {
            return $controller->json(['error' => 'Unknown link type'], 400);
        }
        $link = $current?->exists() && $current instanceof $class ? $current : $class::create();
        $link->LinkText = (string) $request->postVar('LinkText');
        $link->OpenInNew = (bool) $request->postVar('OpenInNew');
        match ($class) {
            SiteTreeLink::class => $link->PageID = (int) $request->postVar('PageID'),
            ExternalLink::class => $link->ExternalUrl = trim((string) $request->postVar('ExternalUrl')),
            EmailLink::class => $link->Email = trim((string) $request->postVar('Email')),
            PhoneLink::class => $link->Phone = trim((string) $request->postVar('Phone')),
        };
        $link->OwnerID = $owner->ID;
        $link->OwnerClass = $owner->ClassName;
        $link->OwnerRelation = $relation;
        $result = $link->validate();
        if (!$result->isValid()) {
            return $controller->json(['error' => implode(' ', array_column($result->getMessages(), 'message'))], 422);
        }
        $link->write();
        if ((int) $owner->{$relation . 'ID'} !== (int) $link->ID) {
            $old = $current?->exists() ? $current : null;
            $owner->{$relation . 'ID'} = $link->ID;
            $owner->write();
            if ($old && $old->ID !== $link->ID && $old->canDelete()) {
                $old->delete();
            }
        }
        return $controller->json(['link' => self::linkInfo($link)]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function fileInfo(File $file): array
    {
        return [
            'id' => (int) $file->ID,
            'title' => (string) $file->Title,
            'name' => (string) $file->Name,
            'thumb' => $file instanceof Image ? (string) $file->ThumbnailURL(240, 160) : null,
            'folderId' => (int) $file->ParentID,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function linkInfo(Link $link): array
    {
        $type = array_search($link::class, self::LINK_TYPES, true) ?: 'other';
        return [
            'id' => (int) $link->ID,
            'type' => $type,
            'typeTitle' => $link->i18n_singular_name(),
            'title' => (string) $link->getTitle(),
            'url' => (string) $link->getURL(),
            'linkText' => (string) $link->LinkText,
            'openInNew' => (bool) $link->OpenInNew,
            'pageId' => $link instanceof SiteTreeLink ? (int) $link->PageID : null,
            'pageTitle' => $link instanceof SiteTreeLink ? (string) $link->Page()->MenuTitle : null,
            'externalUrl' => $link instanceof ExternalLink ? (string) $link->ExternalUrl : null,
            'email' => $link instanceof EmailLink ? (string) $link->Email : null,
            'phone' => $link instanceof PhoneLink ? (string) $link->Phone : null,
        ];
    }
}
