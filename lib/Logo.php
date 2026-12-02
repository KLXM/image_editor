<?php

namespace Klxm\ImageEditor;

use GdImage;
use rex_extension;
use rex_extension_point;
use rex_file;
use rex_media;
use rex_path;
use RuntimeException;

use function is_array;

/**
 * Logos unterschiedlicher Form in einen Rahmen mit festem Seitenverhältnis einpassen. Einstellungen gehören zum Logo
 * (Größe, Lage, Innenabstand, Hintergrund, Rand), das Seitenverhältnis bestimmt der Ort der Ausgabe.
 * Für Logos untereinander ohne festen Rahmen (Format 'auto', z. B. Seitenspalte) gibt es eine eigene Größe und einen
 * eigenen Innenabstand („Untereinander“, gespeichert als logo_stack); ohne sie gelten die Werte von „Nebeneinander“.
 *
 *  - Leerrand wird erkannt und nicht mitgerechnet (Rasterbilder auf dem Server, SVG im Browser beim Speichern).
 *  - Größe nach optischer Fläche: Ein breiter Schriftzug wirkt so groß wie ein rundes Signet.
 *  - Rasterbilder werden nie größer als ihre Pixel dargestellt. SVG bleibt Vektor, GIF bleibt animiert.
 *
 *   echo Logo::html('logo.png', '3:2', ['alt' => 'Name', 'sizes' => '300px', 'class' => '…']);
 *
 * Hintergründe ergänzen: Extension Point IMAGE_EDITOR_LOGO_STYLES (Schlüssel => ['label' => …, 'style' => CSS]).
 */
final class Logo
{
    /** Anteil der Innenfläche, den ein Logo höchstens einnimmt */
    public const AREA = 0.42;
    public const RATIOS = ['3:2', '2:1', '16:9', '4:3', '1:1'];
    private const DEFAULTS = ['scale' => 100, 'x' => 0.0, 'y' => 0.0, 'pad' => 8, 'bg' => 'none', 'border' => false, 'trim' => true, 'box' => null];
    /** Werte, die „Untereinander“ eigens festlegen kann */
    private const STACK_KEYS = ['scale' => [30, 250], 'pad' => [0, 30]];

    public static function supported(rex_media $media): bool
    {
        return in_array(strtolower($media->getExtension()), ['svg', 'gif', 'jpg', 'jpeg', 'png', 'webp'], true);
    }

    /** @return array<string, array{label: string, style: string}> */
    public static function styles(): array
    {
        $styles = [
            'none' => ['label' => \rex_i18n::rawMsg('image_editor_logo_bg_none'), 'style' => ''],
            'white' => ['label' => \rex_i18n::rawMsg('image_editor_logo_bg_white'), 'style' => 'background:#fff'],
            'light' => ['label' => \rex_i18n::rawMsg('image_editor_logo_bg_light'), 'style' => 'background:#f2f4f7'],
            'dark' => ['label' => \rex_i18n::rawMsg('image_editor_logo_bg_dark'), 'style' => 'background:#22262e'],
        ];

        return (array) rex_extension::registerPoint(new rex_extension_point('IMAGE_EDITOR_LOGO_STYLES', $styles));
    }

    /**
     * @param bool $stack true: für Logos untereinander (eigene Größe und Innenabstand, sonst wie nebeneinander)
     * @return array<string, mixed> gespeicherte Einstellungen mit Vorgaben
     */
    public static function settings(string $file, bool $stack = false): array
    {
        $stored = ImageEditor::stored($file);
        $s = $stored['logo'] ?? [];
        $s = (is_array($s) ? array_intersect_key($s, self::DEFAULTS) : []) + self::DEFAULTS;
        if ($stack && is_array($stored['logo_stack'] ?? null)) {
            $s = array_intersect_key($stored['logo_stack'], self::STACK_KEYS) + $s;
        }

        return $s;
    }

    /** Hat das Logo eigene Werte für „Untereinander“? */
    public static function isStackSet(string $file): bool
    {
        return is_array(ImageEditor::stored($file)['logo_stack'] ?? null);
    }

    public static function isSet(string $file): bool
    {
        return isset(ImageEditor::stored($file)['logo']);
    }

