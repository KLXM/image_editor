<?php

/*
 * Ersatz für die gleichnamige Klasse des AddOns focuspoint (FriendsOfREDAXO, MIT) – nur geladen, wenn focuspoint nicht
 * aktiv ist. Basis eigener Effekte, die einen Fokuspunkt brauchen.
 */

use Klxm\ImageEditor\Focus;

abstract class rex_effect_abstract_focuspoint extends rex_effect_abstract
{
    public const MED_DEFAULT = Focus::COLUMN;
    public const META_FIELD_TYPE = 'Focuspoint (AddOn)';
    public const MM_TYPE = 'focuspoint_media_detail';
    public const HTML_PATTERN = '^(100|[1-9]?[0-9])\.[0-9],(100|[1-9]?[0-9])\.[0-9]$';
    public const PATTERN = Focus::PATTERN;
    /** @var array{float, float} */
    public static array $mitte = [50.0, 50.0];

    /** @return array{float, float}|false */
    public static function str2fp(string $xy, ?array $wh = null)
    {
        $f = Focus::parse($xy);
        if (null === $f) {
            return false;
        }

        return null === $wh ? [$f['x'], $f['y']] : self::rel2px([$f['x'], $f['y']], $wh);
    }

    /** @return array{int, int} Prozent => Pixel (Rechnung wie focuspoint) */
    public static function rel2px(array $xy, array $wh)
    {
        return [(int) round(($wh[0] - 1) * $xy[0] / 100), (int) round(($wh[1] - 1) * $xy[1] / 100)];
    }

    public function getDefaultFocus(?array $default = null, ?array $wh = null)
    {
        $fp = self::str2fp((string) ($this->params['focus'] ?? '')) ?: ($default ?? self::$mitte);

        return null === $wh ? $fp : self::rel2px($fp, $wh);
    }

    /** Leer bei „default …“: dann gilt immer die Koordinate des Effekts */
    public function getMetaField()
    {
        $meta = (string) ($this->params['meta'] ?? self::MED_DEFAULT);

        return str_starts_with($meta, 'default ') ? '' : $meta;
    }

    public function getFocus($media = null, ?array $default = null, ?array $wh = null)
    {
        $file = $media instanceof rex_media ? $media->getFileName() : $this->media->getMediaFilename();
        $f = '' !== $this->getMetaField() ? Focus::get($file) : null;
        $fp = $f ? [$f['x'], $f['y']] : $this->getDefaultFocus($default);

        return null === $wh ? $fp : self::rel2px($fp, $wh);
    }

    public function getParams()
    {
        return [
            ['label' => rex_i18n::msg('image_editor_focus_field'), 'name' => 'meta', 'type' => 'select', 'options' => [self::MED_DEFAULT, 'default => ' . rex_i18n::msg('image_editor_focus_fallback')], 'default' => self::MED_DEFAULT],
            ['label' => rex_i18n::msg('image_editor_focus_fallback'), 'name' => 'focus', 'type' => 'string', 'notice' => rex_i18n::msg('image_editor_focus_notice'), 'attributes' => ['pattern' => self::HTML_PATTERN]],
        ];
    }
}
