<?php

declare(strict_types=1);

namespace Atwx\AdminLight\Elemental;

use SilverStripe\Model\ModelData;

/**
 * The marker PreviewMarkerExtension puts before a block in the CMS preview.
 */
class PreviewMarker extends ModelData
{
    public function __construct(private readonly int $elementID)
    {
        parent::__construct();
    }

    public function forTemplate(): string
    {
        return sprintf('<template data-al-element="%d"></template>', $this->elementID);
    }
}