    /** @return array<string, mixed> info() */
    public static function save(string $file, mixed $in): array
    {
        $media = rex_media::get($file);
        if (!$media || !self::supported($media)) {
            throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        }
        $logo = null;
        if (is_array($in)) {
            $n = static fn (string $k, float $min, float $max): float => round(max($min, min($max, (float) ($in[$k] ?? self::DEFAULTS[$k]))), 2);
            $logo = [
                'scale' => (int) $n('scale', 30, 250), 'x' => $n('x', -50, 50), 'y' => $n('y', -50, 50), 'pad' => (int) $n('pad', 0, 30),
                'bg' => isset(self::styles()[(string) ($in['bg'] ?? '')]) ? (string) $in['bg'] : 'none',
                'border' => !empty($in['border']), 'trim' => !empty($in['trim']), 'box' => null,
            ];
            // SVG: Leerrand aus dem Browser
            if ('svg' === strtolower($media->getExtension()) && is_array($in['box'] ?? null)) {
                $logo['box'] = self::normalizeBox($in['box']);
            }
        }
        // „Untereinander“: nur wenn mitgeschickt (ältere Aufrufe ändern es nicht); null oder „Automatisch“ entfernt es
        $stack = false;
        if (!is_array($in)) {
            $stack = null;
        } elseif (array_key_exists('stack', $in)) {
            $stack = null;
            if (is_array($in['stack'])) {
                $stack = [];
                foreach (self::STACK_KEYS as $key => [$min, $max]) {
                    $stack[$key] = (int) round(max($min, min($max, (float) ($in['stack'][$key] ?? $logo[$key]))));
                }
            }
        }
        ImageEditor::storeLogo($file, $logo, $stack);

        return self::info($file);
    }

    /** @return array{x: float, y: float, w: float, h: float}|null */
    private static function normalizeBox(mixed $b): ?array
    {
        if (!is_array($b)) {
            return null;
        }
        $x = max(0.0, min(0.99, (float) ($b['x'] ?? 0)));
        $y = max(0.0, min(0.99, (float) ($b['y'] ?? 0)));
        $w = max(0.0, min(1 - $x, (float) ($b['w'] ?? 0)));
        $h = max(0.0, min(1 - $y, (float) ($b['h'] ?? 0)));

        return $w > 0.01 && $h > 0.01 ? ['x' => round($x, 5), 'y' => round($y, 5), 'w' => round($w, 5), 'h' => round($h, 5)] : null;
    }

    /**
     * Maße, Leerrand und Adressen eines Logos (Rahmen in Anteilen des Bildes).
     *
     * @return array{w: int, h: int, vector: bool, box: array{x: float, y: float, w: float, h: float}, url: string, srcset: string}
     */
    public static function source(string $file): array
    {
        $media = rex_media::get($file);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $s = self::settings($file);
        $vector = 'svg' === $ext;
        if ($vector) {
            [$w, $h] = self::svgSize($file);
            $box = $s['trim'] ? self::normalizeBox($s['box']) : null;
        } else {
            [$w, $h] = ImageEditor::size($file);
            $box = $s['trim'] ? self::bounds($file) : null;
        }
        $direct = $vector || 'gif' === $ext;

        return [
            'w' => max(1, $w), 'h' => max(1, $h), 'vector' => $vector,
            'box' => $box ?? ['x' => 0.0, 'y' => 0.0, 'w' => 1.0, 'h' => 1.0],
            'url' => $direct || !$media ? \rex_url::media($file) . '?v=' . (int) $media?->getUpdateDate() : ImageEditor::url($file, 640),
            'srcset' => $direct ? '' : ImageEditor::srcset($file),
        ];
    }

    /**
     * Lage im Rahmen (gleiche Rechnung in _logo.js).
     *
     * @param array<string, mixed> $s Einstellungen
     * @return array{width: float, left: float, top: float} Prozent des Rahmens
     */
    public static function layout(float $aspect, float $ratio, array $s): array
    {
        $p = $s['pad'] / 100;
        $iw = max(0.1, $ratio - 2 * $p);
        $ih = max(0.1, 1 - 2 * $p);
        $h = min($ih, $iw / $aspect, sqrt(self::AREA * $iw * $ih / $aspect)) * $s['scale'] / 100;

        return ['width' => round($h * $aspect / $ratio * 100, 3), 'left' => 50 + $s['x'], 'top' => 50 + $s['y']];
    }

