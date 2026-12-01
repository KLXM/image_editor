/*
 * klxm/image_editor – image editor from KLXM Studio (_imageedit.js, MIT) for REDAXO: window.ImageEditor.
 *
 *   ImageEditor.open({ file, api, tool })   open the dialog → Promise: saved data (item) or undefined
 *   ImageEditor.adjust({ file, api, tab })  dialog "Adjust image" (tab: adjust | focus)
 *   ImageEditor.crop({ file, api, ratio })   crop per aspect ratio (16:9, 4:3 …) – ratio = preselected ratio, lock = no switching
 *   ImageEditor.setLayer(el)                layer for the dialog (e.g. Shadow DOM of an editor); include the CSS there
 *   ImageEditor.init(scope)                 connect toolbars [data-image-editor] in the backend (media pool)
 *
 * API (assets: ImageEditorAddon::config()['api']): POST file, action=info|save, ops → { ok, item | error }.
 */
import { editImage, EDIT_TOOLS } from './_imageedit.js';
import { setLayer, applyCss } from './_shadow.js';
import { adjustImage } from './_adjust.js';
import { cropImage } from './_crop.js';
import { logoImage } from './_logo.js';
import { ask } from './_bar.js';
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
async function adjust({ file, api, tab = 'adjust', focusTab = true }) {
  const m = await call(api, { file, action: 'info' });
  if (m.editable) throw new Error(m.editable);
  return adjustImage(m, {
    tab,
    focusTab,
    save: (v) => call(api, { file, action: 'adjust', fx: v.fx, focus: JSON.stringify(v.focus), fit: v.fit }),
  });
}

/** Crop per aspect ratio → Promise: item (after the last saved ratio) or undefined */
async function crop({ file, api, ratio = '', lock = false }) {
  const m = await call(api, { file, action: 'info' });
  if (m.editable) throw new Error(m.editable);
  return cropImage(m, {
    ratio,
    only: ratio,
    lock,
    save: (r, rect) => call(api, { file, action: 'crop', ratio: r, rect: JSON.stringify(rect) }),
  });
}

/**
 * Media pool (sidebar of an image), like the media library in KLXM Studio: preview with focal point (click into the image),
 * tools, "crops per ratio" (click opens the crop of that ratio), adjust and display in the frame.
 */
const ICONS = { crop: 'fa-crop-simple', rotate: 'fa-rotate-right', flip: 'fa-right-left', straighten: 'fa-ruler-horizontal', perspective: 'fa-vector-square', adjust: 'fa-sliders' };

/** Fit as a logo → Promise: info or undefined */
async function logo({ file, api }) {
  const m = await call(api, { file, action: 'logo' });
  return logoImage(m, { save: (s) => call(api, { file, action: 'logo_save', settings: JSON.stringify(s) }) });
}

/** Edited version in large */
function zoom(m) {
  const d = document.createElement('dialog');
  d.className = 'ie-large';
  d.setAttribute('aria-label', m.display || m.file);
  d.innerHTML = `<button type="button" class="ie-large__close" aria-label="${esc(t('Schließen'))}">×</button><img src="${esc(String(m.large || m.url).replace(/&amp;/g, '&'))}" alt="">`;
  document.body.append(d);
  d.addEventListener('click', (e) => { e.stopPropagation(); d.close(); });
  d.addEventListener('keydown', (e) => e.stopPropagation());
  d.addEventListener('close', () => d.remove());
  d.showModal();
}

/** Tells other add-ons (media pool views) that the output of a file changed. */
const changed = (filename) => document.dispatchEvent(new CustomEvent('media:changed', { detail: { filename } }));

