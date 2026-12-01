/*
 * Adjust image (effects, saturation, brightness, contrast, sharpness) and focal point/fit – dialog for image_editor.
 * Values as in KLXM Studio (Core\ImageFx, Core\ImageFit); the preview uses CSS filters on the version without adjustment
 * (image_editor_base), the server applies the adjustment later on delivery (Adjust::apply).
 */
import { layerBox, applyCss } from './_shadow.js';
import { ask } from './_bar.js';
import { t } from './_i18n.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const unamp = (u) => String(u || '').replace(/&amp;/g, '&');
const PRESET_CSS = {
  gray: 'grayscale(1)', sepia: 'sepia(.8)', warm: 'sepia(.3) saturate(1.25)', cool: 'hue-rotate(180deg) sepia(.35) hue-rotate(180deg) brightness(1.03)',
  muted: 'saturate(.45) brightness(1.03)', vivid: 'saturate(1.6) contrast(1.08)', contrast: 'contrast(1.35)',
};
/** key: [min, max, default, label, shown value = value − offset] – labels: t() when drawing */
const SLIDERS = {
  b: [50, 150, 100, 'Helligkeit', 100], c: [50, 150, 100, 'Kontrast', 100], high: [-100, 100, 0, 'Lichter', 0], shadow: [-100, 100, 0, 'Tiefen', 0],
  black: [0, 50, 0, 'Schwarzpunkt', 0], white: [50, 100, 100, 'Weißpunkt', 0], gamma: [-100, 100, 0, 'Mitteltöne', 0],
  temp: [-100, 100, 0, 'Farbtemperatur', 0], tint: [-100, 100, 0, 'Tönung', 0], s: [0, 200, 100, 'Sättigung', 100],
  k: [-100, 100, 0, 'Schärfe', 0], vig: [0, 100, 0, 'Vignette', 0],
};
const GROUPS = [['light', 'Licht', ['b', 'c', 'high', 'shadow', 'black', 'white', 'gamma']], ['color', 'Farbe', ['temp', 'tint', 's']], ['detail', 'Details', ['k', 'vig']]];
const TONES = ['temp', 'tint', 'black', 'white', 'high', 'shadow', 'gamma', 'vig'];
const defaults = () => ({ p: '', ...Object.fromEntries(Object.entries(SLIDERS).map(([k, d]) => [k, d[2]])) });