    /**
     * Logo im Rahmen ausgeben (alles per style, kein eigenes Stylesheet nötig).
     *
     * $ratio 'auto': ohne festes Seitenverhältnis. Die Höhe folgt dem Logo, die Größe entspricht der im 3:2-Rahmen, die Lage (x, y) entfällt.
     * Größe und Innenabstand kommen dann aus „Untereinander“, falls dafür eigene Werte gespeichert sind.
     * Dann gilt $opts['align'] ('left' oder 'center').
     *
     * @param array{alt?: string, class?: string, sizes?: string, bg?: string, border?: bool, loading?: string, align?: string, settings?: array{scale?: int|float, x?: int|float, y?: int|float, pad?: int}} $opts bg, border und settings überschreiben die Einstellung des Logos, nur für diese Ausgabe
     */
    public static function html(string $file, string $ratio = '3:2', array $opts = []): string
    {
        $auto = 'auto' === $ratio;
        $media = rex_media::get($file);
        if (!$media || !self::supported($media) || !preg_match('/^(\d+):(\d+)$/', $auto ? '3:2' : $ratio, $m) || !(int) $m[1] || !(int) $m[2]) {
            return '';
        }
        $s = self::settings($file, $auto);
        foreach (['scale' => [30, 250], 'x' => [-50, 50], 'y' => [-50, 50], 'pad' => [0, 30]] as $key => [$min, $max]) {
            if (is_numeric($opts['settings'][$key] ?? null)) {
                $s[$key] = max($min, min($max, (float) $opts['settings'][$key]));
            }
        }
        $src = self::source($file);
        $b = $src['box'];
        $aspect = ($src['w'] * $b['w']) / ($src['h'] * $b['h']);
        $l = self::layout($aspect, $m[1] / $m[2], $s);
        $alt = $opts['alt'] ?? ImageEditor::alt($media)['alt'];
        $bg = self::styles()[$opts['bg'] ?? $s['bg']]['style'] ?? '';
        $frame = 'position:relative;display:block;overflow:hidden;aspect-ratio:' . $m[1] . '/' . $m[2] . ($bg ? ';' . $bg : '') . (($opts['border'] ?? $s['border']) ? ';box-shadow:inset 0 0 0 1px rgba(0,0,0,.18)' : '');
        $item = 'position:absolute;display:block;overflow:hidden;left:' . $l['left'] . '%;top:' . $l['top'] . '%;width:' . $l['width'] . '%;aspect-ratio:' . round($aspect, 5) . ';transform:translate(-50%,-50%)'
            . ($src['vector'] ? '' : ';max-width:' . max(1, (int) round($src['w'] * $b['w'])) . 'px');
        if ($auto) {
            $border = $opts['border'] ?? $s['border'];
            $frame = 'display:block' . ($bg || $border ? ';padding:' . round($s['pad'] / 1.5, 2) . '%' : '') . ($bg ? ';' . $bg : '') . ($border ? ';box-shadow:inset 0 0 0 1px rgba(0,0,0,.18)' : '');
            $item = 'position:relative;display:block;overflow:hidden;width:' . $l['width'] . '%;aspect-ratio:' . round($aspect, 5)
                . ';max-width:' . ($src['vector'] ? '100%' : 'min(100%,' . max(1, (int) round($src['w'] * $b['w'])) . 'px)')
                . ('center' === ($opts['align'] ?? 'left') ? ';margin-left:auto;margin-right:auto' : '');
        }
        $img = 'position:absolute;display:block;max-width:none;height:auto;width:' . round(100 / $b['w'], 3) . '%;left:' . round(-$b['x'] / $b['w'] * 100, 3) . '%;top:' . round(-$b['y'] / $b['h'] * 100, 3) . '%';

        return '<span' . (isset($opts['class']) ? ' class="' . \rex_escape($opts['class']) . '"' : '') . ' style="' . \rex_escape($frame) . '"><span style="' . $item . '">'
            . '<img src="' . \rex_escape($src['url']) . '"' . ('' !== $src['srcset'] ? ' srcset="' . \rex_escape($src['srcset']) . '" sizes="' . \rex_escape($opts['sizes'] ?? '300px') . '"' : '')
            . ' width="' . $src['w'] . '" height="' . $src['h'] . '" alt="' . \rex_escape($alt) . '" loading="' . \rex_escape($opts['loading'] ?? 'lazy') . '" decoding="async" style="' . $img . '"></span></span>';
    }

    /** @return array<string, mixed> Angaben für den Dialog, mit bis zu drei anderen Logos zum Vergleich */
    public static function info(string $file): array
    {
        $media = rex_media::get($file) ?? throw new RuntimeException(\rex_i18n::rawMsg('image_editor_error_not_found'));
        // Vergleich: erst Logos der gleichen Kategorie, sonst eingepasste Logos aus anderen
        $others = [];
        $rows = \rex_sql::factory()->getArray('SELECT filename, category_id FROM ' . \rex::getTable('media') . ' WHERE filename <> ? AND (image_editor LIKE \'%"logo"%\' OR filename LIKE \'%logo%\') ORDER BY (category_id = ?) DESC, (image_editor LIKE \'%"logo"%\') DESC, updatedate DESC LIMIT 24', [$media->getFileName(), $media->getCategoryId()]);
        $perm = \rex::getUser()?->getComplexPerm('media');
        foreach ($rows as $row) {
            if ($perm instanceof \rex_media_perm && !$perm->hasCategoryPerm((int) $row['category_id'])) {
                continue;
            }
            $other = rex_media::get((string) $row['filename']);
            if ($other && self::supported($other) && is_file(rex_path::media($other->getFileName()))) {
                $others[] = ['settings' => self::settings($other->getFileName())] + self::source($other->getFileName());
            }
            if (3 === count($others)) {
                break;
            }
        }

        return ['file' => $file, 'display' => '' !== $media->getTitle() ? $media->getTitle() : $file, 'logo_set' => self::isSet($file), 'settings' => self::settings($file),
            'stack' => self::isStackSet($file) ? array_intersect_key(self::settings($file, true), self::STACK_KEYS) : null, 'source' => self::source($file),
            'raw_box' => self::bounds($file), 'ratios' => self::RATIOS, 'styles' => self::styles(), 'others' => $others, 'area' => self::AREA];
    }

