<?php

namespace Klxm\ImageEditor;

use Klxm\Fluid\Extension\AsFluidDialog;
use Redaxo\Core\Security\User;
use Redaxo\Core\Translation\I18n;

/**
 * Anbindung an fluid (optional): Bilder auf der Website und in Medienfeldern bearbeiten. Ohne fluid wird das Attribut
 * nie gelesen – die Klasse braucht keine Klasse von fluid. Vertrag siehe Klxm\Fluid\Extension\AsFluidDialog.
 */
#[AsFluidDialog('image_editor', targets: ['image'])]
final class FluidDialog
{
    /** @return array<string, mixed> */
    public static function config(User $user): array
    {
        $addon = ImageEditorAddon::instance();

        return ImageEditorAddon::config() + [
            'script' => $addon->getAssetsUrl('fluid-dialog.js') . '?v=' . (string) @filemtime($addon->getAssetsPath('fluid-dialog.js')),
            'texts' => ImageEditorAddon::texts(),
            'actions' => [
                ['key' => 'edit', 'label' => I18n::rawMsg('image_editor_fluid_edit'), 'hint' => I18n::rawMsg('image_editor_fluid_edit_hint'), 'icon' => 'fa-solid fa-crop-simple', 'symbol' => '✎'],
                ['key' => 'adjust', 'label' => I18n::rawMsg('image_editor_fluid_adjust'), 'hint' => I18n::rawMsg('image_editor_fluid_adjust_hint'), 'icon' => 'fa-solid fa-sliders', 'symbol' => '◐'],
                ['key' => 'crop', 'label' => I18n::rawMsg('image_editor_fluid_crop'), 'hint' => I18n::rawMsg('image_editor_fluid_crop_hint'), 'icon' => 'fa-solid fa-crop', 'symbol' => '⬚', 'needs' => 'ratio'],
            ],
        ];
    }

    /** Vorschau so, wie das Bild auf der Website erscheint (mit Bearbeitung) */
    public static function thumb(string $file, int $width): string
    {
        return ImageEditor::url($file, $width);
    }
}