export function parseFx(v) {
  const out = defaults();
  String(v || '').trim().toLowerCase().split(/[\s,;]+/).filter(Boolean).forEach((x) => {
    let m;
    if (PRESET_CSS[x]) out.p = x;
    else if ((m = /^([sbc])(\d{1,3})$/.exec(x))) out[m[1]] = +m[2];
    else if ((m = /^sharp([+-]?\d{1,3})$/.exec(x))) out.k = +m[1];
    else if ((m = /^([a-z]+)([+-]?\d{1,3})$/.exec(x)) && TONES.includes(m[1])) out[m[1]] = +m[2];
  });
  return out;
}
export function fxString(a) {
  return [a.p, ...['s', 'b', 'c'].filter((k) => a[k] !== 100).map((k) => k + a[k]), a.k ? 'sharp' + a.k : '',
    ...TONES.filter((k) => a[k] !== SLIDERS[k][2]).map((k) => k + a[k])].filter(Boolean).join(' ');
}
export function cssFilter(a) {
  return [PRESET_CSS[a.p] || '', a.s !== 100 ? `saturate(${a.s / 100})` : '', a.b !== 100 ? `brightness(${a.b / 100})` : '',
    a.c !== 100 ? `contrast(${a.c / 100})` : '', a.k < 0 ? `blur(${(-a.k * 0.04).toFixed(2)}px)` : ''].filter(Boolean).join(' ') || 'none';
}
const hasTone = (a) => TONES.some((k) => k !== 'vig' && a[k] !== SLIDERS[k][2]);
/** Tone curve of a channel (0 = R, 1 = G, 2 = B) for 0…1 – from MediaPlace (MIT), same in Adjust::tone() */
export function tone(ch, v, a) {
  const clamp = (x) => Math.max(0, Math.min(1, x));
  if (a.temp || a.tint) {
    const g = [2 ** (a.temp / 200 + a.tint / 400), 2 ** (-a.tint / 200), 2 ** (-a.temp / 200 + a.tint / 400)];
    v = clamp(v * g[ch] / (0.2126 * g[0] + 0.7152 * g[1] + 0.0722 * g[2]));
  }
  if (a.black > 0 || a.white < 100) v = clamp((v - a.black / 100) / Math.max(0.01, (a.white - a.black) / 100));
  if (a.shadow || a.high) v = clamp(v + 1.6875 * (a.shadow / 100) * v * (1 - v) ** 2 + 1.6875 * (a.high / 100) * v ** 2 * (1 - v));
  if (a.gamma) v = clamp(v ** (1 / 2 ** (a.gamma / 50)));
  return v;
}
const smooth = (d) => { const x = Math.max(0, Math.min(1, (d - 0.45) / 0.8)); return x * x * (3 - 2 * x); };
/** Vignette as a black overlay (exactly Adjust::vignetteFactor: ellipse, d = 1 at the edges) */
const vignetteCss = (amount) => amount > 0 ? `radial-gradient(ellipse closest-side at center, ${Array.from({ length: 17 }, (_, i) => { const d = 0.45 + i * 0.06; return `rgba(0,0,0,${(amount / 100 * 0.7 * smooth(d)).toFixed(4)}) ${(d * 100).toFixed(0)}%`; }).join(', ')})` : 'none';

