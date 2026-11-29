# AGENTS.md – Regeln für Beiträge (Menschen und KI)

**klxm/image_editor** ist die zerstörungsfreie Bildbearbeitung für den Medienpool von REDAXO 6 (Zuschneiden,
Drehen, Entzerren, Anpassen, Fokuspunkt, Ausschnitt je Bildformat; aus KLXM Studio). Composer: `klxm/image_editor`,
verlangt `redaxo/core` ^6, `ext-gd` und `klxm/meta_extras` (Alt-Texte). Unabhängig von fluid: die Anbindung an fluid
(Dialog) liegt in fluid_plus – hier kein Code für fluid.

## Aufbau

- `src/` (Namespace `Klxm\ImageEditor\`): `ImageEditorAddon` (Spalte `rex_media.image_editor`, Extension Points
  `MediaUpdated`, `MediaDeleted`, `MediaDetailSidebar`), `ImageEditor` (öffentliche API: `img()`, `picture()`, `url()`,
  `srcset()`, `shareUrl()`, `backdropUrl()`, `useEdited()`), `ImageEdit` (Bearbeitungsschritte, GD/Imagick),
  `Adjust` (Anpassen), `Api` (`#[AsApiFunction('image_editor')]`).
- `src/MediaType/`: Media-Manager-Typen über `#[AsMediaType]` (`image_editor_*`, `image_editor_16x9_960` …).
- `resources/js/` Quellen → `assets/image-editor.js` (esbuild, Befehl im README); `assets/image-editor.css`.
- `lang/` Texte, `docs/screenshots/` Bilder für das README.
- Gespeichert werden nur die Schritte (JSON in `rex_media.image_editor`), das Original bleibt unverändert.

## Regeln

- Anmeldung über Attribut-Klassen des Cores (`#[AsMediaType]`, `#[AsApiFunction]`); eigene Attribute tragen den
  AddOn-Namen.
- Texte nur über `lang/de_de.lang` und `lang/en_gb.lang` (beide pflegen; Oberfläche `image_editor_ui_*`). Oberfläche
  in der Sprache der Redaktion, Besuchertexte in der Sprache der Seite, Konsole und Maschinenausgaben englisch.
- Code-Kommentare sind hier bisher deutsch (aus KLXM Studio übernommen); Commit-Texte englisch (`fix: …`,
  `docs: …`); `CHANGELOG.md` und README deutsch.
- Backend nur mit Komponenten und Styles des Cores; alle KLXM-AddOns einheitlich aufgebaut.
- Redaktion arbeitet auf der Website (fluid); Medien sind die Ausnahme und bleiben im Medienpool.
- CSP: keine Inline-Skripte, keine `style`-Attribute im Frontend-HTML (dynamische Werte per `data-css`/CSSOM).
- Schema nur additiv ändern; Testdateien des Cores (`tests/`, `.tools/fixtures`) nie ändern.
- Paketnamen nie umbenennen, veröffentlichte Tags nie verschieben; neue Version `1.0.0-beta.N`, Release auf
  GitHub mit Text aus `CHANGELOG.md`. Zweig `5.x` ist die REDAXO-5-Fassung – nicht mit `main` mischen.
- README: Hinweis „Kompatibel mit fluid“ und Screenshots; GitHub-Beschreibung beginnt mit „REDAXO 6 AddOn :: “.
- Keine Geheimnisse, Kundendaten oder Kundenbilder in Repo, Beispielen und Commits.

## Prüfen vor dem Commit

- `php -l` auf geänderte PHP-Dateien.
- JS geändert: neu bauen (esbuild-Befehl im README, Abschnitt „Für Entwickler“), `assets/` mit committen.
- In einer REDAXO-6-Installation: Bild im Medienpool bearbeiten, Ausgabe über `index.php?rex_media_type=…` prüfen,
  mit GD und (falls vorhanden) Imagick.
- Eintrag in `CHANGELOG.md`, README nachziehen.
