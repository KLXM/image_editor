<?php

namespace Klxm\ImageEditor;

use GdImage;
use Intervention\Image\Format;
use Klxm\Meta\Alt;
use Redaxo\Core\Database\Sql;
use Redaxo\Core\Filesystem\File;
use Redaxo\Core\Filesystem\Path;
use Redaxo\Core\Http\Response;
use Redaxo\Core\MediaManager\MediaContext;
use Redaxo\Core\MediaManager\MediaManager;
use Redaxo\Core\MediaPool\FocusPoint;
use Redaxo\Core\MediaPool\Media;
use Redaxo\Core\MediaPool\MediaPoolCache;
use Redaxo\Core\Translation\I18n;
use RuntimeException;

use function array_key_exists;
use function function_exists;
use function in_array;
use function is_array;
use function is_file;

use const ARRAY_FILTER_USE_BOTH;
use const JSON_UNESCAPED_SLASHES;
use const PATHINFO_EXTENSION;

/**
 * Non-destructive image editing: crop, rotate, flip, straighten, perspective (geometry: ImageEdit, from KLXM Studio).
 *
 *  - The original in the media pool stays unchanged. Only the steps are stored (column rex_media.image_editor,
 *    JSON {"ops": {…}, "orig": {"w","h"}, "at": timestamp}). From them an edited version is created in the add-on's
 *    data folder (data/addons/image_editor/master/{file}.jpg|png) – not public.
 *  - Output via the Media Manager: types image_editor (full size) and image_editor_{width} (320 … 2560, WebP
 *    by browser, see $formats) use the edited version. Custom types in the project: ImageEditor::useEdited($context) at the start of
 *    process() – then the edit applies there too.
 *  - Other add-ons: ImageEditor::url($file, $width) and ::srcset($file) return the URLs (with the edit's timestamp,
 *    so browsers load the new version after saving).
 */
final class ImageEditor
{
    public const string COLUMN = 'image_editor';
    /** Widths of the Media Manager types image_editor_{w} */
    public const array WIDTHS = [320, 480, 640, 800, 960, 1280, 1600, 1920, 2560];

    /** Aspect ratios with their own crop (Media Manager types image_editor_{a}x{b}_{w}, MediaType\RatioImage) */
    public const array RATIOS = ['16:9', '16:10', '21:9', '3:2', '4:3', '1:1', '4:5', '3:4'];

    /**
     * Formats offered to browsers that accept them, best first – set by the project in Project::configure(). AVIF files are
     * smaller, but encoding one takes several seconds on the first request: `[Format::AVIF, Format::WEBP]` only on fast servers.
     *
     * @var list<Format>
     */
    public static array $formats = [Format::WEBP];

    /** @return array<string, mixed> stored data ({ops, orig, at}) */
    public static function stored(string $file): array
    {
        $row = Sql::factory()->getArray('SELECT ' . self::COLUMN . ' AS e FROM rex_media WHERE filename = ?', [$file]);
        $e = json_decode((string) ($row[0]['e'] ?? ''), true);

        return is_array($e) ? $e : [];
    }

    /**
     * Focal point on the edited version in percent, null without one. The core stores it relative to the original
     * (rex_media.focuspoint, set in the media pool or here); the edit's steps map it onto the edited version.
     *
     * @return array{x: float, y: float}|null
     */
    public static function focus(string $file): ?array
    {
        $point = Media::get($file)?->focusPoint;
        if (null === $point) {
            return null;
        }
        [$x, $y] = self::mapFocus($file, $point->x, $point->y, false);

        return ['x' => $x, 'y' => $y];
    }

    /** Store the focal point (percent on the edited version; null = none) as the core's focal point of the original. */
    public static function setFocus(string $file, ?array $focus): void
    {
        $value = null;
        if (null !== $focus) {
            [$x, $y] = self::mapFocus($file, (float) $focus['x'], (float) $focus['y'], true);
            $value = (string) new FocusPoint($x, $y);
        }
        $current = Media::get($file)?->focusPoint;
        if ($value === (null !== $current ? (string) $current : null)) {
            return;
        }
        Sql::factory()->setQuery('UPDATE rex_media SET focuspoint = ? WHERE filename = ?', [$value, $file]);
        MediaManager::deleteCache($file);
        MediaPoolCache::delete($file);   // the core reads media from its cache files
        Media::clearInstances($file);
    }

