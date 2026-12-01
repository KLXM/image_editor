<?php

namespace Klxm\ImageEditor;

use rex_i18n;

/** Oberflächentexte: deutscher Text => Text in der Sprache der Person (Schlüssel image_editor_ui_* aus lang/de_de.lang). */
final class Texts
{
    /** @return array<string, string> */
    public static function all(): array
    {
        static $cache = [];
        $locale = rex_i18n::getLocale();
        if (isset($cache[$locale])) {
            return $cache[$locale];
        }
        $out = [];
        foreach (file(dirname(__DIR__) . '/lang/de_de.lang', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('~^(image_editor_ui_\w+)\s*=\s*(.*)$~', $line, $m)) {
                $out[trim($m[2])] = rex_i18n::rawMsg($m[1]);
            }
        }

        return $cache[$locale] = $out;
    }
}
