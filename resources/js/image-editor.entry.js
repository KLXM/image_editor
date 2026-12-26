/*
 * klxm/image_editor – image editor from KLXM Studio (_imageedit.js, MIT) for REDAXO: window.ImageEditor.
 *
 *   ImageEditor.open({ file, api, tool })   open the dialog → Promise: saved data (item) or undefined
 *   ImageEditor.adjust({ file, api, tab })  dialog "Adjust image" (tab: adjust | focus)
 *   ImageEditor.crop({ file, api, ratio })   crop per aspect ratio (16:9, 4:3 …) – ratio = preselected ratio
 *   ImageEditor.setLayer(el)                layer for the dialog (e.g. Shadow DOM of an editor); include the CSS there
 *   ImageEditor.init(scope)                 connect toolbars [data-image-editor] in the backend (media pool)
 *
 * API (assets: ImageEditorAddon::config()['api']): POST file, action=info|save, ops → { ok, item | error }.
 */
import { editImage, EDIT_TOOLS } from './_imageedit.js';
import { setLayer, applyCss } from './_shadow.js';
import { adjustImage } from './_adjust.js';
import { cropImage } from './_crop.js';
import { t, setTexts, hasTexts } from './_i18n.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const LABELS = () => ({ crop: t('Zuschneiden'), rotate: t('Drehen'), flip: t('Spiegeln'), straighten: t('Ausrichten'), perspective: t('Entzerren') });

async function call(api, data) {
  const fd = new FormData();
  for (const [k, v] of Object.entries(data)) fd.append(k, typeof v === 'string' ? v : JSON.stringify(v));
  // texts of the interface in the user's language: the first call asks for them if the page did not provide them
  if (!hasTexts()) fd.append('i18n', '1');
  let res;
  try {
    res = await fetch(String(api).replace(/&amp;/g, '&'), { method: 'POST', body: fd, credentials: 'same-origin' });
  } catch {
    throw new Error(t('Keine Verbindung zum Server.'));
  }
  const json = await res.json().catch(() => ({ ok: false, error: t('Sitzung abgelaufen – bitte die Seite neu laden.') }));
  if (json.i18n) setTexts(json.i18n);
  if (!json.ok) throw new Error(json.error || t('Unbekannter Fehler.'));
  return json.item;
}

async function open({ file, api, tool = 'crop' }) {
  const m = await call(api, { file, action: 'info' });
  if (m.editable) throw new Error(m.editable);
  return editImage(m, {
    tool,
    save: async (ops) => ({ item: await call(api, { file, action: 'save', ops: JSON.stringify(ops || {}) }) }),
  });
}

/** Dialog "Adjust image" (effects, sliders, focal point, fit) → Promise: item or undefined */
async function adjust({ file, api, tab = 'adjust' }) {
  const m = await call(api, { file, action: 'info' });
  if (m.editable) throw new Error(m.editable);
  return adjustImage(m, {
    tab,
    save: (v) => call(api, { file, action: 'adjust', fx: v.fx, focus: JSON.stringify(v.focus), fit: v.fit, bg: v.bg || '' }),
  });
}

/** Crop per aspect ratio → Promise: item (after the last saved ratio) or undefined */
async function crop({ file, api, ratio = '' }) {
  const m = await call(api, { file, action: 'info' });
  if (m.editable) throw new Error(m.editable);
  return cropImage(m, {
    ratio,
    only: ratio,
    save: (r, rect) => call(api, { file, action: 'crop', ratio: r, rect: JSON.stringify(rect) }),
  });
}

const FIT_LABEL = () => ({ cover: t('Füllen (zuschneiden) – wie im Kit'), contain: t('Einpassen (ganzes Bild im Rahmen)'), original: t('Originalformat (Rahmen passt sich an)') });

/**
 * The core's focal point picker in the same form (media pool detail view): show the value saved here, so that
 * „update“ does not overwrite it with the old one. The core stores the point relative to the original („x,y“).
 */
function syncCorePicker(box, value) {
  const picker = box.closest('form')?.querySelector('[data-rex-focuspoint]');
  const input = picker?.querySelector('input[type="hidden"]');
  if (!input || typeof value !== 'string' || input.value === value) return;
  input.value = value;
  const marker = picker.querySelector('.rex-focuspoint-marker');
  const [x, y] = value.split(',').map(Number);
  if (marker && value) { marker.style.left = `${x}%`; marker.style.top = `${y}%`; marker.removeAttribute('data-unset'); }
  else marker?.setAttribute('data-unset', '');
  const output = picker.querySelector('output');
  if (output) output.textContent = value ? `${x.toFixed(1)} % / ${y.toFixed(1)} %` : output.dataset.rexFocuspointNone || '';
}

