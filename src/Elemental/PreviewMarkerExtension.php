<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Elemental;

use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Model\List\ArrayList;

/**
 * In the CMS preview (?CMSPreview=1), puts an empty
 * <template data-al-element="ID"> before every block, so the preview pane knows
 * which element is which block whatever the theme's holder markup is (classes,
 * ids and anchors are the theme's business). A click in the preview then opens
 * the block in the editor, and working on a block highlights it there.
 *
 * @extends Extension<\DNADesign\Elemental\Models\ElementalArea>
 */
class PreviewMarkerExtension extends Extension
{
    protected function updateElementControllers(ArrayList $controllers): void
    {
        if (!Controller::curr()?->getRequest()->getVar('CMSPreview')) {
            return;
        }
        $items = $controllers->toArray();
        while ($controllers->count()) {
            $controllers->pop();
        }
        foreach ($items as $controller) {
            $controllers->push(PreviewMarker::create((int) $controller->getElement()->ID));
            $controllers->push($controller);
        }
    }
}
