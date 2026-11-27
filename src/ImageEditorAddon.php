<?php

namespace Klxm\ImageEditor;

use Override;
use Redaxo\Core\Addon\Addon;
use Redaxo\Core\Core;
use Redaxo\Core\Database\Column;
use Redaxo\Core\Database\Table;
use Redaxo\Core\ExtensionPoint\Extension;
use Redaxo\Core\Filesystem\Url;
use Redaxo\Core\Http\Request;
use Redaxo\Core\MediaPool\ExtensionPoint\MediaDeleted;
use Redaxo\Core\MediaPool\ExtensionPoint\MediaDetailSidebar;
use Redaxo\Core\MediaPool\ExtensionPoint\MediaUpdated;
use Redaxo\Core\MediaPool\Media;
use Redaxo\Core\Translation\I18n;
use Redaxo\Core\View\Asset;

use function Redaxo\Core\View\escape;

final class ImageEditorAddon extends Addon
{
    #[Override]
    public function install(): void
    {
        // Schritte der Bearbeitung je Medium (JSON) – das Original bleibt unverändert
        Table::get('rex_media')->ensureColumn(new Column(ImageEditor::COLUMN, 'text', true))->alter();
    }

    #[Override]
    public function boot(): void
    {
        // Original ersetzt (andere Maße) oder gelöscht: Bearbeitung passt nicht mehr
        Extension::register(MediaUpdated::class, static function (MediaUpdated $ep): void {
            $media = $ep->media;
            $orig = ImageEditor::stored($media->fileName)['orig'] ?? null;
            if ($orig && !\in_array([$media->width, $media->height], [[$orig['w'], $orig['h']], [$orig['h'], $orig['w']]], true)) {
                ImageEditor::forget($media->fileName);
            }
        });
        Extension::register(MediaDeleted::class, static fn (MediaDeleted $ep) => ImageEditor::forget($ep->media->fileName));

        // Skript auf allen Seiten des Backends: die Detailansicht des Medienpools öffnet auch als Overlay über anderen Seiten
        if (Core::isBackend() && Core::getUser()) {
            self::assets();
        }
        if (Core::isBackend() && str_starts_with(Request::get('page', 'string'), 'mediapool')) {
            Extension::register(MediaDetailSidebar::class, static function (MediaDetailSidebar $ep): string {
                // Bearbeitbare Bilder: unsere Vorschau (mit Fokuspunkt) ersetzt die des Medienpools – keine doppelte Vorschau
                $panel = self::sidebar($ep->media->fileName);

                return str_contains($panel, 'data-image-editor=') ? $panel : (string) $ep->subject . $panel;
            });
        }
    }

    /** CSS und Skript des Editors einbinden (Backend) */
    public static function assets(): void
    {
        $addon = self::instance();
        Asset::addCssFile($addon->getAssetsUrl('image-editor.css'));
        Asset::addJsFile($addon->getAssetsUrl('image-editor.js'));
        // Texte der Oberfläche für das Skript (rex.image_editor_i18n)
        Asset::setJsProperty('image_editor_i18n', self::texts());
    }

    /**
     * Wörterbuch für die Oberfläche: deutscher Text → Text in der Sprache des Benutzers (Schlüssel image_editor_ui_* aus
     * lang/de_de.lang). Das Skript und ImageEdit::t() nutzen den deutschen Text als Schlüssel und als Ersatz.
     *
     * @return array<string, string>
     */
    public static function texts(): array
    {
        static $cache = [];
        $locale = I18n::getLocale();
        if (isset($cache[$locale])) {
            return $cache[$locale];
        }
        $out = [];
        foreach (file(self::instance()->getPath('lang/de_de.lang'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('~^(image_editor_ui_\w+)\s*=\s*(.*)$~', $line, $m)) {
                $out[trim($m[2])] = I18n::rawMsg($m[1]);
            }
        }

        return $cache[$locale] = $out;
    }

    /**
     * Angaben für das Skript (window.ImageEditor): API-Adresse mit CSRF-Token, Stylesheet.
     * Andere Addons (z. B. fluid) geben das per config() an ihr Skript weiter.
     *
     * @return array{api: string, css: string, js: string}
     */
    public static function config(): array
    {
        $addon = self::instance();
        return [
            // im selben Bereich aufrufen, in dem das Token entsteht: Backend (Seite Medienpool) bzw. Website (Api ist „published“)
            'api' => Core::isBackend()
                ? Url::backendController(['page' => 'mediapool/media'] + Api::getUrlParams())
                : Url::frontendController(Api::getUrlParams()),
            'css' => $addon->getAssetsUrl('image-editor.css') . '?v=' . self::version('image-editor.css'),
            'js' => $addon->getAssetsUrl('image-editor.js') . '?v=' . self::version('image-editor.js'),
        ];
    }

    /** Werkzeugleiste in der Detailansicht des Medienpools */
    private static function sidebar(string $file): string
    {
        $media = Media::get($file);
        if (!$media || !str_starts_with((string) $media->type, 'image/')) {
            return '';
        }
        $why = ImageEditor::editable($media);
        $info = $why ? null : ImageEditor::info($file);
        $config = json_encode(['file' => $file] + self::config(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $h = '<section class="image-editor-panel"><h3 class="image-editor-panel__title"><i class="rex-icon fa-solid fa-crop-simple" aria-hidden="true"></i> ' . I18n::msg('image_editor_panel_title') . '</h3><div class="image-editor-panel__body">';
        if ($why) {
            return $h . '<p class="ie-help">' . escape($why) . '</p></div></section>';
        }
        $h .= '<div class="image-editor-box" data-image-editor="' . escape($config) . '">'
            . '<p class="image-editor-preview"><img src="' . escape($info['url']) . '" alt="" loading="lazy"></p>'
            . '<p class="ie-help" data-image-editor-state>' . I18n::msg('image_editor_loading') . '</p>'
            . '</div>';

        return $h . '</div></section>';
    }

    private static function version(string $file): string
    {
        $path = self::instance()->getPath('assets/' . $file);

        return is_file($path) ? substr(md5((string) filemtime($path)), 0, 8) : '0';
    }
}