    /** @return array{int, int} */
    private static function svgSize(string $file): array
    {
        $svg = (string) @file_get_contents(rex_path::media($file), false, null, 0, 4096);
        if (preg_match('/\bviewBox\s*=\s*["\']\s*[-\d.eE]+[\s,]+[-\d.eE]+[\s,]+([\d.eE]+)[\s,]+([\d.eE]+)/', $svg, $m) && $m[1] > 0 && $m[2] > 0) {
            return [max(1, (int) round((float) $m[1] * 10)), max(1, (int) round((float) $m[2] * 10))];
        }
        if (preg_match('/<svg\b[^>]*\bwidth\s*=\s*["\']([\d.]+)(?:px)?["\']/', $svg, $mw) && preg_match('/<svg\b[^>]*\bheight\s*=\s*["\']([\d.]+)(?:px)?["\']/', $svg, $mh) && $mw[1] > 0 && $mh[1] > 0) {
            return [max(1, (int) round((float) $mw[1] * 10)), max(1, (int) round((float) $mh[1] * 10))];
        }

        return [3000, 2000];
    }

    /** Leerrand eines Rasterbilds (einfarbig oder durchsichtig), null = keiner. @return array{x: float, y: float, w: float, h: float}|null */
    private static function bounds(string $file): ?array
    {
        if ('svg' === strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            return null;
        }
        $path = ImageEditor::master($file) ?? rex_path::media($file);
        if (!is_file($path)) {
            return null;
        }
        $cache = rex_path::addonCache('image_editor', 'bounds/' . md5($path . filemtime($path) . filesize($path)) . '.json');
        $hit = rex_file::getCache($cache, null);
        if (is_array($hit)) {
            return $hit['box'] ?? null;
        }
        $box = null;
        $size = @getimagesize($path);
        if ($size && $size[0] * $size[1] <= 25_000_000 && ($img = @imagecreatefromstring((string) file_get_contents($path))) instanceof GdImage) {
            $box = self::detect($img);
        }
        rex_file::putCache($cache, ['box' => $box]);

        return $box;
    }

    /** @return array{x: float, y: float, w: float, h: float}|null */
    private static function detect(GdImage $img): ?array
    {
        $k = min(1.0, 500 / max(imagesx($img), imagesy($img)));
        $w = max(1, (int) round(imagesx($img) * $k));
        $h = max(1, (int) round(imagesy($img) * $k));
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, (int) imagecolorallocatealpha($im, 255, 255, 255, 127));
        imagecopyresampled($im, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img));
        $px = static function (int $x, int $y) use ($im): array {
            $c = imagecolorat($im, $x, $y);

            return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255, ($c >> 24) & 127];
        };
        $corners = [$px(0, 0), $px($w - 1, 0), $px(0, $h - 1), $px($w - 1, $h - 1)];
        $same = static fn (array $a, array $b, int $tol): bool => ($a[3] > 115 && $b[3] > 115) || (abs($a[3] - $b[3]) <= 12 && max(abs($a[0] - $b[0]), abs($a[1] - $b[1]), abs($a[2] - $b[2])) <= $tol);
        foreach ($corners as $c) {
            if (!$same($corners[0], $c, 16)) {
                return null;   // kein einheitlicher Rand
            }
        }
        [$x0, $y0, $x1, $y1] = [$w, $h, -1, -1];
        for ($y = 0; $y < $h; ++$y) {
            for ($x = 0; $x < $w; ++$x) {
                if (!$same($corners[0], $px($x, $y), 24)) {
                    $x0 = min($x0, $x);
                    $x1 = max($x1, $x);
                    $y0 = min($y0, $y);
                    $y1 = max($y1, $y);
                }
            }
        }
        if ($x1 < 0) {
            return null;
        }
        [$x0, $y0, $x1, $y1] = [max(0, $x0 - 1), max(0, $y0 - 1), min($w - 1, $x1 + 1), min($h - 1, $y1 + 1)];

        return self::normalizeBox(['x' => $x0 / $w, 'y' => $y0 / $h, 'w' => ($x1 - $x0 + 1) / $w, 'h' => ($y1 - $y0 + 1) / $h]);
    }
}
