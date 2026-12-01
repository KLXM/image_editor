<?php

namespace Klxm\ImageEditor;

use rex;
use rex_addon;
use rex_media;
use rex_media_cache;
use rex_sql;
use rex_sql_table;

/**
 * Fokuspunkt. Einzige Quelle ist die Spalte rex_media.med_focuspoint („x,y“ in Prozent) – dieselbe wie beim AddOn
 * focuspoint. Vorhandene Werte gelten deshalb unverändert weiter, auch MediaPlace liest sie.
 */
final class Focus
{
    public const COLUMN = 'med_focuspoint';
    public const PATTERN = '/^(?<x>(?:100|[1-9]?\d)\.\d),(?<y>(?:100|[1-9]?\d)\.\d)$/';

    /** @return array{x: float, y: float}|null null = kein Fokuspunkt gesetzt */
    public static function get(string $file): ?array
    {
        $media = rex_media::get($file);

        return $media ? self::parse((string) $media->getValue(self::COLUMN)) : null;
    }

    /** @return array{x: float, y: float}|null */
    public static function parse(string $value): ?array
    {
        return 1 === preg_match(self::PATTERN, trim($value), $m) ? ['x' => (float) $m['x'], 'y' => (float) $m['y']] : null;
    }

    /** @param array{x: float, y: float}|null $focus null = Fokuspunkt entfernen */
    public static function set(string $file, ?array $focus): void
    {
        if (!self::hasColumn()) {
            return;
        }
        $value = null === $focus ? '' : sprintf('%.1F,%.1F', $focus['x'], $focus['y']);
        rex_sql::factory()->setQuery('UPDATE ' . rex::getTable('media') . ' SET ' . self::COLUMN . ' = ? WHERE filename = ?', [$value, $file]);
        rex_media_cache::delete($file);
    }

    public static function hasColumn(): bool
    {
        static $has = null;

        return $has ??= rex_sql_table::get(rex::getTable('media'))->hasColumn(self::COLUMN);
    }

    /** Ersetzt dieses AddOn das AddOn focuspoint? */
    public static function replacesFocuspoint(): bool
    {
        return !rex_addon::get('focuspoint')->isAvailable();
    }
}
