# Changelog

## 1.0.0-beta.11 – 2026-12-02

- **Logos untereinander:** Neuer Reiter „Untereinander“ in „Als Logo einpassen“ mit eigener Größe und eigenem Innenabstand für Logos ohne festen Rahmen (z. B. Seitenspalte). `Logo::html(…, 'auto')` nutzt diese Werte, ohne sie gelten wie bisher die von „Nebeneinander“. Gespeichert als `logo_stack`; `Logo::settings($file, true)`, `Logo::isStackSet()`. `Logo::save()` ändert „Untereinander“ nur, wenn `stack` mitgeschickt wird. Bearbeiten und „Original wiederherstellen“ behalten die Werte.

## 1.0.0-beta.10 – 2026-12-02

- Der eigene Ausschnitt „Original“ gilt auch in Typen, die nur verkleinern (z. B. Newsletter- und Teilen-Bilder).

## 1.0.0-beta.9 – 2026-12-02

- Neun Media-Manager-Typen weniger: Formate stehen in der Adresse (`image_editor__16x9__640`), ein Typ genügt. Frühere Adressen (`image_editor_16x9__640`) gelten weiter.

## 1.0.0-beta.8 – 2026-12-01

- `Logo::html()`: Option `settings` überschreibt Größe, Lage und Innenabstand eines Logos nur für diese Ausgabe.
- `Logo::html()`: Seitenverhältnis `auto` (ohne festen Rahmen, Höhe folgt dem Logo) mit `align` left/center.
- Einpassen: Gibt es in der Kategorie keine anderen Logos, erscheinen zum Vergleich Logos aus anderen Kategorien.

## 1.0.0-beta.7 – 2026-12-01

- **Fokuspunkt & Zuschnitte** in einem Dialog: großes Bild mit verschiebbarem Punkt, alle Formate folgen sofort. Ein Klick auf ein Format öffnet dessen Ausschnitt. Ein Klick auf die Vorschau verstellt den Fokuspunkt nicht mehr.

## 1.0.0-beta.6 – 2026-12-01

- **Als Logo einpassen**: Logos unterschiedlicher Form (JPG, PNG, WebP, SVG, GIF) in einen Rahmen mit festem Seitenverhältnis. Größe nach optischer Fläche, Leerrand wird erkannt, Rasterbilder werden nie vergrößert. Einstellbar je Logo: Größe, Lage, Innenabstand, Hintergrund, Rand. Ausgabe mit `Logo::html()`, eigene Hintergründe über `IMAGE_EDITOR_LOGO_STYLES`.

## 1.0.0-beta.5 – 2026-12-01

- MediaPlace: Vorschau mit Fokuspunkt oben, Werkzeuge unter Titel und Metadaten (`MEDIAPLACE_DETAIL_TOOLS`).
- Vollbild unabhängig vom Backend-CSS zentriert.

## 1.0.0-beta.4 – 2026-12-01

Wieder der volle Umfang, Stand REDAXO 6. Grundlage ist beta2; der schlanke Umfang von beta3 entfällt.

**Achtung:** Der Namensraum heißt wie in REDAXO 6 `Klxm\ImageEditor` (vorher `FriendsOfRedaxo\ImageEditor`). PHP ab 8.2.

### Neu
- **Ersetzt das AddOn focuspoint**: stellt `focuspoint_fit` bereit, bestehende Media-Manager-Typen, media_srcset und builder laufen weiter. Werte bleiben in `med_focuspoint`. Übernahme mit `image_editor:takeover-focuspoint`.
- Bearbeitung, eigener Ausschnitt und Anpassung wirken in **allen** Media-Manager-Typen (Ausnahmen: Einstellung `exclude_types`).
- Format **Original** bei den Zuschnitten und im Werkzeug „Zuschneiden“.
- **Regler** mit Farbverlauf: Lichter, Tiefen, Schwarz- und Weißpunkt, Mitteltöne, Farbtemperatur, Tönung, Vignette; Weißabgleich mit Pipette, automatische Tonwerte.
- Kompakte Werkzeuge an der Vorschau, Rückgängig beim Fokuspunkt, „Original wiederherstellen“, Deutsch und Englisch.
- MediaPlace: ab 3.3 über `MEDIAPLACE_DETAIL_PREVIEW` direkt an der Vorschau, sonst als Feld.
- Typen `image_editor_share` (1200 × 630) und `image_editor_backdrop`.

### Behoben
- Ersetzte Dateien werden am Inhalt erkannt: neu berechnet oder verworfen, was nicht mehr passt.
- Der Fokuspunkt wandert beim Drehen, Spiegeln und Zuschneiden mit.
- Adressen ändern sich mit Fokuspunkt und Bearbeitung (Browser-Cache).
- Über eine Kachel geöffnet ist das Format im Ausschnitt-Dialog fest.

## 1.0.0-beta2 – 2026-10-14

Ideen aus media_srcset übernommen:
- Breiten ohne eigene Stufe werden aufgerundet, statt die volle Größe zu liefern. Das `srcset` reicht bis zur Breite der Quelle.
- `img()`: Alt-Text-Regel wie media_srcset (kein Titel; `role="presentation"`), Option `priority` für das wichtigste Bild der Seite.
  Achtung: Den Alt-Text übergibt man jetzt über `['alt' => …]` statt als vierten Parameter.
- Neu `picture()` für ein anderes Format je Bildschirmbreite.
- focuspoint: Fokus wird in `med_focuspoint` mitgeschrieben bzw. von dort übernommen.
- Neuer Typ `image_editor_edit` als Vorverarbeitung, z. B. in Sets von media_srcset (`chain`).
- Läuft neben media_srcset: Anfragen `image_editor_*__breite` entscheidet image_editor selbst.

## 1.0.0-beta1 – 2026-10-14

Erste Fassung für REDAXO 5, übertragen aus image_editor für REDAXO 6.

- Bildeditor im Medienpool: Zuschneiden, Drehen, Spiegeln, Ausrichten, Entzerren (zerstörungsfrei).
- Fokuspunkt per Klick ins Bild.
- Zuschnitte je Format mit eigenem Ausschnitt.
- Anpassen und Darstellung im Rahmen.
- Media-Manager-Typen `image_editor*` mit Effekt „Bildeditor“; Breiten als `typ__breite`.
- Zusammenarbeit mit media_negotiator (AVIF/WebP je Browser, Cache je Format), sonst WebP.
- `ImageEditor::img()`, `::url()`, `::srcset()` für Module und Templates.