/**
 * Media pool (sidebar of an image, below the core's preview with its focal point picker), like the media library in
 * KLXM Studio: tools, "crops per ratio" (click opens the crop of that ratio), adjust and display in the frame.
 */
function init(scope = document) {
  scope.querySelectorAll('[data-image-editor]').forEach(async (box) => {
    if (box.dataset.ieReady) return;
    box.dataset.ieReady = '1';
    const cfg = JSON.parse(box.dataset.imageEditor);
    const state = box.querySelector('[data-image-editor-state]');
    const fail = (err) => { if (state) { state.textContent = err.message; state.classList.add('ie-help--error'); } };
    let m;
    try { m = await call(cfg.api, { file: cfg.file, action: 'info' }); } catch (err) { fail(err); return; }

    const render = () => {
      const labels = LABELS(), fits = FIT_LABEL();
      syncCorePicker(box, m.focuspoint);
      box.innerHTML = `
        ${m.edit ? `<p class="image-editor-preview"><img src="${esc(m.url)}" alt="" loading="lazy"></p>` : ''}
        <p class="ie-orig"><a href="${esc(m.original)}" target="_blank" rel="noopener">${esc(t('Original ansehen'))}</a>${m.original_size ? ` · ${m.original_size.w} × ${m.original_size.h} px` : ''}</p>
        <div class="ie-bar" role="toolbar" aria-label="${esc(t('Bild bearbeiten'))}">${EDIT_TOOLS.map((k) => `<button type="button" class="ie-bar__btn" data-ie-tool="${k}"><span>${esc(labels[k])}</span></button>`).join('')}</div>
        <h4 class="ie-sec">${esc(t('Zuschnitte je Format'))} <small>– ${esc(t('klicken zum Zoomen und Zuschneiden'))}</small></h4>
        <div class="ie-thumbs">${(m.ratios || []).map((r) => `<button type="button" class="ie-thumb${m.crops?.[r] ? ' is-set' : ''}" data-ie-ratio="${r}" title="${esc(m.crops?.[r] ? t('Eigener Ausschnitt') : t('Automatisch (Fokuspunkt)'))}">
          <span class="ie-thumb__img" data-css="aspect-ratio:${r.replace(':', '/')}"><img src="${esc(m.thumbs?.[r] || '')}" alt="" loading="lazy"></span><span class="ie-thumb__r">${r}</span></button>`).join('')}</div>
        <h4 class="ie-sec">${esc(t('Anpassen'))} <small>– ${esc(t('Effekte, Sättigung, Helligkeit, Kontrast, Schärfe'))}</small></h4>
        <p class="ie-row"><span>${esc(m.fx_label || t('Original (ohne Anpassung)'))}</span><button type="button" class="rex-button" data-size="xs" data-ie-adjust="adjust">${esc(t('Anpassen …'))}</button></p>
        <h4 class="ie-sec">${esc(t('Darstellung im Rahmen'))} <small>– ${esc(t('füllen, einpassen oder Originalformat'))}</small></h4>
        <p class="ie-row"><span>${esc(fits[m.fit] || fits.cover)}</span><button type="button" class="rex-button" data-size="xs" data-ie-adjust="focus">${esc(t('Rahmen …'))}</button></p>
        <p class="ie-help" data-image-editor-state>${m.edit || m.fx ? `<strong>${esc(t('Bearbeitet'))}</strong> – ${esc(t('das Original bleibt erhalten.'))}` : esc(t('Das Original bleibt immer erhalten.'))}</p>`;
      applyCss(box);
    };
    render();

    box.addEventListener('click', async (e) => {
      const b = e.target.closest('[data-ie-tool],[data-ie-adjust],[data-ie-ratio]');
      try {
        if (!b) return;
        const item = b.dataset.ieAdjust
          ? await adjust({ file: cfg.file, api: cfg.api, tab: b.dataset.ieAdjust })
          : b.dataset.ieRatio ? await crop({ file: cfg.file, api: cfg.api, ratio: b.dataset.ieRatio })
          : await open({ file: cfg.file, api: cfg.api, tool: b.dataset.ieTool });
        if (!item) return;
        m = item.ratios ? item : await call(cfg.api, { file: cfg.file, action: 'info' });
        render();
      } catch (err) {
        fail(err);
      }
    });
  });
}

window.ImageEditor = { open, adjust, crop, init, setLayer, setTexts };
if (document.readyState !== 'loading') init(document);
else document.addEventListener('DOMContentLoaded', () => init(document));
// backend: the core announces new markup (e.g. the media pool detail view in the overlay) with "rex:ready"
document.addEventListener('rex:ready', (e) => init(e.target instanceof Element ? e.target : document));
