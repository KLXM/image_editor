# image_editor für REDAXO 5

> **Zweig `5.x` = REDAXO 5.** Die Version für REDAXO 6 liegt im Zweig [`main`](https://github.com/KLXM/image_editor).

Bilder im Medienpool bearbeiten, ohne das Original zu ändern: **Zuschneiden, Drehen, Spiegeln, Ausrichten, Entzerren, Anpassen**, dazu **Fokuspunkt** und **eigener Ausschnitt je Format**. Gespeichert werden nur die Schritte.

## Installation

1. Den Inhalt dieses Zweigs als Ordner `image_editor` zu den AddOns legen und im Backend installieren.
2. Empfohlen: [media_negotiator](https://github.com/FriendsOfREDAXO/media_negotiator) (AVIF/WebP), [media_srcset](https://github.com/FriendsOfREDAXO/media_srcset), [MediaPlace](https://github.com/FriendsOfREDAXO/mediaplace) ab 3.3.

Voraussetzungen: REDAXO ab 5.17, PHP ab 8.2 mit GD. Imagick ist optional.

## Umstieg von focuspoint

image_editor nutzt dieselbe Spalte `med_focuspoint` und stellt den Effekt `focuspoint_fit` bereit, solange focuspoint nicht aktiv ist. Bestehende Typen liefern dieselben Bilder.

**Wichtig:** Die Deinstallation von focuspoint löscht das Metafeld samt allen Fokuspunkten. Deshalb in dieser Reihenfolge:

```bash
bin/console image_editor:takeover-focuspoint            # Probelauf
bin/console image_editor:takeover-focuspoint --apply    # Sicherung + Übernahme
bin/console package:uninstall focuspoint
```

Andere Fokuspunkt-Metafelder als `med_focuspoint` werden nicht übernommen; der Befehl bricht dann ab.

## Bedienung

- **Fokuspunkt & Zuschnitte:** Vorschau anklicken. Im Dialog den Punkt setzen (klicken, ziehen, Pfeiltasten), alle Formate folgen sofort. Klick auf ein Format öffnet dessen Ausschnitt, „Automatisch (Fokuspunkt)“ entfernt ihn. Ändert sich das Bild selbst, werden die Ausschnitte zurückgesetzt.
- **Werkzeuge** unter der Vorschau. „Original wiederherstellen“ nimmt alles zurück.
- **Anpassen:** Doppelklick auf einen Regler setzt ihn zurück.

SVG und GIF lassen sich nicht bearbeiten, nur als Logo einpassen.

## Ausgabe

Bearbeitung, Ausschnitte (über `focuspoint_fit` und Sets mit Seitenverhältnis) und Anpassung wirken in allen Media-Manager-Typen. Direkte Adressen wie `/media/bild.jpg` zeigen das Original. Typen ausnehmen: Einstellung `image_editor/exclude_types` (Liste von Typnamen).

```php
use Klxm\ImageEditor\ImageEditor;

echo ImageEditor::img('REX_MEDIA[1]', '(min-width: 1200px) 600px, 100vw', '16:9');
echo ImageEditor::picture('REX_MEDIA[1]', '16:9', ['(max-width: 639px)' => '4:5'], '100vw');
ImageEditor::url('bild.jpg', 960, '4:3');
ImageEditor::shareUrl('bild.jpg');   // 1200 × 630, JPEG
```

Für alle Formate und Breiten gibt es nur den Typ `image_editor`, beides steht in der Adresse: `image_editor__640`, `image_editor__16x9__640` (`original`, `16x9`, `16x10`, `21x9`, `3x2`, `4x3`, `1x1`, `4x5`, `3x4`). Frühere Adressen wie `image_editor_16x9__640` gelten weiter.

## Logos

„Als Logo einpassen“ legt Größe, Lage, Innenabstand, Hintergrund und Rand je Logo fest; ohne Einstellung gilt die Automatik. Das Seitenverhältnis bestimmt die Ausgabe:

```php
use Klxm\ImageEditor\Logo;

echo Logo::html('logo.svg', '3:2', ['alt' => 'Name', 'sizes' => '300px', 'class' => 'partner']);
```

**Nebeneinander und untereinander:** Logos in Rahmen (Raster, Logoleiste) und Logos untereinander ohne festen Rahmen (z. B. in einer Seitenspalte) brauchen oft eine andere Größe. Der Reiter „Untereinander“ im Dialog legt dafür eine eigene Größe und einen eigenen Innenabstand fest. Ausgegeben wird das mit dem Seitenverhältnis `auto`; ohne eigene Werte gelten die von „Nebeneinander“. Hintergrund, Rand und Leerrand gelten für beide.

```php
echo Logo::html('logo.svg', 'auto', ['alt' => 'Name', 'sizes' => '280px']);   // untereinander, Höhe folgt dem Logo
Logo::settings('logo.svg', true);                                               // Werte für untereinander
```

SVG bleibt Vektor, GIF bleibt animiert. SVGs werden nicht auf dem Server gerendert; ihr Leerrand wird beim Speichern im Browser gemessen. Für E-Mails ist diese Ausgabe nicht geeignet.

## Für Entwickler

- Speicher: Spalte `rex_media.image_editor` (JSON), bearbeitete Fassung im Datenordner des AddOns, Fokuspunkt in `med_focuspoint`.
- API: `index.php?rex-api-call=image_editor` (`action` = `info`, `save`, `adjust`, `crop`, `focus`, `reset`), Rechte des Medienpools.
- Nach jeder Änderung: DOM-Ereignis `media:changed` mit `detail.filename`.
- JS: `ImageEditor.crop({ file, api, ratio, lock })`, `.open()`, `.adjust()`.
- Bauen: `npx esbuild@0.25.0 resources/js/image-editor.entry.js --bundle --minify --format=iife --target=es2020 --outfile=assets/image-editor.js`

## Lizenz

MIT – siehe [LICENSE](LICENSE). Bildeditor aus [KLXM Studio](https://github.com/KLXM-Opensource/studio) (MIT), Zuschnitt um den Fokuspunkt aus [focuspoint](https://github.com/FriendsOfREDAXO/focuspoint) (MIT), Tonwertrechnung aus [MediaPlace](https://github.com/FriendsOfREDAXO/mediaplace) (MIT).
