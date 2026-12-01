<?php

// Ersatz für die gleichnamige Klasse des AddOns focuspoint (nur ohne focuspoint geladen)

namespace FriendsOfRedaxo\Focuspoint;

use Klxm\ImageEditor\Focus;
use rex_effect_abstract_focuspoint;
use rex_media;

class FocuspointMedia extends rex_media
{
    /** @return list<float|int> */
    public function getFocus($metafield = null, ?array $default = null, $wh = false)
    {
        $f = Focus::get($this->getFileName());
        $fp = $f ? [$f['x'], $f['y']] : ($default ?? rex_effect_abstract_focuspoint::$mitte);

        return is_array($wh) ? rex_effect_abstract_focuspoint::rel2px($fp, $wh) : ($wh ? rex_effect_abstract_focuspoint::rel2px($fp, [$this->getWidth(), $this->getHeight()]) : $fp);
    }

    public function hasFocus($metafield = null)
    {
        return null !== Focus::get($this->getFileName());
    }
}