function init(scope = document) {
  scope.querySelectorAll('[data-image-editor]').forEach(async (box) => {
    if (box.dataset.ieReady) return;
    box.dataset.ieReady = '1';
    const cfg = JSON.parse(box.dataset.imageEditor);
    const fail = (err) => { const s = box.querySelector('[data-image-editor-state]'); if (s) { s.textContent = err.message; s.classList.add('ie-help--error'); } };
    if (cfg.logo) {   // SVG, GIF: only "fit as a logo"
      box.innerHTML = `<button type="button" class="ie-tool ie-tool--wide"><i class="rex-icon fa-expand" aria-hidden="true"></i><span>${esc(t('Als Logo einpassen'))}</span></button><p class="ie-status"><span data-image-editor-state></span></p>`;
      box.querySelector('button').addEventListener('click', async (e) => {
        e.preventDefault(); e.stopPropagation();
        try { if (await logo({ file: cfg.file, api: cfg.api })) changed(cfg.file); } catch (err) { fail(err); }
      });
      return;
    }
    let m, undo = null, open_ = !cfg.compact, note = '';
    try { m = await call(cfg.api, { file: cfg.file, action: 'info' }); } catch (err) { fail(err); return; }

    const extra = cfg.compact ? document.querySelector(`[data-image-editor-tools="${CSS.escape(cfg.file)}"]`) : null;
    const render = () => {
      const f = m.focus || { x: 50, y: 50 };
      const labels = { ...LABELS(), adjust: t('Anpassen') };
      const own = Object.keys(m.crops || {}).length;
      const edited = !!(m.edit || m.fx || own);
      const active = { adjust: !!m.fx, crop: !!m.edit?.crop, rotate: !!m.edit?.rot, flip: !!(m.edit?.flip_h || m.edit?.flip_v), straighten: !!m.edit?.angle, perspective: !!m.edit?.quad };
      const preview = `
        <div class="ie-pv" data-ie-focus tabindex="0" role="group" aria-label="${esc(t('Fokuspunkt: klicken oder Pfeiltasten'))}" title="${esc(t('Ins Bild klicken: Fokuspunkt setzen'))}">
          <img src="${esc(m.url)}" alt="" draggable="false"><span class="ie-pv__dot${m.focus_set ? '' : ' is-auto'}" data-css="left:${f.x}%;top:${f.y}%"></span>
        </div>
        <p class="ie-status"><span data-image-editor-state aria-live="polite">${esc(note || (m.focus_set ? t('Fokuspunkt gesetzt') : t('Ins Bild klicken: Fokuspunkt setzen')))}</span><span class="ie-status__acts">${undo !== null ? `<button type="button" class="ie-link" data-ie-undo>${esc(t('Rückgängig'))}</button>` : m.focus_set ? `<button type="button" class="ie-link" data-ie-nofocus>${esc(t('Fokuspunkt entfernen'))}</button>` : ''}<button type="button" class="ie-zoom" data-ie-zoom title="${esc(t('Vergrößern'))}" aria-label="${esc(t('Vergrößern'))}"><i class="rex-icon fa-up-right-and-down-left-from-center" aria-hidden="true"></i></button></span></p>`;
      const tools = `
        <div class="ie-tools" role="toolbar" aria-label="${esc(t('Bild bearbeiten'))}">${[...EDIT_TOOLS, 'adjust'].map((k) => `<button type="button" class="ie-tool${active[k] ? ' is-active' : ''}" ${k === 'adjust' ? 'data-ie-adjust="adjust"' : `data-ie-tool="${k}"`}><i class="rex-icon ${ICONS[k] || ''}" aria-hidden="true"></i><span>${esc(labels[k])}</span></button>`).join('')}</div>
        <button type="button" class="ie-tool ie-tool--wide${m.logo_set ? ' is-active' : ''}" data-ie-logo><i class="rex-icon fa-expand" aria-hidden="true"></i><span>${esc(t('Als Logo einpassen'))}</span></button>
        <details class="ie-more"${open_ ? ' open' : ''}><summary>${esc(t('Zuschnitte je Format'))}${own ? ` <span class="ie-count">${own}</span>` : ''}</summary>
          <div class="ie-thumbs">${(m.ratios || []).map((r) => `<button type="button" class="ie-thumb${m.crops?.[r] ? ' is-set' : ''}" data-ie-ratio="${r}" title="${esc(m.crops?.[r] ? t('Eigener Ausschnitt') : t('Automatisch (Fokuspunkt)'))}">
            <span class="ie-thumb__img" data-css="aspect-ratio:${r === 'original' ? `${m.width}/${m.height}` : r.replace(':', '/')}"><img src="${esc(m.thumbs?.[r] || '')}" alt="" loading="lazy"></span><span class="ie-thumb__r">${r === 'original' ? esc(t('Original')) : r}</span></button>`).join('')}</div>
        </details>
        <p class="ie-status ie-status--end">${edited ? `<span><strong>${esc(t('Bearbeitet'))}</strong></span><button type="button" class="ie-link" data-ie-reset>${esc(t('Original wiederherstellen'))}</button>` : `<span>${m.original_size ? `${m.original_size.w} × ${m.original_size.h} px` : ''}</span>`}<a class="ie-link" href="${esc(m.original)}" target="_blank" rel="noopener">${esc(t('Original ansehen'))}</a></p>`;
      // a place for the tools elsewhere in the same view (e.g. below title and metadata), otherwise all in one box
      box.innerHTML = extra ? preview : preview + tools;
      if (extra) { extra.innerHTML = tools; applyCss(extra); }
      applyCss(box);
      (extra || box).querySelector('details').addEventListener('toggle', (e) => { open_ = e.target.open; });
    };
    const setFocus = async (focus, msg, before) => {
      m = await call(cfg.api, { file: cfg.file, action: 'focus', focus: JSON.stringify(focus) });
      undo = before; note = msg;
      render(); changed(cfg.file);
    };
    render();

    let timer = 0;
    box.addEventListener('keydown', (e) => {
      const pv = e.target.closest('[data-ie-focus]');
      const step = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
      if (!pv || !step) return;
      e.preventDefault(); e.stopPropagation();
      const before = m.focus_set ? { ...m.focus } : false, n = e.shiftKey ? 10 : 2, lim = (v) => Math.round(Math.min(100, Math.max(0, v)) * 10) / 10;
      if (!timer) pv.ieBefore = before;
      m.focus = { x: lim(m.focus.x + step[0] * n), y: lim(m.focus.y + step[1] * n) };
      pv.querySelector('.ie-pv__dot').style.cssText = `left:${m.focus.x}%;top:${m.focus.y}%`;
      clearTimeout(timer);
      timer = setTimeout(() => { timer = 0; setFocus(m.focus, t('Fokuspunkt gespeichert'), pv.ieBefore).then(() => box.querySelector('[data-ie-focus]')?.focus()).catch(fail); }, 600);
    });
    const onClick = async (e) => {
      e.stopPropagation();   // media pool views must not treat the click as a selection in their grid
      const pv = e.target.closest('[data-ie-focus]');
      const b = e.target.closest('[data-ie-tool],[data-ie-adjust],[data-ie-ratio],[data-ie-undo],[data-ie-nofocus],[data-ie-reset],[data-ie-zoom],[data-ie-logo]');
      try {
        if (pv) {
          const r = pv.querySelector('img').getBoundingClientRect(), pc = (v) => Math.round(Math.min(100, Math.max(0, v * 100)) * 10) / 10;
          const focus = { x: pc((e.clientX - r.left) / r.width), y: pc((e.clientY - r.top) / r.height) };
          pv.querySelector('.ie-pv__dot').style.cssText = `left:${focus.x}%;top:${focus.y}%`;
          await setFocus(focus, t('Fokuspunkt gespeichert'), m.focus_set ? { ...m.focus } : false);
          return;
        }
        if (!b) return;
        e.preventDefault();
        if ('ieZoom' in b.dataset) { zoom(m); return; }
        if ('ieUndo' in b.dataset) { await setFocus(undo || null, t('Rückgängig gemacht'), null); return; }
        if ('ieNofocus' in b.dataset) { await setFocus(null, t('Fokuspunkt entfernt'), { ...m.focus }); return; }
        let item;
        if ('ieLogo' in b.dataset) {
          const r = await logo({ file: cfg.file, api: cfg.api });
          if (!r) return;
          m.logo_set = r.logo_set; note = t('Gespeichert'); undo = null; render(); changed(cfg.file);
          return;
        }
        if ('ieReset' in b.dataset) {
          if (!await ask({ title: t('Original wiederherstellen?'), body: t('Bearbeitung, Anpassung und eigene Ausschnitte werden entfernt. Der Fokuspunkt bleibt.'), ok: t('Wiederherstellen'), danger: true })) return;
          item = await call(cfg.api, { file: cfg.file, action: 'reset' });
        } else {
          item = b.dataset.ieAdjust
            ? await adjust({ file: cfg.file, api: cfg.api, tab: b.dataset.ieAdjust, focusTab: false })
            : b.dataset.ieRatio ? await crop({ file: cfg.file, api: cfg.api, ratio: b.dataset.ieRatio, lock: true })
            : await open({ file: cfg.file, api: cfg.api, tool: b.dataset.ieTool });
        }
        if (!item) return;
        m = item.ratios ? item : await call(cfg.api, { file: cfg.file, action: 'info' });
        undo = null; note = t('Gespeichert');
        render(); changed(cfg.file);
      } catch (err) {
        fail(err);
      }
    };
    box.addEventListener('click', onClick);
    extra?.addEventListener('click', onClick);
  });
}

window.ImageEditor = { open, adjust, crop, logo, init, setLayer, setTexts };
// REDAXO 5: new markup (PJAX, media pool popups, MediaPlace) – watch the document instead of relying on one event
const start = () => {
  init(document);
  new MutationObserver((list) => list.forEach((r) => r.addedNodes.forEach((n) => {
    if (n.nodeType === 1 && (n.matches?.('[data-image-editor]') || n.querySelector?.('[data-image-editor]'))) init(n.parentElement || document);
  }))).observe(document.body, { childList: true, subtree: true });
};
if (document.readyState !== 'loading') start();
else document.addEventListener('DOMContentLoaded', start);
