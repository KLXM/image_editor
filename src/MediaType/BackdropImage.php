<?php

namespace Klxm\ImageEditor\MediaType;

use Intervention\Image\Format;
use Klxm\ImageEditor\Adjust;
use Klxm\ImageEditor\ImageEditor;
use Override;
use Redaxo\Core\MediaManager\AsMediaType;
use Redaxo\Core\MediaManager\MediaContext;
use Redaxo\Core\MediaManager\MediaType;

use function in_array;

use const PATHINFO_EXTENSION;

/**
 * Blurred background for an image shown whole in a larger frame ("Ganzes Bild" with background "Unscharfes Bild"):
 * a tiny, strongly blurred version that the browser stretches smoothly – a few hundred bytes instead of a second photo.
 */
#[AsMediaType('image_editor_backdrop')]
final readonly class BackdropImage implements MediaType
{
    public const int WIDTH = 48;

    #[Override]
    public function process(MediaContext $context): void
    {
        $ext = strtolower(pathinfo($context->filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'avif'], true)) {
            return;
        }
        ImageEditor::useEdited($context);
        $img = $context->image;
        $img->scaleDown(width: self::WIDTH);
        if ('' !== $fx = ImageEditor::fx($context->filename)) {
            Adjust::apply($img, $fx);
        }
        $img->blur(4);
        $img->fillTransparentAreas('ffffff');
        $context->response->setFormat(Format::JPEG)->setQuality(70);
    }
}
