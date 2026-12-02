/*
 * Fit a logo into a frame with a fixed aspect ratio – dialog (settings belong to the logo, the ratio to the place of output).
 * Tab „Untereinander“: own size and padding for logos without a frame (format 'auto'); null = same as side by side.
 *   logoImage(m, { save })   m = Logo::info(), save(settings|null) → Promise(info)
 */
import { layerBox, applyCss } from './_shadow.js';
import { t } from './_i18n.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const unamp = (u) => String(u || '').replace(/&amp;/g, '&');
const FULL = { x: 0, y: 0, w: 1, h: 1 };
const SLIDERS = { scale: [30, 250, 100, 'Größe', '%'], x: [-50, 50, 0, 'Waagerecht', ''], y: [-50, 50, 0, 'Senkrecht', ''], pad: [0, 30, 8, 'Innenabstand', '%'] };

/** Same as Logo::layout() */
export function layout(aspect, ratio, s, area) {
  const p = s.pad / 100, iw = Math.max(0.1, ratio - 2 * p), ih = Math.max(0.1, 1 - 2 * p);
  const h = Math.min(ih, iw / aspect, Math.sqrt(area * iw * ih / aspect)) * s.scale / 100;
  return { w: h * aspect, h, iw, ih, width: h * aspect / ratio * 100, left: 50 + s.x, top: 50 + s.y };
}
const num = (r) => { const [a, b] = r.split(':').map(Number); return a / b; };

/** Frame as HTML, same as Logo::html() */
function frame(src, s, ratio, m, box) {
  const b = box || FULL, aspect = (src.w * b.w) / (src.h * b.h), l = layout(aspect, num(ratio), s, m.area);
  const bg = m.styles[s.bg]?.style || '';
  return `<span class="ig-frame" data-css="aspect-ratio:${ratio.replace(':', '/')};${bg}${s.border ? ';box-shadow:inset 0 0 0 1px rgba(0,0,0,.18)' : ''}"><span class="ig-item" data-css="left:${l.left}%;top:${l.top}%;width:${l.width}%;aspect-ratio:${aspect};${src.vector ? '' : `max-width:${Math.round(src.w * b.w)}px`}"><img src="${esc(unamp(src.url))}" alt="" draggable="false" data-css="width:${100 / b.w}%;left:${-b.x / b.w * 100}%;top:${-b.y / b.h * 100}%"></span></span>`;
}

/** Without a frame (format 'auto', logos one below the other), same as Logo::html(…, 'auto') */
function frameAuto(src, s, m, box) {
  const b = box || FULL, aspect = (src.w * b.w) / (src.h * b.h), l = layout(aspect, 1.5, s, m.area);
  const bg = m.styles[s.bg]?.style || '';
  const pad = bg || s.border ? `padding:${Math.round(s.pad / 1.5 * 100) / 100}%;` : '';
  return `<span class="ig-frame ig-frame--auto" data-css="display:block;position:relative;${pad}${bg}${s.border ? ';box-shadow:inset 0 0 0 1px rgba(0,0,0,.18)' : ''}"><span class="ig-item" data-css="position:relative;display:block;overflow:hidden;transform:none;left:auto;top:auto;width:${l.width}%;aspect-ratio:${aspect};max-width:${src.vector ? '100%' : `min(100%,${Math.round(src.w * b.w)}px)`}"><img src="${esc(unamp(src.url))}" alt="" draggable="false" data-css="width:${100 / b.w}%;left:${-b.x / b.w * 100}%;top:${-b.y / b.h * 100}%"></span></span>`;
}
const STACK = 'stack';

/** Empty margin of an SVG, measured in the browser (the server never renders uploaded SVGs) */
async function svgBox(src) {
  const img = new Image();
  img.src = unamp(src.url);
  await img.decode();
  const c = document.createElement('canvas'), k = 400 / Math.max(src.w, src.h);
  c.width = Math.max(1, Math.round(src.w * k)); c.height = Math.max(1, Math.round(src.h * k));
  const x = c.getContext('2d');
  x.drawImage(img, 0, 0, c.width, c.height);
  const { data: d, width: w, height: h } = x.getImageData(0, 0, c.width, c.height);
  let x0 = w, y0 = h, x1 = -1, y1 = -1;
  for (let py = 0; py < h; py++) for (let px = 0; px < w; px++) if (d[(py * w + px) * 4 + 3] > 12) { x0 = Math.min(x0, px); x1 = Math.max(x1, px); y0 = Math.min(y0, py); y1 = Math.max(y1, py); }
  if (x1 < 0) return null;
  return { x: x0 / w, y: y0 / h, w: (x1 - x0 + 1) / w, h: (y1 - y0 + 1) / h };
}