    /** @return array{0: float, 1: float} point mapped from the original to the edited version (or back) */
    private static function mapFocus(string $file, float $x, float $y, bool $inverse): array
    {
        $ops = self::ops($file);
        $orig = self::stored($file)['orig'] ?? null;
        $media = Media::get($file);
        $w = (int) ($orig['w'] ?? $media->width ?? 0);
        $h = (int) ($orig['h'] ?? $media->height ?? 0);
        if ([] === $ops || $w < 1 || $h < 1) {
            return [round(max(0, min(100, $x)), 1), round(max(0, min(100, $y)), 1)];
        }

        return ImageEdit::mapPoint($w, $h, $ops, $x, $y, $inverse);
    }

    /** @return array<string, mixed> steps of the edit ([] = none) */
    public static function ops(string $file): array
    {
        return ImageEdit::normalize(self::stored($file)['ops'] ?? []) ?? [];
    }

    public static function isEdited(string $file): bool
    {
        return [] !== self::ops($file) && null !== self::master($file);
    }

    /** Path of the edited version or null */
    public static function master(string $file): ?string
    {
        foreach (['jpg', 'png'] as $ext) {
            $path = Path::addonData('image_editor', 'master/' . $file . '.' . $ext);
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** Notice why a medium cannot be edited – or null */
    public static function editable(Media $media): ?string
    {
        return ImageEdit::editable(['mime' => (string) $media->type, 'original_name' => $media->fileName]);
    }

    /** Media Manager type: switch the source to the edited version (for custom types in the project) */
    public static function useEdited(MediaContext $context): void
    {
        if ($master = self::master($context->filename)) {
            $context->sourcePath = $master;
        }
    }

    /**
     * URL in a width (Media Manager type image_editor_{w}; 0 = full size). With $ratio (e.g. '16:9'): image in
     * that ratio – own crop, otherwise around the focal point (image_editor_{a}x{b}_{w}).
     */
    public static function url(string $file, int $width = 1280, ?string $ratio = null): string
    {
        $type = 'image_editor';
        if (null !== $ratio && in_array($ratio, self::RATIOS, true)) {
            $type .= '_' . str_replace(':', 'x', $ratio);
            $width = max(1, $width);
        }
        if ($width > 0) {
            $w = self::WIDTHS[0];
            foreach (self::WIDTHS as $candidate) {
                $w = $candidate;
                if ($candidate >= $width) {
                    break;
                }
            }
            $type .= '_' . $w;
        }
        $media = Media::get($file);
        $at = (int) (self::stored($file)['at'] ?? 0);

        return MediaManager::getUrl($type, $file, max($at, $media?->updateDate ?? 0));
    }

    /**
     * Preview image for social networks (og:image): 1200 × 630 as JPEG, crop around the focal point (MediaType\ShareImage).
     * null for files without image tools (SVG, GIF, video …).
     */
    public static function shareUrl(string $file): ?string
    {
        $media = Media::get($file);
        if (null === $media || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'avif'], true)) {
            return null;
        }
        $at = (int) (self::stored($file)['at'] ?? 0);

        return MediaManager::getUrl('image_editor_share', $file, max($at, $media->updateDate));
    }

    /**
     * Small blurred version as background behind an image shown whole (MediaType\BackdropImage); null for files
     * without image tools (SVG, GIF, video …).
     */
    public static function backdropUrl(string $file): ?string
    {
        $media = Media::get($file);
        if (null === $media || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp', 'avif'], true)) {
            return null;
        }
        $at = (int) (self::stored($file)['at'] ?? 0);

        return MediaManager::getUrl('image_editor_backdrop', $file, max($at, $media->updateDate));
    }

