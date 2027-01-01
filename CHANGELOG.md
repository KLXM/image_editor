# Changelog

## 1.0.0-beta.7 – 2027-01-01

- **Hintergrund beim Einpassen:** Unter „Fokus & Einpassen“ gibt es beim Einpassen jetzt die Wahl, was die freie Fläche im Rahmen füllt – nichts (durchsichtig), eine unscharfe Version des Bildes oder eine Farbe. Die Vorschau in den Rahmen zeigt es sofort; auf der Website setzt `ImageEditor::imgStyle()` den Hintergrund (gespeichert als `bg` neben `fit`, API `adjust` mit `bg`).

## 1.0.0-beta.6 – 2026-12-22

- **Fokuspunkt des Cores:** Der Medienpool von REDAXO 6 hat jetzt einen eigenen Fokuspunkt (`Media::$focusPoint`). image_editor nutzt ihn statt eines eigenen: Gesetzt wird er im Medienpool mit dem Werkzeug des Cores oder wie bisher im Editor („Fokus & Einpassen“, auch auf der Website mit fluid plus) – beides ist derselbe Wert. Der Core misst ihn am Original, image_editor rechnet ihn auf das bearbeitete Bild um (Entzerren, Spiegeln, Drehen, Zuschnitt). So bleibt er auch nach einem neuen Zuschnitt an derselben Stelle im Motiv.
- Bisherige Fokuspunkte von image_editor werden beim Update (`console migrate`) einmalig in den Fokuspunkt des Cores übernommen, sofern dort noch keiner gesetzt ist.
- Medienpool: Der Kasten „Bild bearbeiten“ steht unter der Vorschau des Cores, statt sie zu ersetzen; nach dem Speichern im Editor zeigt der Fokuspunkt des Cores den neuen Wert, „aktualisieren“ überschreibt ihn nicht.
- **Verlangt** den REDAXO-Core ab Stand 22.12.2026 (Fokuspunkt im Medienpool, #6903).

## 1.0.0-beta.5 – 2026-11-30

- **Bilder laden beim ersten Aufruf deutlich schneller:** WebP statt AVIF. Eine AVIF-Datei zu erzeugen dauert mehrere Sekunden, WebP etwa eine halbe. Wer AVIF möchte: `ImageEditor::$formats = [Format::AVIF, Format::WEBP]` in `Project::configure()`.
- Mehr Größen für passendere Bilder: 480, 800 und 1600 Pixel, auch in allen Seitenverhältnissen.

## 1.0.0-beta.4 – 2026-11-28

- **Autark:** Die Anbindung an fluid (Dialog, Adapter-Skript, Texte) liegt jetzt in fluid_plus. image_editor enthält keinen Code mehr für fluid.

## 1.0.0-beta.3 – 2026-11-28

- Verlangt `klxm/meta_extras` (bisher `klxm/klxm_meta`, umbenannt; Alternativtexte unverändert).

## 1.0.0-beta.2 – 2026-11-28

- **Anbindung an fluid als Dialog** (`FluidDialog` mit `#[AsFluidDialog]`, `assets/fluid-dialog.js`): Bearbeiten, Anpassen und Ausschnitt an Bildern auf der Website und in Medienfeldern; Vorschau mit Bearbeitung. Die Beschriftungen kommen jetzt aus image_editor. Ohne fluid ändert sich nichts.
- Deutsch und Englisch durchgehend (Oberfläche in der Sprache der Redakteurin).

## 1.0.0-beta.1 – 2026-11-18

Erste Fassung für REDAXO 6 (aus KLXM Studio, MIT).

- Zerstörungsfreie Bildbearbeitung im Medienpool: Zuschneiden, Drehen, Spiegeln, Ausrichten, Entzerren, Anpassen
  (Effekte, Sättigung, Helligkeit, Kontrast, Schärfe), Fokuspunkt/Einpassen; das Original bleibt unverändert
- Ausschnitt je Bildformat (16:9, 4:3, 1:1, 4:5 …) mit Ausgabe über den Media Manager (AVIF/WebP, srcset)
- `ImageEditor::img()` mit Alternativtext nach der Regel von klxm_meta (je Sprache, dekorativ = leer, sonst Titel)
- Bearbeiten auf der Website zusammen mit fluid
