<?php

/*
 * Ersatz für den Effekt focuspoint_fit des AddOns focuspoint (FriendsOfREDAXO, MIT; Rechnung von dort übernommen) – nur
 * geladen, wenn focuspoint nicht aktiv ist. Bestehende Media-Manager-Typen, media_srcset und builder laufen unverändert
 * weiter; zusätzlich gelten die bearbeitete Fassung und der eigene Ausschnitt je Format.
 */

use Klxm\ImageEditor\ImageEditor;

class rex_effect_focuspoint_fit extends rex_effect_abstract_focuspoint
{
    public const PATTERN = '^([1-9]\d*\s*(px)?|(100|[1-9]?\d)(\.\d)?\s*%|[1-9]\d*\s*fr)$';
    /** @var list<string> */
    private array $optionsZoom = ['0%', '25%', '50%', '75%', '100%'];
    private int $targetByAR = 0;

    public function getName()
    {
        return rex_i18n::msg('image_editor_effect_fit');
    }

    public function execute()
    {
        $this->media->asImage();
        $gdimage = $this->media->getImage();
        $sw = $this->media->getWidth();
        $sh = $this->media->getHeight();
        $sr = $sw / $sh;

        [$fx, $fy] = $this->getFocus(null, $this->getDefaultFocus(), [$sw, $sh]);

        $this->targetByAR = 0;
        $dw = $this->decodeSize($this->params['width'], $sw);
        $dh = $this->decodeSize($this->params['height'], $sh);
        if (null === $dw && null === $dh) {
            return;
        }
        if (1 === $this->targetByAR) {
            return;
        }

        switch ($this->params['zoom']) {
            case $this->optionsZoom[1]: $zoom = 0.25;
                break;
            case $this->optionsZoom[2]: $zoom = 0.5;
                break;
            case $this->optionsZoom[3]: $zoom = 0.75;
                break;
            case $this->optionsZoom[4]: $zoom = 1;
                break;
            default: $zoom = 0;
        }

        $dw = null === $dw ? $dh * $sr : $dw;
        $dh = null === $dh ? $dw / $sr : $dh;
        $dr = $dw / $dh;
        $too_wide = ($sr >= $dr);
        if (2 === $this->targetByAR) {
            $dw = $too_wide ? floor($sh * $dr) : $sw;
            $dh = $too_wide ? $sh : floor($sw / $dr);
            $zoom = 0;
        }

        $cw = $dw;
        $ch = $dh;
        if ($sw < $cw || $sh < $ch) {
            $scale = ($too_wide ? $sh / $dh : $sw / $dw);
            $cw = floor($cw * $scale);
            $ch = floor($ch * $scale);
        }

        if (0 < $zoom) {
            $faktor = $too_wide ? (($sh - $ch) * $zoom + $ch) / $ch : (($sw - $cw) * $zoom + $cw) / $cw;
            $cw = floor($cw * $faktor);
            $ch = floor($ch * $faktor);
        }

        $cx = $fx - floor($cw / 2);
        $cy = $fy - floor($ch / 2);
        $cx = min($sw - $cw, max(0, $cx));
        $cy = min($sh - $ch, max(0, $cy));

        // eigener Ausschnitt der Redaktion für genau dieses Format
        if (null !== ($box = $this->ownCrop($sw, $sh))) {
            [$cx, $cy, $cw, $ch] = $box;
            if (2 === $this->targetByAR) {
                [$dw, $dh] = [$cw, $ch];
            }
        }

        if (function_exists('ImageCreateTrueColor')) {
            $des = @imagecreatetruecolor((int) $dw, (int) $dh);
        } else {
            $des = @imagecreate((int) $dw, (int) $dh);
        }

        if (false === $des) {
            return;
        }
        $this->keepTransparent($des);
        imagecopyresampled($des, $gdimage,
            0, 0, (int) $cx, (int) $cy,
            (int) $dw, (int) $dh, (int) $cw, (int) $ch);
        $this->media->setImage($des);
        $this->media->refreshImageDimensions();

    }

    /** @return array{int, int, int, int}|null x, y, Breite, Höhe */
    private function ownCrop(int $sw, int $sh): ?array
    {
        $w = trim((string) ($this->params['width'] ?? ''));
        $h = trim((string) ($this->params['height'] ?? ''));
        if (!preg_match('/^(\d+)\s*(px|fr)?$/', $w, $mw) || !preg_match('/^(\d+)\s*(px|fr)?$/', $h, $mh) || ($mw[2] ?? '') !== ($mh[2] ?? '')) {
            return null;
        }
        $ratio = ImageEditor::ratioOf((int) $mw[1], (int) $mh[1]);
        $file = $this->media->getMediaFilename();

        return null !== $ratio && isset(ImageEditor::crops($file)[$ratio]) ? ImageEditor::cropBox($file, $ratio, $sw, $sh) : null;
    }

    public function getParams()
    {
        $notice = rex_i18n::msg('image_editor_fit_size_notice');

        return [...parent::getParams(),
            ['label' => rex_i18n::msg('image_editor_width'), 'name' => 'width', 'type' => 'int', 'notice' => $notice, 'attributes' => ['pattern' => self::PATTERN]],
            ['label' => rex_i18n::msg('image_editor_height'), 'name' => 'height', 'type' => 'int', 'notice' => $notice, 'attributes' => ['pattern' => self::PATTERN]],
            ['label' => rex_i18n::msg('image_editor_zoom'), 'name' => 'zoom', 'type' => 'select', 'options' => $this->optionsZoom],
        ];
    }

    public function decodeSize($value, $ref = 0)
    {
        $value = trim($value);
        if (0 === preg_match('/' . self::PATTERN . '/', $value)) {
            return null;
        }
        if (str_contains($value, '%')) {
            $value = trim(str_replace('%', '', $value));
            $value = (float) $value;
            $value = max(0, min(100, $value));
            if (0 < $ref) {
                $value = $ref * $value / 100;
            }
            return (float) $value;
        }
        if (str_contains($value, 'fr')) {
            $value = trim(str_replace('fr', '', $value));
            ++$this->targetByAR;
            return (int) $value;
        }
        return (int) trim(str_replace('px', '', $value));
    }
}