    /** srcset over all widths (up to the width of the edited version or the crop) */
    public static function srcset(string $file, ?string $ratio = null): string
    {
        [$w] = self::size($file, $ratio);
        $out = [];
        // steps up to the source width; the next larger step delivers the source itself (never upscaled) and is listed with its
        // actual width in the srcset – so full resolution is reachable and every descriptor is correct
        foreach (self::WIDTHS as $width) {
            $out[] = self::url($file, $width, $ratio) . ' ' . min($width, $w ?: $width) . 'w';
            if ($w > 0 && $width >= $w) {
                break;
            }
        }

        return implode(', ', $out);
    }

    /** @return array{int, int} width and height of the output (edited or original; with $ratio: of the crop) */
    public static function size(string $file, ?string $ratio = null): array
    {
        $media = Media::get($file);
        if (!$media) {
            return [0, 0];
        }
        $ops = self::ops($file);
        $size = [] === $ops || !$media->width || !$media->height
            ? [(int) $media->width, (int) $media->height]
            : ImageEdit::outputSize($media->width, $media->height, $ops);
        if (null !== $ratio && in_array($ratio, self::RATIOS, true) && $size[0] > 0 && $size[1] > 0) {
            [, , $w, $h] = self::cropBox($file, $ratio, $size[0], $size[1]);

            return [$w, $h];
        }

        return $size;
    }

    /** @return array<string, array{x: float, y: float, w: float, h: float}> own crops per ratio (fractions 0–1) */
    public static function crops(string $file): array
    {
        $c = self::stored($file)['crops'] ?? [];

        return is_array($c) ? array_filter($c, static fn ($r, $k) => in_array($k, self::RATIOS, true) && is_array($r), ARRAY_FILTER_USE_BOTH) : [];
    }

    /**
     * Crop in pixels for a ratio on an image of size $W × $H: own crop (exactly in the aspect ratio),
     * otherwise as large as possible around the focal point.
     *
     * @return array{int, int, int, int} x, y, width, height
     */
    public static function cropBox(string $file, string $ratio, int $W, int $H): array
    {
        [$a, $b] = array_map('intval', explode(':', $ratio)) + [1, 1];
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
        // automatic: largest rectangle in the ratio, centre as close to the focal point as possible
        $w = $W;
        $h = (int) round($W / $ar);
        if ($h > $H) {
            $h = $H;
            $w = (int) round($H * $ar);
        }
        $f = self::focus($file) ?? ['x' => 50, 'y' => 50];
        $x = (int) round(min(max(0, $f['x'] / 100 * $W - $w / 2), $W - $w));
        $y = (int) round(min(max(0, $f['y'] / 100 * $H - $h / 2), $H - $h));

        return [$x, $y, max(1, $w), max(1, $h)];
    }

