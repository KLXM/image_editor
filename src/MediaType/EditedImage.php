<?php

namespace Klxm\ImageEditor\MediaType;

use Klxm\ImageEditor\Adjust;
use Klxm\ImageEditor\ImageEditor;
use Override;
use Redaxo\Core\MediaManager\AsMediaType;
use Redaxo\Core\MediaManager\MediaContext;
use Redaxo\Core\MediaManager\MediaType;
use Redaxo\Core\MediaManager\NegotiatesFormat;

/**
 * Edited version (if any) in one width, WebP by browser. image_editor = full size.
 * Non-editable files (SVG, GIF …) and images without edits are delivered unchanged or only downscaled.
 */
#[AsMediaType('image_editor', maxWidth: 0)]
#[AsMediaType('image_editor_320', maxWidth: 320)]
#[AsMediaType('image_editor_480', maxWidth: 480)]
#[AsMediaType('image_editor_640', maxWidth: 640)]
#[AsMediaType('image_editor_800', maxWidth: 800)]
#[AsMediaType('image_editor_960', maxWidth: 960)]
#[AsMediaType('image_editor_1280', maxWidth: 1280)]
#[AsMediaType('image_editor_1600', maxWidth: 1600)]
#[AsMediaType('image_editor_1920', maxWidth: 1920)]
#[AsMediaType('image_editor_2560', maxWidth: 2560)]
#[AsMediaType('image_editor_base', maxWidth: 1600, adjust: false)]   // preview in the "Adjust" dialog: without adjustment
final readonly class EditedImage implements MediaType, NegotiatesFormat
{
    public function __construct(
        private int $maxWidth,
        private bool $adjust = true,
    ) {}

    #[Override]
    public function process(MediaContext $context): void
    {
        $ext = strtolower(pathinfo($context->filename, PATHINFO_EXTENSION));
        if (\in_array($ext, ['svg', 'gif'], true)) {
            return;   // deliver unchanged
        }
        ImageEditor::useEdited($context);
        $fx = $this->adjust ? ImageEditor::fx($context->filename) : '';
        if ($this->maxWidth > 0) {
            $context->image->scaleDown(width: $this->maxWidth);
        } elseif ('' === $fx) {
            return;   // full size without adjustment: let the file be delivered unchanged
        }
        // adjust (effects, saturation …) after downscaling – fast and the same for every size
        if ('' !== $fx) {
            Adjust::apply($context->image, $fx);
        }
    }

    #[Override]
    public function negotiableFormats(): array
    {
        return ImageEditor::$formats;
    }
}
