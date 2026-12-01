<?php

/**
 * image_editor für REDAXO 5 – Bilder zerstörungsfrei bearbeiten, Fokuspunkt, Zuschnitte je Format (aus KLXM Studio, MIT).
 *
 * @var rex_addon $this
 */

use Klxm\ImageEditor\Focus;
use Klxm\ImageEditor\ImageEditor;
use Klxm\ImageEditor\MediaplaceWidget;
use Klxm\ImageEditor\Texts;

rex_media_manager::addEffect(rex_effect_image_editor::class);

// Ohne das AddOn focuspoint: dessen Effekt und Klassen bereitstellen (Typen, media_srcset und builder laufen weiter)
if (Focus::replacesFocuspoint()) {
    require_once __DIR__ . '/compat/effect_abstract_focuspoint.php';
    require_once __DIR__ . '/compat/effect_focuspoint_fit.php';
    require_once __DIR__ . '/compat/FocuspointMedia.php';
    rex_media_manager::addEffect(rex_effect_focuspoint_fit::class);
}

// Bearbeitete Fassung in allen Media-Manager-Typen als Quelle (Ausnahmen: Einstellung exclude_types, z. B. Downloads)
rex_extension::register('MEDIA_MANAGER_INIT', static function (rex_extension_point $ep): void {
    $manager = $ep->getSubject();
    $type = (string) $ep->getParam('type', '');
    if ($manager instanceof rex_media_manager && !in_array($type, (array) rex_config::get('image_editor', 'exclude_types', []), true)) {
        ImageEditor::useEdited($manager->getMedia());
    }
    if ($manager instanceof rex_media_manager) {
        ImageEditor::splitCache($manager, $type);
    }
});

// Format und Breite aus dem Namen (image_editor__16x9__640). LATE, weil media_srcset jede „typ__breite“-Anfrage auf die
// Effekte des Grundtyps setzt – für image_editor entscheidet dieses AddOn.
rex_extension::register('MEDIA_MANAGER_FILTERSET', static function (rex_extension_point $ep) {
    return ImageEditor::filterset((string) $ep->getParam('rex_media_type'), rex_media_manager::getMediaFile()) ?? $ep->getSubject();
}, rex_extension::LATE);

// Anpassung (Effekte, Helligkeit …) auch in allen anderen Typen: nach deren Effekten, vor der Formatwahl. LATE, damit die
// Effekte der Sets (media_srcset, builder) schon feststehen.
rex_extension::register('MEDIA_MANAGER_FILTERSET', static function (rex_extension_point $ep): array {
    return ImageEditor::withAdjust((array) $ep->getSubject(), (string) $ep->getParam('rex_media_type'), rex_media_manager::getMediaFile());
}, rex_extension::LATE);

// Datei ersetzt: am Inhalt erkannt (auch bei gleichen Maßen)
rex_extension::register('MEDIA_UPDATED', static fn (rex_extension_point $ep) => ImageEditor::sourceChanged((string) $ep->getParam('filename')));
rex_extension::register('MEDIA_DELETED', static fn (rex_extension_point $ep) => ImageEditor::forget((string) $ep->getParam('filename')));

// MediaPlace: Werkzeuge an der Vorschau (ein Bild, ein Ort); ältere Fassungen ohne diesen Punkt bekommen ein Feld
rex_extension::register('MEDIAPLACE_DETAIL_PREVIEW', static function (rex_extension_point $ep): string {
    $html = ImageEditor::mediaplacePreview((string) $ep->getParam('filename'));

    return '' !== $html ? $html : (string) $ep->getSubject();
});
rex_extension::register('MEDIAPLACE_WIDGET_TYPES', static function (rex_extension_point $ep): array {
    $types = $ep->getSubject();
    $types['image_editor'] = [
        'label' => 'Bild bearbeiten (image_editor)',
        'class' => MediaplaceWidget::class,
        'fragment' => 'image_editor/mediaplace.php',
    ];

    return $types;
});

rex_extension::register('MEDIAPLACE_DETAIL_TOOLS', static function (rex_extension_point $ep): string {
    $file = (string) $ep->getParam('filename');

    return (string) $ep->getSubject() . ('' !== ImageEditor::box($file) ? '<div class="image-editor-box image-editor-box--compact image-editor-tools" data-image-editor-tools="' . rex_escape($file) . '"></div>' : ImageEditor::logoBox($file));
});

if (rex::isBackend() && rex::getUser()) {
    // media_negotiator nachträglich installiert oder entfernt: Typen angleichen
    if ($this->getConfig('negotiator') !== rex_addon::get('media_negotiator')->isAvailable()) {
        ImageEditor::syncTypes();
    }
    ImageEditor::ensureMediaplaceField();
    // überall im Backend: MediaPlace und der Medienpool öffnen sich auch über anderen Seiten
    rex_view::addCssFile($this->getAssetsUrl('image-editor.css'));
    rex_view::addJsFile($this->getAssetsUrl('image-editor.js'));
    rex_view::setJsProperty('image_editor_i18n', Texts::all());

    rex_extension::register('MEDIA_DETAIL_SIDEBAR', static function (rex_extension_point $ep): string {
        // bearbeitbare Bilder: unsere Vorschau (mit Fokuspunkt) ersetzt die des Medienpools
        $panel = ImageEditor::sidebar((string) $ep->getParam('filename'));

        return str_contains($panel, 'image-editor-preview') ? $panel : (string) $ep->getSubject() . $panel;
    });
}
