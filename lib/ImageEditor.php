<?php

namespace Klxm\ImageEditor;

use GdImage;
use rex;
use rex_file;
use rex_managed_media;
use rex_media;
use rex_media_cache;
use rex_media_manager;
use rex_path;
use rex_sql;
use RuntimeException;

use function in_array;
use function is_array;
use function is_file;

/**
 * Bilder zerstörungsfrei bearbeiten: Zuschneiden, Drehen, Spiegeln, Ausrichten, Entzerren (Rechnung: ImageEdit, aus KLXM Studio).
 *
 *  - Das Original im Medienpool bleibt unverändert. Gespeichert werden nur die Schritte (Spalte rex_media.image_editor,
 *    JSON {"ops": {…}, "orig": {"w","h"}, "at": Zeitstempel}). Daraus entsteht eine bearbeitete Fassung im Datenordner des
 *    Addons (data/addons/image_editor/master/{datei}.jpg|png) – nicht öffentlich.
 *  - Ausgabe über den Media Manager: Typen image_editor (volle Größe), image_editor_{breite} (320 … 2560, WebP) und
 *    image_editor_{a}x{b}_{breite} (Format) – sie stehen nicht in der Typen-Liste, das AddOn liefert die Effekte
 *    (MEDIA_MANAGER_FILTERSET). In eigenen Typen: Effekt „Bildeditor (bearbeitete Fassung)“ an erster Stelle.
 *  - Andere Addons: ImageEditor::url($datei, $breite) und ::srcset($datei) liefern die Adressen (mit Zeitstempel der
 *    Bearbeitung, damit Browser nach dem Speichern die neue Fassung laden).
 */
final class ImageEditor
{
    public const COLUMN = 'image_editor';
    /** Breiten der Media-Manager-Typen image_editor_{w} */
    public const WIDTHS = [320, 480, 640, 800, 960, 1280, 1600, 1920, 2560];
    /** Bildformate mit eigenem Ausschnitt (Media-Manager-Typen image_editor_{a}x{b}_{w}, MediaType\RatioImage) */
    public const RATIOS = ['16:9', '16:10', '21:9', '3:2', '4:3', '1:1', '4:5', '3:4'];

    /** Formate mit eigenem Ausschnitt; original = Seitenverhältnis des Bildes */
    public const CROPS = ['original', ...self::RATIOS];

    /** Vorschaubild für soziale Netzwerke: 1200 × 630, JPEG */
    public const SHARE_RATIO = '40:21';

    /** Format zu Maßen oder Anteilen, z. B. 1600 × 900 => 16:9 (null = kein bekanntes Format) */
    public static function ratioOf(int $w, int $h): ?string
    {
        foreach ([...self::RATIOS, self::SHARE_RATIO] as $ratio) {
            [$a, $b] = array_map('intval', explode(':', $ratio));
            if ($w > 0 && $h > 0 && $w * $b === $h * $a) {
                return $ratio;
            }
        }

        return null;
    }

    /** @return array<string, mixed> gespeicherte Angaben ({ops, orig, fx, fit, crops, at}) */
    public static function stored(string $file): array
    {
        $row = rex_sql::factory()->getArray('SELECT ' . self::COLUMN . ' AS e FROM ' . rex::getTable('media') . ' WHERE filename = ?', [$file]);
        $e = json_decode((string) ($row[0]['e'] ?? ''), true);

        return is_array($e) ? $e : [];
    }

    /** @return array<string, mixed> Schritte der Bearbeitung ([] = keine) */
    public static function ops(string $file): array
    {
        return ImageEdit::normalize(self::stored($file)['ops'] ?? []) ?? [];
    }

    public static function isEdited(string $file): bool
    {
        return [] !== self::ops($file) && null !== self::master($file);
    }