    /**
     * Set the crop for a ratio ($rect = fractions x, y, w, h between 0 and 1 on the edited version) or
     * remove it with null (back to automatic around the focal point).
     *
     * @return array<string, mixed> data for the editor (info())
     */
    public static function saveCrop(string $file, string $ratio, mixed $rect): array
    {
        $media = Media::get($file) ?? throw new RuntimeException(I18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        if (!in_array($ratio, self::RATIOS, true)) {
            throw new RuntimeException(I18n::rawMsg('image_editor_error_ratio'));
        }
        $data = self::stored($file);
        $crops = self::crops($file);
        unset($crops[$ratio]);
        if (is_array($rect)) {
            $f = static fn (string $k): float => round(max(0.0, min(1.0, (float) ($rect[$k] ?? 0))), 5);
            if ($f('w') <= 0 || $f('h') <= 0) {
                throw new RuntimeException(I18n::rawMsg('image_editor_error_crop'));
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
     * Save the edit (empty = back to the original) and create the edited version.
     *
     * @return array<string, mixed> data for the editor (info())
     */
    public static function save(string $file, mixed $ops): array
    {
        $media = Media::get($file) ?? throw new RuntimeException(I18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        $clean = ImageEdit::normalize($ops);
        if (null === $clean) {
            throw new RuntimeException(I18n::rawMsg('image_editor_error_edit'));
        }

        foreach (['jpg', 'png'] as $ext) {
            @unlink(Path::addonData('image_editor', 'master/' . $file . '.' . $ext));
        }
        // crops per ratio apply to the previous version – keep them only if it does not change
        $keep = array_intersect_key(self::stored($file), array_flip($clean == self::ops($file) ? ['fx', 'fit', 'bg', 'crops'] : ['fx', 'fit', 'bg']));
        $stored = null;
        if ([] !== $clean) {
            $src = Path::media($file);
            $img = @imagecreatefromstring((string) file_get_contents($src));
            if (!$img instanceof GdImage) {
                throw new RuntimeException(I18n::rawMsg('image_editor_error_open'));
            }
            // apply EXIF orientation (phone photos) before the steps – as on upload in Studio
            if ('image/jpeg' === $media->type && function_exists('exif_read_data')) {
                $exif = @exif_read_data($src);
                $img = ImageEdit::orient($img, (int) ($exif['Orientation'] ?? 1));
            }
            $ow = imagesx($img);
            $oh = imagesy($img);
            $out = ImageEdit::apply($img, $clean);
            $png = in_array($media->type, ['image/png', 'image/webp'], true);
            $target = Path::addonData('image_editor', 'master/' . $file . '.' . ($png ? 'png' : 'jpg'));
            File::put($target, '');
            $ok = $png ? (imagesavealpha($out, true) && imagepng($out, $target, 6)) : imagejpeg($out, $target, 90);
            if (!$ok) {
                throw new RuntimeException(I18n::rawMsg('image_editor_error_save'));
            }
            $stored = ['ops' => $clean, 'orig' => ['w' => $ow, 'h' => $oh]];
        }
        self::store($file, null !== $stored ? $stored + $keep : $keep);

        return self::info($file);
    }

    /**
     * Save adjustment (effects, saturation, brightness, contrast, sharpness), focal point and fit.
     *
     * @return array<string, mixed> data for the editor (info())
     */
    public static function saveAdjust(string $file, mixed $fx, mixed $focus, mixed $fit, mixed $bg = ''): array
    {
        $media = Media::get($file) ?? throw new RuntimeException(I18n::rawMsg('image_editor_error_not_found'));
        if (null !== ($why = self::editable($media))) {
            throw new RuntimeException($why);
        }
        $clean = Adjust::normalize($fx);
        if (null === $clean) {
            throw new RuntimeException(I18n::rawMsg('image_editor_error_adjust'));
        }
        $data = self::stored($file);
        unset($data['fx'], $data['focus'], $data['fit'], $data['bg']);
        if ('' !== $clean) {
            $data['fx'] = $clean;
        }
        // focal point: the core's (relative to the original); the centre without one stays „none“
        if ($f = Adjust::focus($focus)) {
            $set = self::focus($file);
            $centre = 50.0 === $f['x'] && 50.0 === $f['y'];   // „reset focus“ in the dialog
            $moved = null === $set ? !$centre : abs($set['x'] - $f['x']) > 0.15 || abs($set['y'] - $f['y']) > 0.15;
            if ($moved) {   // unchanged: no rounding drift through the mapping
                self::setFocus($file, $centre ? null : $f);
            }
        }
        if ('cover' !== ($m = Adjust::fit($fit))) {
            $data['fit'] = $m;
        }
        // background of the free area only when fitting
        if ('contain' === $m && '' !== ($b = Adjust::bg($bg))) {
            $data['bg'] = $b;
        }
        self::store($file, $data);

        return self::info($file);
    }

    /** Save data (empty = clear the column), clear the Media Manager cache */
    private static function store(string $file, array $data): void
    {
        $data = array_filter($data, static fn ($v) => null !== $v && [] !== $v && '' !== $v);
        if ($data) {
            $data['at'] = time();
        }
        Sql::factory()->setQuery('UPDATE rex_media SET ' . self::COLUMN . ' = ? WHERE filename = ?', [$data ? json_encode($data, JSON_UNESCAPED_SLASHES) : null, $file]);
        MediaManager::deleteCache($file);
        Media::clearInstances($file);
    }

    /** Adjustment (canonical, '' = none) */
    public static function fx(string $file): string
    {
        return Adjust::normalize(self::stored($file)['fx'] ?? '') ?? '';
    }

    /** Focal point and fit for output: style values for <img> (object-position/-fit) – empty = the kit's default. */
    public static function imgStyle(string $file): string
    {
        $d = self::stored($file);
        $css = [];
        if ($f = self::focus($file)) {
            $css[] = 'object-position:' . $f['x'] . '% ' . $f['y'] . '%';
        }
        if ('contain' === Adjust::fit($d['fit'] ?? '')) {
            $css[] = 'object-fit:contain';
            $bg = Adjust::bg($d['bg'] ?? '');
            $backdrop = 'blur' === $bg ? self::backdropUrl($file) : null;
            if (null !== $backdrop) {
                $css[] = 'background:url("' . $backdrop . '") center/cover no-repeat';
            } elseif (str_starts_with($bg, '#')) {
                $css[] = 'background:' . $bg;
            }
        }

        return implode(';', $css);
    }

    /**
     * Data for the editor dialog (format as in KLXM Studio: url/original, dimensions, edit …).
     *
     * @return array<string, mixed>
     */
    public static function info(string $file): array
    {
        $media = Media::get($file) ?? throw new RuntimeException(I18n::rawMsg('image_editor_error_not_found'));
        $ops = self::ops($file);
        [$w, $h] = self::size($file);

        return [
            'file' => $file,
            'display' => '' !== $media->title ? $media->title : $file,
            'url' => self::url($file, 1280),
            'thumb' => self::url($file, 320),
            'base' => MediaManager::getUrl('image_editor_base', $file, max((int) (self::stored($file)['at'] ?? 0), $media->updateDate)),
            'original' => $media->getUrl(),
            'width' => $w,
            'height' => $h,
            'original_size' => ['w' => (int) $media->width, 'h' => (int) $media->height],
            'edit' => [] !== $ops ? $ops : null,
            'fx' => self::fx($file),
            'fx_label' => Adjust::label(self::fx($file)),
            'focus' => self::focus($file) ?? ['x' => 50, 'y' => 50],
            // the core's focal point of the original („x,y“, '' = none) – keeps the media pool's picker in step
            'focuspoint' => (string) (Media::get($file)->focusPoint ?? ''),
            'fit' => Adjust::fit(self::stored($file)['fit'] ?? ''),
            'bg' => Adjust::bg(self::stored($file)['bg'] ?? ''),
            'backdrop' => self::backdropUrl($file),
            'crops' => self::crops($file),
            'ratios' => self::RATIOS,
            // preview per ratio (media pool: "crops per ratio")
            'thumbs' => array_combine(self::RATIOS, array_map(static fn (string $r) => self::url($file, 320, $r), self::RATIOS)),
            'presets' => Adjust::presets(),
            'editable' => self::editable($media),
            'pool' => false,
        ];
    }

    /** Remove the edit when the original in the media pool is replaced or deleted */
    public static function forget(string $file): void
    {
        foreach (['jpg', 'png'] as $ext) {
            @unlink(Path::addonData('image_editor', 'master/' . $file . '.' . $ext));
        }
        Sql::factory()->setQuery('UPDATE rex_media SET ' . self::COLUMN . ' = NULL WHERE filename = ?', [$file]);
    }

    // ------------------------------------------------------------------ Output in templates and modules

    /**
     * <img> with edited version and srcset, optionally in a ratio (own crop or focal point).
     * AVIF/WebP is chosen by the core's Media Manager depending on the browser.
     *
     *     echo ImageEditor::img($file, '(min-width: 1200px) 600px, 100vw', '16:9');
     *     echo ImageEditor::img($file, '100vw', '21:9', ['class' => 'hero', 'priority' => true]);
     *
     * $attrs: further attributes; 'alt' overrides the media pool alt text (meta_extras: per language, decorative = empty), 'priority' => true
     * for the most important image of the page (loading="eager" fetchpriority="high" instead of lazy).
     *
     * @param array<string, string|bool> $attrs
     */
    public static function img(string $file, string $sizes = '100vw', ?string $ratio = null, array $attrs = []): string
    {
        $media = Media::get($file);
        if (!$media) {
            return '';
        }
        $attrs = self::baseAttrs($media, $attrs);
        if (null !== self::editable($media)) {
            return '<img src="' . \Redaxo\Core\View\escape($media->getUrl()) . '"' . self::attrs($attrs) . '>';
        }
        $ratio = null !== $ratio && in_array($ratio, self::RATIOS, true) ? $ratio : null;
        [$w, $h] = self::size($file, $ratio);
        // focal point/fit without style attribute (Content Security Policy): class plus <style nonce> right before it
        $css = '';
        if (null === $ratio && '' !== ($style = self::imgStyle($file))) {
            $class = 'ie-' . substr(md5($style), 0, 10);
            $attrs['class'] = trim((string) ($attrs['class'] ?? '') . ' ' . $class);
            $css = '<style nonce="' . \Redaxo\Core\View\escape(Response::getNonce()) . '">.' . $class . '{'
                . str_replace(';', ' !important;', $style) . ' !important}</style>';
        }

        return $css . '<img src="' . \Redaxo\Core\View\escape(self::url($file, 1280, $ratio)) . '" srcset="' . \Redaxo\Core\View\escape(self::srcset($file, $ratio)) . '" sizes="' . \Redaxo\Core\View\escape($sizes) . '"'
            . ($w && $h ? ' width="' . $w . '" height="' . $h . '"' : '') . self::attrs($attrs) . '>';
    }

    /**
     * <picture> with a different ratio per screen width (art direction); each ratio has its own crop.
     *
     *     echo ImageEditor::picture($file, '16:9', ['(max-width: 639px)' => '4:5'], '100vw');
     *
     * @param array<string, string> $sources media query => ratio (order = order in the markup)
     * @param array<string, string|bool> $attrs like img()
     */
    public static function picture(string $file, string $ratio, array $sources, string $sizes = '100vw', array $attrs = []): string
    {
        $media = Media::get($file);
        if (!$media || null !== self::editable($media)) {
            return self::img($file, $sizes, $ratio, $attrs);
        }
        $out = '<picture>';
        foreach ($sources as $query => $r) {
            if (in_array($r, self::RATIOS, true)) {
                [$w, $h] = self::size($file, $r);
                $out .= '<source media="' . \Redaxo\Core\View\escape($query) . '" srcset="' . \Redaxo\Core\View\escape(self::srcset($file, $r)) . '" sizes="' . \Redaxo\Core\View\escape($sizes) . '"'
                    . ($w && $h ? ' width="' . $w . '" height="' . $h . '"' : '') . '>';
            }
        }

        return $out . self::img($file, $sizes, $ratio, $attrs) . '</picture>';
    }

    /**
     * Alt text (media pool, per language), loading and decoding. Without alt text: alt="" role="presentation" – the title is
     * not an alt text.
     *
     * @param array<string, string|bool> $attrs
     * @return array<string, string>
     */
    private static function baseAttrs(Media $media, array $attrs): array
    {
        $priority = !empty($attrs['priority']);
        unset($attrs['priority']);
        if (!array_key_exists('alt', $attrs)) {
            // meta_extras rule: alt text per language, decorative = alt="", otherwise title
            $attrs['alt'] = Alt::attribute($media);
        }
        $attrs += $priority ? ['loading' => 'eager', 'fetchpriority' => 'high'] : ['loading' => 'lazy'];
        $attrs += ['decoding' => 'async'];

        return array_map('strval', $attrs);
    }

    /** @param array<string, string> $attrs */
    private static function attrs(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $k => $v) {
            if (1 === preg_match('/^[a-zA-Z_:][-a-zA-Z0-9_:.]*$/', $k)) {
                $out .= ' ' . $k . '="' . \Redaxo\Core\View\escape($v) . '"';
            }
        }

        return $out;
    }
}
