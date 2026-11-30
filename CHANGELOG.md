# Changelog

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
