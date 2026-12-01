<?php

namespace Klxm\ImageEditor\Command;

use Klxm\ImageEditor\Focus;
use rex;
use rex_addon;
use rex_console_command;
use rex_file;
use rex_media_cache;
use rex_path;
use rex_sql;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Bereitet die Deinstallation des AddOns focuspoint vor: Dessen Deinstallation löscht das Metafeld samt Spalte und Werten.
 * Dieser Befehl sichert die Werte und nimmt nur den Metafeld-Eintrag heraus – die Spalte bleibt und gehört image_editor.
 */
final class TakeoverFocuspoint extends rex_console_command
{
    protected function configure(): void
    {
        $this->setDescription('Fokuspunkte von focuspoint übernehmen (danach focuspoint deinstallieren)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'ausführen, sonst nur Probelauf');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->getStyle($input, $output);
        if (!Focus::hasColumn()) {
            $io->error('Spalte ' . Focus::COLUMN . ' fehlt.');
            return 1;
        }
        $media = rex::getTable('media');
        $values = rex_sql::factory()->getArray("SELECT filename, " . Focus::COLUMN . " AS fp FROM $media WHERE " . Focus::COLUMN . " <> ''");
        $invalid = array_filter($values, static fn (array $v) => null === Focus::parse((string) $v['fp']));
        $io->text(count($values) . ' Fokuspunkte, davon ' . count($invalid) . ' ungültig (werden wie bisher ignoriert)');

        $fields = rex_sql::factory()->getArray(
            'SELECT f.id, f.name FROM ' . rex::getTable('metainfo_field') . ' f JOIN ' . rex::getTable('metainfo_type') . ' t ON t.id = f.type_id WHERE t.label = ?',
            ['Focuspoint (AddOn)'],
        );
        $others = array_filter($fields, static fn (array $f) => Focus::COLUMN !== $f['name']);
        if ($others) {
            $io->error('Weitere Fokuspunkt-Felder vorhanden, bitte zuerst klären: ' . implode(', ', array_column($others, 'name')));
            return 1;
        }
        if (!$fields) {
            $io->success('Metafeld ist bereits übernommen.');
            return 0;
        }
        if (!$input->getOption('apply')) {
            $io->note('Probelauf: Metafeld-Eintrag würde entfernt, Spalte und Werte bleiben (--apply).');
            return 0;
        }

        $file = 'focuspoint-' . date('Ymd-His') . '.json';
        if (!rex_file::put(rex_path::addonData('image_editor', $file), (string) json_encode($values, JSON_THROW_ON_ERROR))) {
            $io->error('Sicherung konnte nicht geschrieben werden – abgebrochen.');
            return 1;
        }
        rex_sql::factory()->setQuery('DELETE FROM ' . rex::getTable('metainfo_field') . ' WHERE name = ?', [Focus::COLUMN]);
        foreach ($values as $v) {
            rex_media_cache::delete((string) $v['filename']);
        }
        $io->success("Übernommen. Sicherung: $file" . (rex_addon::get('focuspoint')->isAvailable() ? '. Jetzt: package:uninstall focuspoint' : ''));
        return 0;
    }
}
