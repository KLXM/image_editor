@AGENTS.md

# klxm/image_editor – Orientierung für Claude Code

- Einstieg: `src/ImageEditorAddon.php` (Boot, Seitenleiste im Medienpool), `src/ImageEditor.php` (Ausgabe in
  Templates/Modulen), `src/ImageEdit.php` (Bearbeitung, `selftest()` mit Prüffällen der Geometrie).
- Doku: `README.md` – Abschnitte „In Templates und Modulen“ und „Für Entwickler“ (Speicherformat, Media-Typen, API).
- Oberfläche: `resources/js/image-editor.entry.js` (Einstieg), `_imageedit.js`, `_crop.js`, `_adjust.js`.
- Lokale Testinstallation: ein REDAXO 6 mit Medienpool und Media Manager, das AddOn per Composer-Pfad-Repository
  einbinden; nach neuen `#[AsMediaType]`-Klassen `bin/console cache:clear`.
- Bearbeitete Fassungen liegen unter `data/addons/image_editor/master/` der Installation – beim Testen ggf. löschen.