export function logoImage(m, { save }) {
  return new Promise((resolve) => {
    const root = layerBox();
    root.querySelector('#ig-dlg')?.remove();
    root.insertAdjacentHTML('beforeend', '<dialog id="ig-dlg" class="ie ia ig" aria-labelledby="ig-title"></dialog>');
    const dlg = root.querySelector('#ig-dlg');
    const main = { ...m.settings };
    // „Untereinander“: eigene Größe und Innenabstand, null = wie nebeneinander
    let stack = m.stack ? { ...m.stack } : null;
    let s = main;
    let ratio = m.ratios[0], result, auto = m.source.vector ? m.settings.box : m.raw_box;
    const isStack = () => ratio === STACK;
    const view = () => { s = isStack() ? { ...main, ...(stack || { scale: main.scale, pad: main.pad }) } : main; };
    const box = () => (s.trim && auto) || FULL;
    const aspect = () => (m.source.w * box().w) / (m.source.h * box().h);
    dlg.innerHTML = `
      <div class="ie-head"><h2 id="ig-title">${esc(t('Als Logo einpassen'))} <span>${esc(m.display)}</span></h2>
        <div class="ie-tabs" role="group" aria-label="${esc(t('Vorschau im Format'))}">${m.ratios.map((r) => `<button type="button" data-ratio="${r}">${r}</button>`).join('')}<button type="button" data-ratio="${STACK}" title="${esc(t('Logos untereinander ohne festen Rahmen, z. B. in einer Seitenspalte'))}">${esc(t('Untereinander'))}</button></div></div>
      <div class="ie-main"><div class="ie-stage ig-stage"><div class="ig-main" data-main tabindex="0" aria-label="${esc(t('Logo: ziehen oder Pfeiltasten zum Verschieben'))}"></div>
        <div class="ig-others"><p>${esc(t('Zum Vergleich'))}</p><div data-others></div></div></div>
        <div class="ie-panel" data-panel></div></div>
      <p class="ie-err f-error" role="alert" hidden></p>
      <div class="ie-foot"><button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-auto>${esc(t('Automatisch'))}</button><span class="ie-info" aria-live="polite"></span><span class="ie-spacer"></span>
        <button type="button" class="adm-btn adm-btn--ghost" data-cancel>${esc(t('Abbrechen'))}</button><button type="button" class="adm-btn adm-btn--primary" data-save>${esc(t('Speichern'))}</button></div>`;
    const $ = (q) => dlg.querySelector(q);
    const draw = () => {
      const stage = $('[data-main]');
      const one = (src, set, b) => (isStack() ? frameAuto(src, set, m, b) : frame(src, set, ratio, m, b));
      stage.classList.toggle('ig-main--stack', isStack());
      $('[data-others]').classList.toggle('ig-others--stack', isStack());
      stage.innerHTML = isStack() ? `<div class="ig-column" data-css="width:280px;max-width:100%">${one(m.source, s, box())}</div>` : one(m.source, s, box());
      $('[data-others]').innerHTML = m.others.length ? [one(m.source, s, box()), ...m.others.map((o) => one(o, o.settings, o.box))].join('') : `<p class="f-help">${esc(t('Noch keine anderen Logos in dieser Kategorie.'))}</p>`;
      applyCss(dlg);
      const px = Math.round(m.source.w * box().w);
      $('.ie-info').textContent = !m.source.vector && px < 240 ? t('Nur {n} px breit – auf großen Flächen zu klein.', { n: px }) : '';
      dlg.querySelectorAll('[data-ratio]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.ratio === ratio)));
    };
    const sync = () => dlg.querySelectorAll('[data-key]').forEach((l) => { const k = l.dataset.key; l.querySelector('input').value = s[k]; l.querySelector('output').textContent = Math.round(s[k]) + SLIDERS[k][4]; });
    const panel = () => {
      if (isStack()) {
        $('[data-panel]').innerHTML = Object.entries(SLIDERS).filter(([k]) => k === 'scale' || k === 'pad').map(([k, [min, max, def, label]]) => `<label class="ia-slider" data-key="${k}"><span class="ia-slider__label">${esc(t(label))}<output></output></span><input type="range" min="${min}" max="${max}" step="1" data-range="${k}" data-default="${def}"></label>`).join('')
          + `<p class="f-help">${esc(t(stack ? 'Eigene Größe für Logos untereinander, z. B. in einer Seitenspalte. Die Höhe folgt dem Logo.' : 'Noch wie nebeneinander. Größe ändern legt eigene Werte für Logos untereinander an.'))}</p>`
          + (stack ? `<button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-stack-reset>${esc(t('Wie nebeneinander'))}</button>` : '')
          + `<p class="f-help">${esc(t('Hintergrund, Rand und Leerrand gelten für beide Darstellungen.'))}</p>`;
        sync();
        return;
      }
      $('[data-panel]').innerHTML = Object.entries(SLIDERS).map(([k, [min, max, def, label]]) => `<label class="ia-slider" data-key="${k}"><span class="ia-slider__label">${esc(t(label))}<output></output></span><input type="range" min="${min}" max="${max}" step="1" data-range="${k}" data-default="${def}"></label>`).join('')
        + `<fieldset class="ig-align"><legend>${esc(t('Ausrichtung'))}</legend>${['-1,-1', '0,-1', '1,-1', '-1,0', '0,0', '1,0', '-1,1', '0,1', '1,1'].map((a, i) => `<button type="button" data-align="${a}" aria-label="${esc([t('oben links'), t('oben'), t('oben rechts'), t('links'), t('Mitte'), t('rechts'), t('unten links'), t('unten'), t('unten rechts')][i])}"></button>`).join('')}</fieldset>
        <label class="ig-field">${esc(t('Hintergrund'))}<select data-bg>${Object.entries(m.styles).map(([k, v]) => `<option value="${esc(k)}"${s.bg === k ? ' selected' : ''}>${esc(v.label)}</option>`).join('')}</select></label>
        <label class="ig-check"><input type="checkbox" data-check="border"${s.border ? ' checked' : ''}> ${esc(t('Feiner Rand'))}</label>
        <label class="ig-check"><input type="checkbox" data-check="trim"${s.trim ? ' checked' : ''}> ${esc(t('Leerrand abschneiden'))}</label>
        <p class="f-help">${esc(t('Doppelklick auf einen Regler setzt ihn zurück.'))}</p>`;
      sync();
    };
    // Wert setzen: in „Untereinander“ nur Größe und Innenabstand, eigene Werte entstehen bei der ersten Änderung
    const set = (k, v) => {
      if (isStack()) {
        const fresh = !stack;
        stack = { ...(stack || { scale: main.scale, pad: main.pad }), [k]: v };
        view();
        if (fresh) panel();
      } else main[k] = v;
    };
    dlg.addEventListener('input', (e) => { const k = e.target.dataset?.range; if (k) { set(k, +e.target.value); sync(); draw(); } });
    dlg.addEventListener('change', (e) => {
      if (e.target.dataset?.check) s[e.target.dataset.check] = e.target.checked;
      else if (e.target.hasAttribute('data-bg')) s.bg = e.target.value; else return;
      draw();
    });
    dlg.addEventListener('dblclick', (e) => { const i = e.target.closest('[data-key]')?.querySelector('input'); if (i) { set(i.dataset.range, +i.dataset.default); sync(); draw(); } });
    const stageEl = $('[data-main]');
    let drag = null;
    stageEl.addEventListener('pointerdown', (e) => { if (isStack()) return; drag = [e.clientX, e.clientY, s.x, s.y]; stageEl.setPointerCapture(e.pointerId); });
    stageEl.addEventListener('pointermove', (e) => {
      if (!drag) return;
      const r = stageEl.querySelector('.ig-frame').getBoundingClientRect(), lim = (v) => Math.max(-50, Math.min(50, Math.round(v * 10) / 10));
      s.x = lim(drag[2] + (e.clientX - drag[0]) / r.width * 100); s.y = lim(drag[3] + (e.clientY - drag[1]) / r.height * 100);
      sync(); draw();
    });
    ['pointerup', 'pointercancel'].forEach((n) => stageEl.addEventListener(n, () => { drag = null; }));
    stageEl.addEventListener('wheel', (e) => { e.preventDefault(); set('scale', Math.max(30, Math.min(250, Math.round(s.scale * Math.exp(-e.deltaY * 0.002))))); sync(); draw(); }, { passive: false });
    stageEl.addEventListener('keydown', (e) => {
      const d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key], n = e.shiftKey ? 5 : 1;
      if (d && !isStack()) { e.preventDefault(); s.x = Math.max(-50, Math.min(50, s.x + d[0] * n)); s.y = Math.max(-50, Math.min(50, s.y + d[1] * n)); } else if (e.key === '+') set('scale', Math.min(250, s.scale + 5)); else if (e.key === '-') set('scale', Math.max(30, s.scale - 5)); else return;
      sync(); draw();
    });
    const submit = async (value) => {
      const err = $('.ie-err'), btn = $('[data-save]');
      err.hidden = true; btn.disabled = true;
      try { result = await save(value); dlg.close(); } catch (ex) { err.textContent = ex.message; err.hidden = false; btn.disabled = false; }
    };
    dlg.addEventListener('click', (e) => {
      e.stopPropagation();
      const b = e.target.closest('button');
      if (!b) return;
      if (b.dataset.ratio) { const was = isStack(); ratio = b.dataset.ratio; view(); if (was !== isStack()) panel(); draw(); return; }
      if (b.hasAttribute('data-stack-reset')) { stack = null; view(); panel(); draw(); return; }
      if (b.dataset.align) {
        const [ax, ay] = b.dataset.align.split(',').map(Number), r = num(ratio), l = layout(aspect(), r, s, m.area);
        s.x = Math.round(ax * Math.max(0, l.iw - l.w) / 2 / r * 1000) / 10; s.y = Math.round(ay * Math.max(0, l.ih - l.h) / 2 * 1000) / 10;
        sync(); draw(); return;
      }
      if (b.hasAttribute('data-auto')) { submit(null); return; }
      if (b.hasAttribute('data-cancel')) { dlg.close(); return; }
      if (b.hasAttribute('data-save')) submit({ ...main, box: m.source.vector ? auto : null, stack });
    });
    dlg.addEventListener('close', () => { dlg.remove(); resolve(result); });
    dlg.showModal();
    panel(); draw();
    if (m.source.vector) svgBox(m.source).then((b) => { auto = b; draw(); }).catch(() => {});
  });
}