/** Open the dialog. m = data from the API (info), save({fx, focus, fit}) → Promise<item>. Result: item or undefined */
export function adjustImage(m, { save, tab = 'adjust', focusTab = true } = {}) {
  return new Promise((resolve) => {
    const box = layerBox();
    box.querySelector('#ia-dlg')?.remove();
    box.insertAdjacentHTML('beforeend', '<dialog id="ia-dlg" class="ie ia" aria-labelledby="ia-title"></dialog>');
    const dlg = box.querySelector('#ia-dlg');
    let st = { fx: parseFx(m.fx), focus: { ...(m.focus || { x: 50, y: 50 }) }, fit: m.fit || 'cover' };
    const start = JSON.stringify([fxString(st.fx), st.focus, st.fit]);
    let result;
    let busy = false;
    const presets = m.presets || {};
    dlg.innerHTML = `
      <div class="ie-head">
        <h2 id="ia-title">${esc(t('Bild anpassen'))} <span>${esc(m.display || '')}</span></h2>
        ${focusTab ? `<div class="ie-tabs" role="tablist" aria-label="${esc(t('Werkzeuge'))}">
          <button type="button" role="tab" data-tab="adjust">${esc(t('Anpassen'))}</button>
          <button type="button" role="tab" data-tab="focus">${esc(t('Fokus & Einpassen'))}</button>
        </div>` : ''}
      </div>
      <div class="ie-main">
        <div class="ie-stage ia-stage" data-stage>
          <div class="ia-pic" data-pic><img data-img src="${esc(unamp(m.base || m.url))}" alt="" draggable="false"><span class="ia-vig" data-vig></span><span class="ia-dot" data-dot hidden></span></div>
          <svg class="ia-svg" width="0" height="0" aria-hidden="true"><filter id="ia-tone" color-interpolation-filters="sRGB" x="0" y="0" width="1" height="1"><feComponentTransfer>${['R', 'G', 'B'].map((c) => `<feFunc${c} type="table" tableValues="0 1"></feFunc${c}>`).join('')}</feComponentTransfer></filter></svg>
        </div>
        <div class="ie-panel" data-panel></div>
      </div>
      <p class="ie-err f-error" role="alert" hidden></p>
      <div class="ie-foot">
        <button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-before aria-pressed="false">${esc(t('Vorher/Nachher'))}</button>
        <button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-resetall>${esc(t('Alles zurücksetzen'))}</button>
        <span class="ie-info" aria-live="polite"></span>
        <span class="ie-spacer"></span>
        <button type="button" class="adm-btn adm-btn--ghost" data-cancel>${esc(t('Abbrechen'))}</button>
        <button type="button" class="adm-btn adm-btn--primary" data-save>${esc(t('Speichern'))}</button>
      </div>`;
    const $ = (s) => dlg.querySelector(s);
    const img = $('[data-img]');
    const dot = $('[data-dot]');
    const panel = $('[data-panel]');
    let tabNow = tab;
    let before = false;
    let pick = false;                              // pipette for the white balance
    let open_ = { light: true, color: true, detail: false };
    const look = () => { const f = cssFilter(st.fx); return [hasTone(st.fx) ? 'url(#ia-tone)' : '', f === 'none' ? '' : f].filter(Boolean).join(' ') || 'none'; };

    const preview = () => {
      dlg.querySelectorAll('#ia-tone feFuncR, #ia-tone feFuncG, #ia-tone feFuncB').forEach((el, ch) => el.setAttribute('tableValues', Array.from({ length: 65 }, (_, i) => tone(ch, i / 64, st.fx).toFixed(4)).join(' ')));
      img.style.filter = before ? 'none' : look();
      $('[data-vig]').style.background = before ? 'none' : vignetteCss(st.fx.vig);
      $('[data-pic]').classList.toggle('is-pick', pick);
      dot.hidden = tabNow !== 'focus';
      dot.style.left = st.focus.x + '%';
      dot.style.top = st.focus.y + '%';
      dlg.querySelectorAll('[data-frame] img').forEach((i) => {
        i.style.filter = look();
        i.style.objectFit = st.fit === 'contain' ? 'contain' : 'cover';
        i.style.objectPosition = `${st.focus.x}% ${st.focus.y}%`;
      });
      $('.ie-info').textContent = tabNow === 'adjust' && st.fx.k > 0 ? t('Schärfen zeigt sich erst im gespeicherten Bild.') : '';
    };

    const shown = (k) => { const v = st.fx[k] - SLIDERS[k][4]; return (v > 0 && SLIDERS[k][0] - SLIDERS[k][4] < 0 ? '+' : '') + v; };
    const slider = (k) => { const [min, max, def, label] = SLIDERS[k]; return `<label class="ia-slider" data-key="${k}"><span class="ia-slider__label">${esc(t(label))}<output>${shown(k)}</output></span>
      <input type="range" min="${min}" max="${max}" step="1" value="${st.fx[k]}" data-range="${k}" data-default="${def}"></label>`; };
    const setValue = (k, v) => {
      st.fx[k] = v;
      const l = panel.querySelector(`[data-key="${k}"]`);
      if (l) { l.querySelector('input').value = v; l.querySelector('output').textContent = shown(k); }
    };
    /** Pixels of the unadjusted image (small copy, same origin) */
    const pixels = () => {
      const c = document.createElement('canvas'), k = Math.min(1, 400 / Math.max(img.naturalWidth, img.naturalHeight));
      c.width = Math.max(1, Math.round(img.naturalWidth * k)); c.height = Math.max(1, Math.round(img.naturalHeight * k));
      const x = c.getContext('2d', { willReadFrequently: true });
      x.drawImage(img, 0, 0, c.width, c.height);
      return { w: c.width, h: c.height, d: x.getImageData(0, 0, c.width, c.height).data };
    };
    const autoLevels = () => {
      const { d } = pixels(), hist = new Uint32Array(256);
      let n = 0;
      for (let i = 0; i < d.length; i += 4) if (d[i + 3] > 127) { hist[Math.round(0.2126 * d[i] + 0.7152 * d[i + 1] + 0.0722 * d[i + 2])]++; n++; }
      const at = (q) => { let s = 0; for (let i = 0; i < 256; i++) { s += hist[i]; if (s >= n * q) return i; } return 255; };
      setValue('black', Math.min(50, Math.round(at(0.005) / 2.55)));
      setValue('white', Math.max(50, Math.round(at(0.995) / 2.55)));
    };
    const whiteBalance = (fx, fy) => {
      const { w, h, d } = pixels(), cx = Math.round(fx * (w - 1)), cy = Math.round(fy * (h - 1)), sum = [0, 0, 0];
      let n = 0;
      for (let y = Math.max(0, cy - 2); y <= Math.min(h - 1, cy + 2); y++) for (let x = Math.max(0, cx - 2); x <= Math.min(w - 1, cx + 2); x++) { const i = (y * w + x) * 4; sum[0] += d[i]; sum[1] += d[i + 1]; sum[2] += d[i + 2]; n++; }
      const [r, g, b] = sum.map((v) => Math.log2(Math.max(1, v / n))), lim = (v) => Math.max(-100, Math.min(100, Math.round(v)));
      setValue('temp', lim(100 * (b - r)));
      setValue('tint', lim((400 / 3) * (g - (r + b) / 2)));
    };
    const drawAdjust = () => {
      panel.innerHTML = `<h3 class="ia-h">${esc(t('Effekt'))}</h3><div class="ia-presets">`
        + [['', t('Original')], ...Object.entries(presets)].map(([k, l]) => `<button type="button" class="ia-preset${st.fx.p === k ? ' is-on' : ''}" data-preset="${esc(k)}">
            <span class="ia-preset__pic"><img src="${esc(unamp(m.thumb || m.url))}" alt="" data-css="filter:${cssFilter({ ...defaults(), p: k })}"></span><span>${esc(l)}</span></button>`).join('')
        + `</div>` + GROUPS.map(([id, label, keys]) => `<details class="ia-group" data-group="${id}"${open_[id] ? ' open' : ''}><summary>${esc(t(label))}</summary>`
          + (id === 'light' ? `<button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-auto>${esc(t('Automatische Tonwerte'))}</button>` : '')
          + (id === 'color' ? `<button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-pick aria-pressed="${pick}">${esc(t('Weißabgleich: neutrale Stelle anklicken'))}</button>` : '')
          + keys.map(slider).join('') + `</details>`).join('')
        + `<p class="f-help">${esc(t('Doppelklick auf einen Regler setzt ihn zurück.'))}</p>
           <button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-reset="adjust">${esc(t('Anpassung zurücksetzen'))}</button>`;
      applyCss(panel);
    };
    const drawFocus = () => {
      const fits = [['cover', t('Füllen'), t('Rahmen ganz füllen, Ränder werden abgeschnitten – der Fokuspunkt bleibt sichtbar.')],
        ['contain', t('Einpassen'), t('Ganzes Bild im Rahmen zeigen (z. B. für Logos, Grafiken).')], ['original', t('Originalformat'), t('Rahmen übernimmt das Seitenverhältnis des Bildes, wo das Kit es zulässt.')]];
      panel.innerHTML = `<h3 class="ia-h">${esc(t('Fokuspunkt'))}</h3><p class="f-help">${esc(t('Ins Bild klicken: Dieser Punkt bleibt beim Zuschneiden in Rahmen sichtbar.'))}</p>
        <h3 class="ia-h">${esc(t('Im Rahmen'))}</h3>` + fits.map(([v, l, h]) => `<label class="ia-fit"><input type="radio" name="ia-fit" value="${v}"${st.fit === v ? ' checked' : ''}> <span><strong>${esc(l)}</strong><small>${esc(h)}</small></span></label>`).join('')
        + `<h3 class="ia-h">${esc(t('Vorschau in Rahmen'))}</h3><div class="ia-frames">${['16-9', '1-1', '4-5'].map((r) => `<span class="ia-frame ia-frame--${r}" data-frame><img src="${esc(unamp(m.url))}" alt=""><small>${r.replace('-', ':')}</small></span>`).join('')}</div>
        <button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-reset="focus">${esc(t('Fokus zurücksetzen'))}</button>`;
    };
    const show = (next) => {
      tabNow = next;
      dlg.querySelectorAll('[data-tab]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.tab === next)));
      next === 'adjust' ? drawAdjust() : drawFocus();
      preview();
    };

    dlg.addEventListener('click', async (e) => {
      const b = e.target.closest('button');
      if (pick && e.target.closest('[data-pic]')) {
        const r = img.getBoundingClientRect();
        whiteBalance(Math.max(0, Math.min(1, (e.clientX - r.left) / r.width)), Math.max(0, Math.min(1, (e.clientY - r.top) / r.height)));
        pick = false; drawAdjust(); preview();
        return;
      }
      if (e.target.closest('[data-pic]') && tabNow === 'focus') {
        const r = img.getBoundingClientRect();
        st.focus = { x: Math.round(Math.max(0, Math.min(100, ((e.clientX - r.left) / r.width) * 100)) * 10) / 10, y: Math.round(Math.max(0, Math.min(100, ((e.clientY - r.top) / r.height) * 100)) * 10) / 10 };
        preview();
        return;
      }
      if (!b) return;
      if (b.dataset.tab) return show(b.dataset.tab);
      if (b.hasAttribute('data-auto')) { autoLevels(); preview(); return; }
      if (b.hasAttribute('data-pick')) { pick = !pick; b.setAttribute('aria-pressed', String(pick)); preview(); return; }
      if (b.dataset.preset !== undefined) { st.fx.p = b.dataset.preset; drawAdjust(); preview(); return; }
      if (b.dataset.reset === 'adjust') { st.fx = parseFx(''); drawAdjust(); preview(); return; }
      if (b.dataset.reset === 'focus') { st.focus = { x: 50, y: 50 }; st.fit = 'cover'; drawFocus(); preview(); return; }
      if (b.hasAttribute('data-resetall')) { st = focusTab ? { fx: parseFx(''), focus: { x: 50, y: 50 }, fit: 'cover' } : { ...st, fx: parseFx('') }; show(tabNow); return; }
      if (b.hasAttribute('data-before')) { before = !before; b.setAttribute('aria-pressed', String(before)); preview(); return; }
      if (b.hasAttribute('data-cancel')) return close();
      if (b.hasAttribute('data-save')) return doSave(b);
    });
    panel.addEventListener('input', (e) => {
      const r = e.target.closest('[data-range]');
      if (!r) return;
      setValue(r.dataset.range, +r.value);
      preview();
    });
    panel.addEventListener('dblclick', (e) => { const r = e.target.closest('[data-key]')?.querySelector('input'); if (r) { setValue(r.dataset.range, +r.dataset.default); preview(); } });
    panel.addEventListener('toggle', (e) => { if (e.target.dataset?.group) open_[e.target.dataset.group] = e.target.open; }, true);
    panel.addEventListener('change', (e) => { if (e.target.name === 'ia-fit') { st.fit = e.target.value; preview(); } });

    async function doSave(btn) {
      if (busy) return;
      busy = true; btn.disabled = true;
      const err = $('.ie-err');
      err.hidden = true;
      try {
        result = await save({ fx: fxString(st.fx), focus: st.focus, fit: st.fit });
        dlg.close();
      } catch (ex) {
        err.textContent = ex.message; err.hidden = false;
      } finally { busy = false; btn.disabled = false; }
    }
    async function close() {
      if (busy) return;
      if (JSON.stringify([fxString(st.fx), st.focus, st.fit]) !== start && !(await ask({ title: t('Ungespeicherte Änderungen verwerfen?'), ok: t('Verwerfen') }))) return;
      dlg.close();
    }
    dlg.oncancel = (e) => { e.preventDefault(); close(); };
    dlg.onclose = () => { dlg.remove(); resolve(result); };
    dlg.showModal();
    show(tab);
  });
}
