<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Elemental;

use Atwx\AdminLight\Control\AdminLight;
use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\Schema\FormSchema;
use SilverStripe\Versioned\Versioned;

/**
 * Block API of the light admin. Blocks stay Elemental DataObjects; this only
 * replaces the editor:
 *
 *   GET  api/area/{id}                     blocks of an area
 *   POST api/area/{id}/add                 ClassName, Position
 *   POST api/area/{id}/sort                IDs[]
 *   GET  api/element/{id}                  block form (getCMSFields)
 *   POST api/element/{id}                  save (_fields[] like pages)
 *   POST api/element/{id}/duplicate|delete|publish
 *
 * Publishing the page publishes its blocks (it owns the area, the area its
 * blocks); "publish" publishes one block on its own, like Elemental's block menu.
 *
 * @extends Extension<AdminLight>
 */
class ElementalApiExtension extends Extension
{
    private static array $allowed_actions = ['apiArea', 'apiElement'];

    private static array $url_handlers = [
        'api/area/$ID!/$Do' => 'apiArea',
        'api/element/$ID!/$Do' => 'apiElement',
    ];

    public function apiArea(HTTPRequest $request): HTTPResponse
    {
        $controller = $this->getOwner();
        $area = ElementalArea::get()->byID((int) $request->param('ID'));
        $page = $area?->getOwnerPage();
        if (!$area || !$page || !$page->canView()) {
            return $controller->json(['error' => 'Block area not found'], 404);
        }
        $types = $page->hasMethod('getElementalTypes') ? array_keys($page->getElementalTypes()) : [];
        $do = (string) $request->param('Do');
        if ($do !== '') {
            if (!$request->isPOST() || !$controller->checkToken($request)) {
                return $controller->json(['error' => 'Session expired, please reload'], 400);
            }
            if (!$page->canEdit()) {
                return $controller->json(['error' => 'No permission to edit this page'], 403);
            }
            $elements = $area->Elements()->toArray();
            if ($do === 'add') {
                $class = (string) $request->postVar('ClassName');
                if (!in_array($class, $types, true) || !BaseElement::singleton($class)->canCreate(null, ['Parent' => $area])) {
                    return $controller->json(['error' => 'This block type is not allowed here'], 403);
                }
                $element = $class::create();
                $element->ParentID = $area->ID;
                $element->write();
                $position = max(0, min(count($elements), (int) $request->postVar('Position')));
                array_splice($elements, $position, 0, [$element]);
                $this->resort($elements);
                return $controller->json(['added' => (int) $element->ID] + $this->areaPayload($area, $types));
            }
            if ($do === 'sort') {
                $order = array_map('intval', (array) $request->postVar('IDs'));
                usort($elements, fn ($a, $b) => array_search((int) $a->ID, $order, true) <=> array_search((int) $b->ID, $order, true));
                $this->resort($elements);
                return $controller->json($this->areaPayload($area, $types));
            }
            return $controller->json(['error' => 'Unknown action'], 400);
        }
        return $controller->json($this->areaPayload($area, $types));
    }