    /** Pfad der bearbeiteten Fassung oder null */
    public static function master(string $file): ?string
    {
        foreach (['jpg', 'png'] as $ext) {
            $path = rex_path::addonData('image_editor', 'master/' . $file . '.' . $ext);
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Hinweis, warum ein Medium nicht bearbeitet werden kann – oder null */
    public static function editable(rex_media $media): ?string
    {
        return ImageEdit::editable(['mime' => (string) $media->getType(), 'original_name' => $media->getFileName()]);
    }

    /** Media-Manager-Typ: Quelle auf die bearbeitete Fassung umstellen (für eigene Typen im Projekt) */
    public static function useEdited(rex_managed_media $media): void
    {
        if ($master = self::master($media->getMediaFilename())) {
            $media->setSourcePath($master);
        }
    }

    /**
     * Adresse eines Media-Manager-Typs mit Zeitstempel der Bearbeitung. Die Typen image_editor_* gibt es nicht in der
     * Datenbank (MEDIA_MANAGER_FILTERSET), deshalb hängt der Media Manager keinen „buster“ an – das macht diese Methode.
     */
    private static function mmUrl(string $type, string $file, int $at): string
    {
        $url = rex_media_manager::getUrl($type, $file, $at, false);

        return str_contains($url, 'buster=') ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'buster=' . $at;
    }

    /**
     * Adresse in einer Breite (image_editor__{w}; 0 = volle Größe). Mit $ratio (z. B. '16:9'): Bild in diesem Format –
     * eigener Ausschnitt, sonst um den Fokuspunkt (image_editor__{a}x{b}__{w}). Es gibt dafür nur den Typ image_editor.
     */
    public static function url(string $file, int $width = 1280, ?string $ratio = null): string
    {
        $type = 'image_editor';
        if (null !== $ratio && in_array($ratio, self::CROPS, true)) {
            $type .= '__' . str_replace(':', 'x', $ratio);
            $width = max(1, $width);
        }
        // Breite als „typ__breite“ (wie media_srcset): Effekte des Grundtyps, Breite aus dem Namen (filterset())
        if ($width > 0) {
            $w = self::WIDTHS[0];
            foreach (self::WIDTHS as $candidate) {
                $w = $candidate;
                if ($candidate >= $width) {
                    break;
                }
            }
            $type .= '__' . $w;
        }

        return self::mmUrl($type, $file, self::version($file));
    }

    public static function shareUrl(string $file): string
    {
        return self::mmUrl('image_editor_share', $file, self::version($file));
    }

    public static function backdropUrl(string $file): string
    {
        return self::mmUrl('image_editor_backdrop', $file, self::version($file));
    }

    /** Versionskennung der Ausgabe: ändert sich mit Datei, Bearbeitung, Ausschnitten und Fokuspunkt (Browser-Cache) */
    private static function version(string $file): int
    {
        return (int) crc32(json_encode(self::stored($file)) . '|' . json_encode(Focus::get($file)) . '|' . (int) rex_media::get($file)?->getUpdateDate());
    }

    /** srcset über alle Breiten (bis zur Breite der bearbeiteten Fassung bzw. des Ausschnitts) */
    public static function srcset(string $file, ?string $ratio = null): string
    {
        [$w] = self::size($file, $ratio);
        $out = [];
        // Stufen bis zur Quellbreite; die nächstgrößere Stufe liefert die Quelle selbst (nie vergrößert) und steht mit der
        // tatsächlichen Breite im srcset – so ist auch die volle Auflösung erreichbar und jeder Descriptor stimmt
        foreach (self::WIDTHS as $width) {
            $out[] = self::url($file, $width, $ratio) . ' ' . min($width, $w ?: $width) . 'w';
            if ($w > 0 && $width >= $w) {
                break;
            }
        }

        return implode(', ', $out);
    }

    /** @return array{int, int} Breite und Höhe der Ausgabe (bearbeitet oder Original; mit $ratio: des Ausschnitts) */
    public static function size(string $file, ?string $ratio = null): array
    {
        $media = rex_media::get($file);
        if (!$media) {
            return [0, 0];
        }
        $ops = self::ops($file);
        $size = [] === $ops || !$media->getWidth() || !$media->getHeight()
            ? [(int) $media->getWidth(), (int) $media->getHeight()]
            : ImageEdit::outputSize($media->getWidth(), $media->getHeight(), $ops);
        if (null !== $ratio && in_array($ratio, self::CROPS, true) && $size[0] > 0 && $size[1] > 0) {
            [, , $w, $h] = self::cropBox($file, $ratio, $size[0], $size[1]);

            return [$w, $h];
        }

        return $size;
    }

    /** @return array<string, array{x: float, y: float, w: float, h: float}> eigene Ausschnitte je Format (Anteile 0–1) */
    public static function crops(string $file): array
    {
        $c = self::stored($file)['crops'] ?? [];

        return is_array($c) ? array_filter($c, static fn ($r, $k) => in_array($k, [...self::CROPS, self::SHARE_RATIO], true) && is_array($r), ARRAY_FILTER_USE_BOTH) : [];
    }

    /**
     * Ausschnitt in Pixeln für ein Format auf einem Bild der Größe $W × $H: eigener Ausschnitt (genau im Seitenverhältnis),
     * sonst so groß wie möglich um den Fokuspunkt.
     *
     * @return array{int, int, int, int} x, y, Breite, Höhe
     */
    public static function cropBox(string $file, string $ratio, int $W, int $H): array
    {
        [$a, $b] = 'original' === $ratio ? [$W, $H] : array_map('intval', explode(':', $ratio)) + [1, 1];
        $ar = $a > 0 && $b > 0 ? $a / $b : 1;
        $c = self::crops($file)[$ratio] ?? null;
        if (null !== $c) {
            $w = max(1, (int) round($c['w'] * $W));
            $h = (int) round($w / $ar);
            if ($h > $H) {
                $h = $H;
                $w = (int) round($h * $ar);
            }
            $x = (int) round(min(max(0, $c['x']) * $W, $W - $w));
            $y = (int) round(min(max(0, $c['y']) * $H, $H - $h));

            return [max(0, $x), max(0, $y), min($w, $W), min($h, $H)];
        }
        // automatisch: größtes Rechteck im Format, Mitte möglichst auf dem Fokuspunkt
        $w = $W;
        $h = (int) round($W / $ar);
        if ($h > $H) {
            $h = $H;
            $w = (int) round($H * $ar);
        }
        $f = self::focus($file);
        $x = (int) round(min(max(0, $f['x'] / 100 * $W - $w / 2), $W - $w));
        $y = (int) round(min(max(0, $f['y'] / 100 * $H - $h / 2), $H - $h));

        return [$x, $y, max(1, $w), max(1, $h)];
    }

    /**
     * Ausschnitt für ein Format festlegen ($rect = Anteile x, y, w, h zwischen 0 und 1 auf der bearbeiteten Fassung) oder
     * mit null entfernen (wieder automatisch um den Fokuspunkt).
     *
     * @return array<string, mixed> Angaben für den Editor (info())
     */
    public static function saveCrop(string $file, string $ratio, mixed $rect): array
    {
        $media = rex_media::get($file) ?? throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        if (!in_array($ratio, [...self::CROPS, self::SHARE_RATIO], true)) {
            throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_ratio'));
        }
        $data = self::stored($file);
        $crops = self::crops($file);
        unset($crops[$ratio]);
        if (is_array($rect)) {
            $f = static fn (string $k): float => round(max(0.0, min(1.0, (float) ($rect[$k] ?? 0))), 5);
            if ($f('w') <= 0 || $f('h') <= 0) {
                throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_crop'));
            }
            $crops[$ratio] = ['x' => $f('x'), 'y' => $f('y'), 'w' => $f('w'), 'h' => $f('h')];
        }
        unset($data['crops']);
        if ([] !== $crops) {
            $data['crops'] = $crops;
        }
        self::store($file, $data);

        return self::info($file);
    }

    /**
     * Bearbeitung speichern (leer = zurück zum Original) und die bearbeitete Fassung erzeugen.
     *
     * @return array<string, mixed> Angaben für den Editor (info())
     */
    public static function save(string $file, mixed $ops): array
    {
        $media = rex_media::get($file) ?? throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        $clean = ImageEdit::normalize($ops);
        if (null === $clean) {
            throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_edit'));
        }

        $before = self::ops($file);
        $beforeOrig = self::stored($file)['orig'] ?? null;
        // Ausschnitte je Format gelten für die bisherige Fassung – nur behalten, wenn sich an ihr nichts ändert
        $keep = array_intersect_key(self::stored($file), array_flip($clean == self::ops($file) ? ['fx', 'fit', 'crops', 'logo', 'logo_stack'] : ['fx', 'fit', 'logo', 'logo_stack']));
        $stored = null;
        if ([] !== $clean) {
            [$ow, $oh] = self::render($file, $clean);
            $stored = ['ops' => $clean, 'orig' => ['w' => $ow, 'h' => $oh]];
        } else {
            self::deleteMaster($file);
        }
        // Fokuspunkt mitnehmen: zurück ins Original, dann durch die neuen Schritte; liegt er außerhalb, entfällt er
        if ($clean != $before && null !== ($f = Focus::get($file))) {
            $dim = $stored['orig'] ?? $beforeOrig ?? ['w' => (int) $media->getWidth(), 'h' => (int) $media->getHeight()];
            $p = ImageEdit::mapPoint($f['x'] / 100, $f['y'] / 100, $dim['w'], $dim['h'], $before, true);
            $p = $p ? ImageEdit::mapPoint($p[0], $p[1], $dim['w'], $dim['h'], $clean) : null;
            Focus::set($file, $p ? ['x' => round($p[0] * 100, 1), 'y' => round($p[1] * 100, 1)] : null);
        }
        self::store($file, null !== $stored ? $stored + $keep : $keep);

        return self::info($file);
    }

    /**
     * Anpassen (Effekte, Sättigung, Helligkeit, Kontrast, Schärfe), Fokuspunkt und Einpassen speichern.
     *
     * @return array<string, mixed> Angaben für den Editor (info())
     */
    public static function saveAdjust(string $file, mixed $fx, mixed $focus, mixed $fit): array
    {
        $media = rex_media::get($file) ?? throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        $clean = Adjust::normalize($fx);
        if (null === $clean) {
            throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_adjust'));
        }
        $data = self::stored($file);
        unset($data['fx'], $data['focus'], $data['fit']);
        if ('' !== $clean) {
            $data['fx'] = $clean;
        }
        if ('cover' !== ($m = Adjust::fit($fit))) {
            $data['fit'] = $m;
        }
        self::store($file, $data);
        $f = Adjust::focus($focus);
        if (null !== $f && $f != self::focus($file)) {
            Focus::set($file, $f);
        }

        return self::info($file);
    }

    private static function deleteMaster(string $file): void
    {
        foreach (['jpg', 'png'] as $ext) {
            @unlink(rex_path::addonData('image_editor', 'master/' . $file . '.' . $ext));
        }
    }

    /**
     * Bearbeitete Fassung erzeugen.
     *
     * @param array<string, mixed> $ops
     * @return array{int, int} Maße des Originals (nach EXIF-Ausrichtung)
     */
    private static function render(string $file, array $ops): array
    {
        $src = rex_path::media($file);
        $mime = (string) (@getimagesize($src)['mime'] ?? '');
        $img = @imagecreatefromstring((string) file_get_contents($src));
        if (!$img instanceof GdImage) {
            throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_open'));
        }
        // EXIF-Ausrichtung (Fotos vom Telefon) vor den Schritten anwenden
        if ('image/jpeg' === $mime && \function_exists('exif_read_data')) {
            $exif = @exif_read_data($src);
            $img = ImageEdit::orient($img, (int) ($exif['Orientation'] ?? 1));
        }
        $size = [imagesx($img), imagesy($img)];
        $out = ImageEdit::apply($img, $ops);
        self::deleteMaster($file);
        $png = in_array($mime, ['image/png', 'image/webp'], true);
        $target = rex_path::addonData('image_editor', 'master/' . $file . '.' . ($png ? 'png' : 'jpg'));
        rex_file::put($target, '');
        if (!($png ? (imagesavealpha($out, true) && imagepng($out, $target, 6)) : imagejpeg($out, $target, 90))) {
            throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_save'));
        }

        return $size;
    }

    /** Datei im Medienpool ersetzt (am Inhalt erkannt): neu berechnen oder verwerfen, was nicht mehr passt */
    public static function sourceChanged(string $file): void
    {
        $data = self::stored($file);
        $path = rex_path::media($file);
        if ([] === $data || !isset($data['src']) || !is_file($path) || md5_file($path) === $data['src']) {
            return;
        }
        $size = @getimagesize($path);
        $same = is_array($size) && [$size[0], $size[1]] === ($data['dim'] ?? null);
        if ($same && isset($data['ops'])) {
            try {
                self::render($file, ImageEdit::normalize($data['ops']) ?? []);
            } catch (\Throwable) {
                $same = false;
            }
        }
        if (!$same) {
            // Fokuspunkt galt für die bearbeitete Fassung: zurück aufs Original rechnen
            if (isset($data['ops'], $data['orig']['w']) && null !== ($f = Focus::get($file))) {
                $p = ImageEdit::mapPoint($f['x'] / 100, $f['y'] / 100, (int) $data['orig']['w'], (int) $data['orig']['h'], ImageEdit::normalize($data['ops']) ?? [], true);
                Focus::set($file, $p ? ['x' => round($p[0] * 100, 1), 'y' => round($p[1] * 100, 1)] : null);
            }
            self::deleteMaster($file);
            unset($data['ops'], $data['orig'], $data['crops'], $data['logo']['box']);
        }
        self::store($file, $data);
    }

    /** Alles zurücksetzen (Bearbeitung, Anpassung, Ausschnitte). Der Fokuspunkt bleibt, umgerechnet aufs Original. */
    public static function reset(string $file): array
    {
        self::save($file, []);
        self::store($file, array_intersect_key(self::stored($file), ['logo' => 1, 'logo_stack' => 1]));

        return self::info($file);
    }

    /** @return array<string, mixed> Fokuspunkt setzen oder (null) entfernen */
    public static function saveFocus(string $file, mixed $focus): array
    {
        $media = rex_media::get($file) ?? throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        Focus::set($file, Adjust::focus($focus));
        rex_sql::factory()->setQuery('UPDATE ' . rex::getTable('media') . ' SET updatedate = ?, updateuser = ? WHERE filename = ?', [date(rex_sql::FORMAT_DATETIME), rex::getUser()?->getLogin() ?? 'image_editor', $file]);
        rex_media_cache::delete($file);
        rex_media_manager::deleteCache($file);

        return self::info($file);
    }

    /** @internal Logo-Einstellungen (Logo::save()), null = entfernen */
    /** @param array<string, mixed>|null|false $stack Werte für „Untereinander“; null entfernt sie, false lässt sie unverändert */
    public static function storeLogo(string $file, ?array $logo, array|null|false $stack = false): void
    {
        $data = self::stored($file);
        unset($data['logo']);
        if (false !== $stack) {
            unset($data['logo_stack']);
            if (null !== $stack) {
                $data['logo_stack'] = $stack;
            }
        }
        self::store($file, null !== $logo ? $data + ['logo' => $logo] : $data);
    }

    /** Angaben speichern (leer = Spalte leeren), Cache des Media Managers leeren */
    private static function store(string $file, array $data): void
    {
        unset($data['at'], $data['src'], $data['dim']);
        $data = array_filter($data, static fn ($v) => null !== $v && [] !== $v && '' !== $v);
        if ($data) {
            $path = rex_path::media($file);
            $size = @getimagesize($path);
            $data += ['at' => time(), 'src' => (string) @md5_file($path), 'dim' => is_array($size) ? [$size[0], $size[1]] : null];
        }
        rex_sql::factory()->setQuery('UPDATE ' . rex::getTable('media') . ' SET ' . self::COLUMN . ' = ?, updatedate = ?, updateuser = ? WHERE filename = ?', [$data ? json_encode($data, JSON_UNESCAPED_SLASHES) : null, date(rex_sql::FORMAT_DATETIME), rex::getUser()?->getLogin() ?? 'image_editor', $file]);
        rex_media_manager::deleteCache($file);
        rex_media_cache::delete($file);
    }

    /** Anpassung (kanonisch, '' = keine) */
    public static function fx(string $file): string
    {
        return Adjust::normalize(self::stored($file)['fx'] ?? '') ?? '';
    }

    /**
     * Fokuspunkt und Einpassen für die Ausgabe: style-Angaben für <img> (object-position/-fit) – leer = Standard des Kits.
     */
    public static function imgStyle(string $file): string
    {
        $d = self::stored($file);
        $css = [];
        if ($f = Focus::get($file)) {
            $css[] = 'object-position:' . $f['x'] . '% ' . $f['y'] . '%';
        }
        if ('contain' === Adjust::fit($d['fit'] ?? '')) {
            $css[] = 'object-fit:contain';
        }

        return implode(';', $css);
    }

    /**
     * Angaben für den Editor-Dialog (Format wie in KLXM Studio: url/original, Maße, edit …).
     *
     * @return array<string, mixed>
     */
    public static function info(string $file): array
    {
        $media = rex_media::get($file) ?? throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        $ops = self::ops($file);
        [$w, $h] = self::size($file);

        return [
            'file' => $file,
            'display' => '' !== $media->getTitle() ? $media->getTitle() : $file,
            'url' => self::url($file, 1280),
            'large' => self::url($file, 2560),
            'thumb' => self::url($file, 320),
            'base' => self::mmUrl('image_editor_base', $file, self::version($file)),
            'original' => $media->getUrl(),
            'width' => $w,
            'height' => $h,
            'original_size' => ['w' => (int) $media->getWidth(), 'h' => (int) $media->getHeight()],
            'edit' => [] !== $ops ? $ops : null,
            'fx' => self::fx($file),
            'fx_label' => Adjust::label(self::fx($file)),
            'focus' => self::focus($file),
            'focus_set' => null !== Focus::get($file),
            'fit' => Adjust::fit(self::stored($file)['fit'] ?? ''),
            'crops' => self::crops($file),
            'ratios' => self::CROPS,
            // Vorschau je Format (Medienpool: „Zuschnitte je Format“)
            'thumbs' => array_combine(self::CROPS, array_map(static fn (string $r) => self::url($file, 320, $r), self::CROPS)),
            'presets' => Adjust::presets(),
            'editable' => self::editable($media),
            'logo_set' => Logo::isSet($file),
            'pool' => false,
        ];
    }

    /** Bearbeitung entfernen, wenn das Original im Medienpool ersetzt oder gelöscht wird */
    public static function forget(string $file): void
    {
        self::deleteMaster($file);
        rex_sql::factory()->setQuery('UPDATE ' . rex::getTable('media') . ' SET ' . self::COLUMN . ' = NULL WHERE filename = ?', [$file]);
    }

    // ------------------------------------------------------------------ REDAXO 5: Media Manager, Medienpool, Module

    /** Grundtypen in der Typen-Liste des Media Managers: Name => [Format, Breite, Anpassung, Beschreibung] */
    public static function types(): array
    {
        $types = [
            'image_editor' => ['', 0, 'yes', 'Bildeditor: bearbeitete Fassung, volle Größe'],
            'image_editor_base' => ['', 1600, 'no', 'Bildeditor: Vorschau ohne Anpassung (Dialog)'],
            // nur die bearbeitete Fassung, ohne Formatumwandlung – als Vorverarbeitung für andere Typen (media_srcset: chain)
            'image_editor_edit' => ['', 0, 'yes', 'Bildeditor: nur bearbeitete Fassung (Vorverarbeitung, z. B. media_srcset „chain“)'],
        ];
        $types['image_editor_share'] = [self::SHARE_RATIO, 1200, 'yes', 'Bildeditor: Vorschaubild für soziale Netzwerke (1200 × 630, JPEG)'];
        $types['image_editor_backdrop'] = ['', 48, 'yes', 'Bildeditor: unscharfer Hintergrund (JPEG)'];

        return $types;
    }

    /** @return list<string> frühere Typen je Format; ihre Adressen gelten weiter (filterset()) */
    public static function formerTypes(): array
    {
        return array_map(static fn (string $r): string => 'image_editor_' . str_replace(':', 'x', $r), self::CROPS);
    }

    /**
     * Typ-Name zerlegen: image_editor__640, image_editor__16x9__640, image_editor_base__640 und die früheren
     * image_editor_16x9, image_editor_16x9__640.
     *
     * @return array{base: string, ratio: string, width: int, former: bool}|null
     */
    public static function parseType(string $type): ?array
    {
        $formats = implode('|', array_map(static fn (string $r): string => str_replace(':', 'x', $r), self::CROPS));
        if (1 !== preg_match('/^image_editor(?:(?<base>_base)(?:__(?<bw>\d+))?|(?<sep>__?)(?<ratio>' . $formats . ')(?:__(?<rw>\d+))?|__(?<w>\d+))$/', $type, $m)) {
            return null;
        }
        $ratio = $m['ratio'] ?? '';
        $width = (int) ('' !== ($m['bw'] ?? '') ? $m['bw'] : ('' !== ($m['rw'] ?? '') ? $m['rw'] : ($m['w'] ?? 0)));
        if ('' !== ($m['base'] ?? '') && 0 === $width) {
            return null;   // der Grundtyp selbst steht in der Datenbank
        }

        return ['base' => 'image_editor' . ($m['base'] ?? ''), 'ratio' => str_replace('x', ':', $ratio), 'width' => $width, 'former' => '_' === ($m['sep'] ?? '')];
    }

    /** Frühere Typen (image_editor_16x9 …): media_negotiator kennt sie nicht, der Cache muss trotzdem je Format getrennt sein */
    public static function splitCache(rex_media_manager $manager, string $type): void
    {
        $helper = 'FriendsOfRedaxo\\MediaNegotiator\\Helper';
        if (true === (self::parseType($type)['former'] ?? false) && \rex_addon::get('media_negotiator')->isAvailable() && class_exists($helper)) {
            $manager->setCachePath($manager->getCachePath() . 'ie-' . $helper::getRequestOutputFormat() . '-');
        }
    }

    /**
     * Typen anlegen bzw. angleichen (Installation, Update, media_negotiator nachträglich installiert): Effekt
     * „Bildeditor“, danach media_negotiator (AVIF/WebP je nach Browser) – ohne media_negotiator WebP.
     */
    public static function syncTypes(): void
    {
        $negotiator = \rex_addon::get('media_negotiator')->isAvailable();
        $sql = rex_sql::factory();
        foreach (self::types() as $name => [$ratio, $width, $adjust, $desc]) {
            $id = (int) ($sql->getArray('SELECT id FROM ' . rex::getTable('media_manager_type') . ' WHERE name = ?', [$name])[0]['id'] ?? 0);
            if (0 === $id) {
                $sql->setTable(rex::getTable('media_manager_type'))->setValues(['name' => $name, 'description' => $desc, 'status' => 1])
                    ->addGlobalCreateFields()->addGlobalUpdateFields()->insert();
                $id = (int) $sql->getLastId();
            } else {
                $sql->setTable(rex::getTable('media_manager_type'))->setWhere(['id' => $id])->setValues(['description' => $desc, 'status' => 1])->addGlobalUpdateFields()->update();
            }
            rex_sql::factory()->setQuery('DELETE FROM ' . rex::getTable('media_manager_type_effect') . ' WHERE type_id = ?', [$id]);
            $mode = ['image_editor_share' => 'share', 'image_editor_backdrop' => 'backdrop'][$name] ?? '';
            $effects = [['image_editor', ['ratio' => $ratio, 'width' => (string) $width, 'adjust' => $adjust, 'mode' => $mode]]];
            if ('' !== $mode) {
                $effects[] = ['image_format', ['convert_to' => 'jpg']];
            } elseif ('image_editor_edit' !== $name) {
                $effects[] = $negotiator ? ['negotiator', []] : ['image_format', ['convert_to' => 'webp']];
            }
            foreach ($effects as $prio => [$effect, $params]) {
                $p = [];
                foreach ($params as $k => $v) {
                    $p['rex_effect_' . $effect . '_' . $k] = $v;
                }
                rex_sql::factory()->setTable(rex::getTable('media_manager_type_effect'))->setValues([
                    'type_id' => $id, 'effect' => $effect, 'priority' => $prio + 1,
                    'parameters' => json_encode(['rex_effect_' . $effect => (object) $p]),
                ])->addGlobalCreateFields()->addGlobalUpdateFields()->insert();
            }
        }
        // früher ein Typ je Format, heute steckt das Format in der Adresse
        foreach (self::formerTypes() as $name) {
            $id = (int) ($sql->getArray('SELECT id FROM ' . rex::getTable('media_manager_type') . ' WHERE name = ? AND status = 1', [$name])[0]['id'] ?? 0);
            if ($id > 0) {
                rex_sql::factory()->setQuery('DELETE FROM ' . rex::getTable('media_manager_type_effect') . ' WHERE type_id = ?', [$id]);
                rex_sql::factory()->setQuery('DELETE FROM ' . rex::getTable('media_manager_type') . ' WHERE id = ?', [$id]);
            }
        }
        \rex_addon::get('image_editor')->setConfig('negotiator', $negotiator);
        rex_media_manager::deleteCache();
        \rex_file::delete(rex_path::addonCache('media_manager', 'types.cache'));
    }

    /**
     * Format und Breite aus dem Namen (image_editor__16x9__640): Effekte des Grundtyps mit diesen Angaben.
     * media_negotiator findet über denselben Grundtyp seinen Effekt und trennt den Cache nach Format.
     *
     * @return list<array{effect: string, params: array<string, mixed>}>|null
     */
    public static function filterset(string $type, string $file): ?array
    {
        $parsed = self::parseType($type);
        if (null === $parsed) {
            return null;
        }
        // Breiten ohne eigene Stufe auf die nächstgrößere runden (wie media_srcset) – begrenzt die Zahl der Cache-Dateien
        $width = 0;
        if ($parsed['width'] > 0) {
            $width = self::WIDTHS[count(self::WIDTHS) - 1];
            foreach (self::WIDTHS as $w) {
                if ($w >= $parsed['width']) {
                    $width = $w;
                    break;
                }
            }
        }
        $rows = rex_sql::factory()->getArray(
            'SELECT e.effect, e.parameters FROM ' . rex::getTable('media_manager_type') . ' t JOIN ' . rex::getTable('media_manager_type_effect') . ' e ON e.type_id = t.id WHERE t.name = ? ORDER BY e.priority',
            [$parsed['base']],
        );
        if ([] === $rows) {
            return null;
        }
        $set = [];
        foreach ($rows as $row) {
            $effect = (string) $row['effect'];
            $all = json_decode((string) $row['parameters'], true);
            $params = [];
            foreach ((array) ($all['rex_effect_' . $effect] ?? []) as $k => $v) {
                $params[str_replace('rex_effect_' . $effect . '_', '', (string) $k)] = $v;
            }
            if ('image_editor' === $effect) {
                $params['width'] = $width;
                if ('' !== $parsed['ratio']) {
                    $params['ratio'] = $parsed['ratio'];
                }
            }
            $set[] = ['effect' => $effect, 'params' => $params];
        }

        return $set;
    }

    /**
     * Eigener Ausschnitt „Original“ und Anpassung in fremden Typen.
     *
     * @param list<array{effect: string, params: array<string, mixed>}> $set
     * @return list<array{effect: string, params: array<string, mixed>}>
     */
    public static function withAdjust(array $set, string $type, string $file): array
    {
        if ([] === $set || str_starts_with($type, 'image_editor') || in_array($type, (array) \rex_config::get('image_editor', 'exclude_types', []), true)) {
            return $set;
        }
        // Sets im Originalformat (media_srcset, builder): eigener Ausschnitt vor allen anderen Effekten
        if (isset(self::crops($file)['original'])) {
            foreach ($set as $effect) {
                if ('original' === ($effect['params']['ratio'] ?? null)) {
                    array_unshift($set, ['effect' => 'image_editor', 'params' => ['ratio' => 'original', 'width' => 0, 'adjust' => 'no', 'mode' => 'crop']]);
                    break;
                }
            }
        }
        // Typen ohne Seitenverhältnis, die nur verkleinern (Newsletter, Teilen-Bild …): ebenso. Vorschauen im Backend zeigen das ganze Bild.
        if (isset(self::crops($file)['original']) && 'image_editor' !== $set[0]['effect'] && 1 !== preg_match('/^(rex_media_|mediaplace_)/', $type)) {
            $effects = array_column($set, 'effect');
            $ratios = array_filter($set, static fn (array $e): bool => '' !== (string) ($e['params']['ratio'] ?? ''));
            if (in_array('resize', $effects, true) && [] === $ratios && [] === array_intersect($effects, ['crop', 'focuspoint_fit', 'convert2img', 'workspace'])) {
                array_unshift($set, ['effect' => 'image_editor', 'params' => ['ratio' => 'original', 'width' => 0, 'adjust' => 'no', 'mode' => 'crop']]);
            }
        }
        if ('' === self::fx($file)) {
            return $set;
        }
        $pos = count($set);
        foreach ($set as $i => $effect) {
            if (in_array($effect['effect'], ['negotiator', 'image_format'], true)) {
                $pos = $i;
                break;
            }
        }
        foreach ($set as $effect) {
            if ('image_editor' === $effect['effect'] && 'crop' !== ($effect['params']['mode'] ?? '')) {
                return $set;
            }
        }
        array_splice($set, $pos, 0, [['effect' => 'image_editor', 'params' => ['ratio' => '', 'width' => 0, 'adjust' => 'yes', 'mode' => 'adjust']]]);

        return $set;
    }

    /**
     * Angaben für das Skript (window.ImageEditor): API-Adresse mit CSRF-Token, Stylesheet und Skript.
     *
     * @return array{api: string, css: string, js: string}
     */
    public static function config(): array
    {
        $addon = \rex_addon::get('image_editor');
        $v = static fn (string $f): string => (string) @filemtime($addon->getAssetsPath($f));

        return [
            'api' => \rex::isBackend()
                ? \rex_url::backendController(['page' => 'mediapool/media'] + \rex_api_image_editor::getUrlParams(), false)
                : \rex_url::frontendController(\rex_api_image_editor::getUrlParams(), false),
            'css' => $addon->getAssetsUrl('image-editor.css') . '?v=' . $v('image-editor.css'),
            'js' => $addon->getAssetsUrl('image-editor.js') . '?v=' . $v('image-editor.js'),
        ];
    }

    /** Werkzeuge in der Seitenleiste des Medienpools (wie die Mediathek in KLXM Studio) */
    public static function sidebar(string $file): string
    {
        $media = rex_media::get($file);
        if (!$media || !str_starts_with((string) $media->getType(), 'image/')) {
            return '';
        }
        $why = self::editable($media);
        $h = '<section class="panel panel-default image-editor-panel"><header class="panel-heading"><div class="panel-title"><i class="rex-icon fa-crop"></i> ' . \rex_i18n::msg('image_editor_panel_title') . '</div></header><div class="panel-body">';
        if (null !== $why) {
            return $h . '<p class="help-block">' . \rex_escape($why) . '</p>' . self::logoBox($file) . '</div></section>';
        }

        return $h . self::box($file) . '</div></section>';
    }

    /** Werkzeuge ohne Rahmen (Seitenleiste des Medienpools, MediaPlace) */
    public static function box(string $file, bool $compact = false): string
    {
        $media = rex_media::get($file);
        if (!$media || null !== self::editable($media)) {
            return '';
        }
        $config = json_encode(['file' => $file, 'compact' => $compact] + self::config(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<div class="image-editor-box' . ($compact ? ' image-editor-box--compact' : '') . '" data-image-editor="' . \rex_escape((string) $config) . '">'
            . '<p class="image-editor-preview"><img src="' . \rex_escape(self::url($file, 640)) . '" alt="" loading="lazy"></p>'
            . '<p class="help-block" data-image-editor-state>' . \rex_i18n::msg('image_editor_loading') . '</p></div>';
    }

    /** Nur „Als Logo einpassen“ (SVG, GIF) */
    public static function logoBox(string $file): string
    {
        $media = rex_media::get($file);
        if (!$media || !Logo::supported($media) || null === self::editable($media)) {
            return '';
        }
        $config = json_encode(['file' => $file, 'logo' => true] + self::config(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<div class="image-editor-box image-editor-box--compact" data-image-editor="' . \rex_escape((string) $config) . '"></div>';
    }

    /** MediaPlace mit Erweiterungspunkt: Werkzeuge an der Vorschau statt als eigenes Feld */
    public static function mediaplacePreview(string $file): string
    {
        $html = self::box($file, true);
        $addon = \rex_addon::get('image_editor');
        if (!$addon->getConfig('mediaplace_preview')) {
            $addon->setConfig('mediaplace_preview', true);
            if (class_exists(\FriendsOfRedaxo\Mediaplace\MetainfoFieldGroup::class)) {
                \FriendsOfRedaxo\Mediaplace\MetainfoFieldGroup::deleteField('image_editor');
            }
            $addon->removeConfig('mediaplace_field');
        }

        return $html;
    }

    /** MediaPlace ohne Erweiterungspunkt: Feld mit den Werkzeugen einmalig anlegen */
    public static function ensureMediaplaceField(): void
    {
        $addon = \rex_addon::get('image_editor');
        if ($addon->getConfig('mediaplace_preview') || $addon->getConfig('mediaplace_field') || !\rex_addon::get('mediaplace')->isAvailable() || !class_exists(\FriendsOfRedaxo\Mediaplace\MetainfoFieldGroup::class)) {
            return;
        }
        \FriendsOfRedaxo\Mediaplace\MetainfoFieldGroup::saveField('image_editor', 'Bild bearbeiten', 'image_editor', [], false, true, 10);
        $addon->setConfig('mediaplace_field', true);
    }

    /** @return array{x: float, y: float} Fokuspunkt in Prozent, sonst Mitte */
    public static function focus(string $file): array
    {
        return Focus::get($file) ?? ['x' => 50.0, 'y' => 50.0];
    }

    /** @var array<string, bool> */
    private static array $columns = [];

    private static function hasMediaColumn(string $name): bool
    {
        return self::$columns[$name] ??= \rex_sql_table::get(rex::getTable('media'))->hasColumn($name);
    }

    /**
     * Alt-Text wie media_srcset (dessen Regel, falls installiert): MediaPlace > med_alt > leer. Der Titel ist kein Alt-Text.
     *
     * @return array{alt: string, decorative: bool}
     */
    public static function alt(rex_media $media): array
    {
        if (class_exists('FriendsOfRedaxo\\MediaSrcset\\Media\\AltText')) {
            $r = \FriendsOfRedaxo\MediaSrcset\Media\AltText::resolve($media, \rex_clang::getCurrentId());

            return ['alt' => (string) ($r['alt'] ?? ''), 'decorative' => (bool) ($r['decorative'] ?? false)];
        }
        if (self::hasMediaColumn('med_alt_decorative') && (bool) $media->getValue('med_alt_decorative')) {
            return ['alt' => '', 'decorative' => true];
        }

        return ['alt' => self::hasMediaColumn('med_alt') ? trim((string) $media->getValue('med_alt')) : '', 'decorative' => false];
    }

    /**
     * <img> für Module und Templates: bearbeitete Fassung, srcset, optional in einem Format (eigener Ausschnitt bzw.
     * Fokuspunkt). Beispiel: echo ImageEditor::img('REX_MEDIA[1]', '(min-width: 1200px) 600px, 100vw', '16:9');
     *
     * $attrs: weitere Attribute; 'alt' überschreibt den Alt-Text, 'priority' => true für das wichtigste Bild der Seite
     * (loading="eager" fetchpriority="high" statt lazy).
     *
     * @param array<string, string|bool> $attrs
     */
    public static function img(string $file, string $sizes = '100vw', ?string $ratio = null, array $attrs = []): string
    {
        $media = rex_media::get($file);
        if (!$media) {
            return '';
        }
        $attrs = self::baseAttrs($media, $attrs);
        if (null !== self::editable($media)) {
            return '<img src="' . \rex_escape($media->getUrl()) . '"' . \rex_string::buildAttributes($attrs) . '>';
        }
        $ratio = null !== $ratio && in_array($ratio, self::RATIOS, true) ? $ratio : null;
        [$w, $h] = self::size($file, $ratio);
        if (null === $ratio && '' !== ($style = self::imgStyle($file))) {
            $attrs['style'] = $style;
        }

        return '<img src="' . \rex_escape(self::url($file, 1280, $ratio)) . '" srcset="' . \rex_escape(self::srcset($file, $ratio)) . '" sizes="' . \rex_escape($sizes) . '"'
            . ($w && $h ? ' width="' . $w . '" height="' . $h . '"' : '') . \rex_string::buildAttributes($attrs) . '>';
    }

    /**
     * <picture> mit anderem Format je Bildschirmbreite (Art Direction). Jedes Format hat seinen eigenen Ausschnitt.
     * Beispiel: echo ImageEditor::picture('REX_MEDIA[1]', '16:9', ['(max-width: 639px)' => '4:5'], '100vw');
     *
     * @param array<string, string> $sources Media Query => Format (Reihenfolge = Reihenfolge im Markup)
     * @param array<string, string|bool> $attrs wie img()
     */
    public static function picture(string $file, string $ratio, array $sources, string $sizes = '100vw', array $attrs = []): string
    {
        $media = rex_media::get($file);
        if (!$media || null !== self::editable($media)) {
            return self::img($file, $sizes, $ratio, $attrs);
        }
        $out = '<picture>';
        foreach ($sources as $query => $r) {
            if (in_array($r, self::RATIOS, true)) {
                [$w, $h] = self::size($file, $r);
                $out .= '<source media="' . \rex_escape($query) . '" srcset="' . \rex_escape(self::srcset($file, $r)) . '" sizes="' . \rex_escape($sizes) . '"'
                    . ($w && $h ? ' width="' . $w . '" height="' . $h . '"' : '') . '>';
            }
        }

        return $out . self::img($file, $sizes, $ratio, $attrs) . '</picture>';
    }

    /**
     * @param array<string, string|bool> $attrs
     * @return array<string, string>
     */
    private static function baseAttrs(rex_media $media, array $attrs): array
    {
        $priority = !empty($attrs['priority']);
        unset($attrs['priority']);
        if (!array_key_exists('alt', $attrs)) {
            $a = self::alt($media);
            $attrs['alt'] = $a['alt'];
            if ('' === $a['alt']) {
                $attrs['role'] = 'presentation';
            }
        }
        $attrs += $priority ? ['loading' => 'eager', 'fetchpriority' => 'high'] : ['loading' => 'lazy'];
        $attrs += ['decoding' => 'async'];

        return array_map('strval', $attrs);
    }
}
