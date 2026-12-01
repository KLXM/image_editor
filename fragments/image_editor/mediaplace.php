<?php

/** MediaPlace-Detailansicht: Werkzeuge des Bildeditors (gespeichert wird über die eigene API).
 * @var rex_fragment $this */
$info = (array) $this->getVar('info', []);
echo Klxm\ImageEditor\ImageEditor::box((string) ($info['filename'] ?? ''));