    public function apiElement(HTTPRequest $request): HTTPResponse
    {
        $controller = $this->getOwner();
        $element = BaseElement::get()->byID((int) $request->param('ID'));
        if (!$element || !$element->canView()) {
            return $controller->json(['error' => 'Block not found'], 404);
        }
        if (!$request->isPOST()) {
            return $controller->json($this->elementPayload($element));
        }
        if (!$controller->checkToken($request)) {
            return $controller->json(['error' => 'Session expired, please reload'], 400);
        }
        $do = (string) $request->param('Do');
        if ($do === 'delete') {
            if (!$element->canDelete()) {
                return $controller->json(['error' => 'No permission to delete this block'], 403);
            }
            $area = $element->Parent();
            $element->doArchive();
            return $controller->json(['deleted' => (int) $element->ID]);
        }
        if ($do === 'publish') {
            if (!$element->hasExtension(Versioned::class) || !$element->canPublish()) {
                return $controller->json(['error' => 'No permission to publish this block'], 403);
            }
            $element->publishRecursive();
            $element = BaseElement::get()->byID($element->ID);
            return $controller->json(['message' => 'Published'] + $this->elementPayload($element));
        }
        if ($do === 'duplicate') {
            if (!$element->canCreate(null, ['Parent' => $element->Parent()])) {
                return $controller->json(['error' => 'No permission to add blocks'], 403);
            }
            $copy = $element->duplicate();
            $elements = $element->Parent()->Elements()->toArray();
            $elements = array_values(array_filter($elements, fn ($e) => (int) $e->ID !== (int) $copy->ID));
            $index = array_search((int) $element->ID, array_map(fn ($e) => (int) $e->ID, $elements), true);
            array_splice($elements, $index + 1, 0, [$copy]);
            $this->resort($elements);
            return $controller->json(['added' => (int) $copy->ID]);
        }
        if (!$element->canEdit()) {
            return $controller->json(['error' => 'No permission to edit this block'], 403);
        }
        $form = $controller->dataForm($element, $element->getCMSFields(), 'Element' . $element->ID);
        $result = $controller->submitForm($request, $form, $element);
        if (!$result->isValid()) {
            return $controller->json(['errors' => FormSchema::singleton()->getErrors($result)] + $this->elementPayload($element, $form), 422);
        }
        $element = BaseElement::get()->byID($element->ID);
        return $controller->json(['message' => 'Saved'] + $this->elementPayload($element));
    }

    /**
     * Block type list for the "add" menu.
     *
     * @param list<class-string<BaseElement>> $classes
     * @return list<array{class: string, title: string, icon: string}>
     */
    public static function typeList(array $classes): array
    {
        $types = [];
        foreach ($classes as $class) {
            $singleton = BaseElement::singleton($class);
            $types[] = [
                'class' => $class,
                'title' => (string) $singleton->getType(),
                'icon' => (string) Config::inst()->get($class, 'icon'),
                'description' => (string) $singleton->i18n_classDescription(),
            ];
        }
        return $types;
    }

    /**
     * @param list<BaseElement> $elements in the new order
     */
    private function resort(array $elements): void
    {
        foreach (array_values($elements) as $i => $element) {
            if ((int) $element->Sort !== $i + 1) {
                $element->Sort = $i + 1;
                $element->write();
            }
        }
    }

    /**
     * @param list<string> $types
     * @return array<string, mixed>
     */
    private function areaPayload(ElementalArea $area, array $types): array
    {
        $elements = [];
        foreach ($area->Elements() as $element) {
            $elements[] = $this->summary($element);
        }
        return ['areaId' => (int) $area->ID, 'elements' => $elements, 'types' => self::typeList($types)];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(BaseElement $element): array
    {
        $state = 'published';
        if ($element->hasExtension(Versioned::class)) {
            $state = $element->isOnDraftOnly() ? 'draft' : ($element->isModifiedOnDraft() ? 'modified' : 'published');
        }
        $summary = trim(preg_replace('/\s+/', ' ', strip_tags((string) $element->getSummary())));
        return [
            'id' => (int) $element->ID,
            'className' => $element->ClassName,
            'type' => (string) $element->getType(),
            'icon' => (string) $element->config()->get('icon'),
            'title' => (string) $element->Title,
            'summary' => mb_strimwidth($summary, 0, 140, '…'),
            'state' => $state,
            'canEdit' => (bool) $element->canEdit(),
            'canDelete' => (bool) $element->canDelete(),
            'canPublish' => $element->hasExtension(Versioned::class) && $element->canPublish(),
            // Field edited directly in the document flow (text blocks).
            'inline' => $element->config()->get('admin_light_inline') ?: null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function elementPayload(BaseElement $element, $form = null): array
    {
        $controller = $this->getOwner();
        $form ??= $controller->dataForm($element, $element->getCMSFields(), 'Element' . $element->ID);
        return ['element' => $this->summary($element), 'fields' => $controller->schema($form)];
    }
}
