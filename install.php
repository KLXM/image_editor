<?php

/** @var rex_addon $this */

// Schritte der Bearbeitung je Medium (JSON), Fokuspunkt (gleiche Spalte wie focuspoint, vorhandene Werte bleiben)
rex_sql_table::get(rex::getTable('media'))
    ->ensureColumn(new rex_sql_column('image_editor', 'text', true))
    ->alter();
$media = rex_sql_table::get(rex::getTable('media'));
if (!$media->hasColumn('med_focuspoint')) {   // vorhandene Spalte (focuspoint) nicht verändern
    $media->addColumn(new rex_sql_column('med_focuspoint', 'varchar(20)', true))->alter();
}

Klxm\ImageEditor\ImageEditor::syncTypes();
