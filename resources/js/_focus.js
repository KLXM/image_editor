/*
 * Focal point and crops per ratio in one dialog: large image with a movable point, all ratios follow live.
 *   focusImage(m, { save, crop })   m = info(), save(focus|null) → Promise(item), crop(ratio) → Promise(item|undefined)
 */
import { layerBox, applyCss } from './_shadow.js';
import { ask } from './_bar.js';
import { t } from './_i18n.js';

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const unamp = (u) => String(u || '').replace(/&amp;/g, '&');
const lim = (v) => Math.round(Math.min(100, Math.max(0, v)) * 10) / 10;

/** Crop of a ratio as fractions – same as ImageEditor::cropBox() */
export function cropOf(m, ratio, focus) {
  const W = m.width, H = m.height, own = m.crops?.[ratio];
  const [a, b] = ratio === 'original' ? [W, H] : ratio.split(':').map(Number), ar = a / b;
  if (own) return { x: own.x, y: own.y, w: own.w, h: Math.min(1, own.w * W / ar / H), own: true, ar };
  let w = W, h = W / ar;
  if (h > H) { h = H; w = H * ar; }
  return { x: Math.min(Math.max(0, focus.x / 100 * W - w / 2), W - w) / W, y: Math.min(Math.max(0, focus.y / 100 * H - h / 2), H - h) / H, w: w / W, h: h / H, own: false, ar };
}

export function focusImage(m, { save, crop }) {
  return new Promise((resolve) => {
    const root = layerBox();
    root.querySelector('#if-dlg')?.remove();
    root.insertAdjacentHTML('beforeend', '<dialog id="if-dlg" class="ie ia if" aria-labelledby="if-title"></dialog>');
    const dlg = root.querySelector('#if-dlg');
    const initial = JSON.stringify(m.focus_set ? m.focus : null);
    let focus = m.focus_set ? { ...m.focus } : null, result, busy = false;
    const point = () => focus || { x: 50, y: 50 };
    const dirty = () => JSON.stringify(focus) !== initial;
    dlg.innerHTML = `
      <div class="ie-head"><h2 id="if-title">${esc(t('Fokuspunkt & Zuschnitte'))} <span>${esc(m.display)}</span></h2></div>
      <div class="ie-main"><div class="ie-stage if-stage"><div class="if-pic" data-pic tabindex="0" role="group" aria-label="${esc(t('Fokuspunkt: klicken, ziehen oder Pfeiltasten'))}"><img src="${esc(unamp(m.url))}" alt="" draggable="false"><span class="ie-pv__dot" data-dot></span></div></div>
        <div class="ie-panel"><p class="f-help">${esc(t('Wichtigste Stelle anklicken, z. B. ein Gesicht. Die Formate folgen sofort.'))}</p><div class="if-tiles" data-tiles></div>
        <p class="f-help">${esc(t('Passt ein Format nicht? Anklicken und den Ausschnitt selbst wählen.'))}</p></div></div>
      <p class="ie-err f-error" role="alert" hidden></p>
      <div class="ie-foot"><button type="button" class="adm-btn adm-btn--small adm-btn--ghost" data-remove>${esc(t('Fokuspunkt entfernen'))}</button><span class="ie-info" aria-live="polite"></span><span class="ie-spacer"></span>
        <button type="button" class="adm-btn adm-btn--ghost" data-cancel>${esc(t('Abbrechen'))}</button><button type="button" class="adm-btn adm-btn--primary" data-save>${esc(t('Speichern'))}</button></div>`;
    const $ = (q) => dlg.querySelector(q);
    const tiles = () => {
      $('[data-tiles]').innerHTML = m.ratios.map((r) => `<button type="button" class="if-tile" data-ratio="${r}"><span class="if-frame" data-css="aspect-ratio:${r === 'original' ? `${m.width}/${m.height}` : r.replace(':', '/')}"><img src="${esc(unamp(m.url))}" alt="" draggable="false"></span><span class="if-label">${r === 'original' ? esc(t('Original')) : r}</span></button>`).join('');
      applyCss($('[data-tiles]'));
    };
    const draw = () => {
      const f = point(), dot = $('[data-dot]');
      dot.style.left = f.x + '%'; dot.style.top = f.y + '%'; dot.classList.toggle('is-auto', !focus);
      dlg.querySelectorAll('.if-tile').forEach((b) => {
        const c = cropOf(m, b.dataset.ratio, f), i = b.querySelector('img');
        i.style.width = 100 / c.w + '%'; i.style.left = -c.x / c.w * 100 + '%'; i.style.top = -c.y / c.h * 100 + '%';
        b.classList.toggle('is-set', c.own);
        b.title = c.own ? t('Eigener Ausschnitt – folgt dem Fokuspunkt nicht') : t('Automatisch (Fokuspunkt)');
      });
      $('[data-remove]').disabled = !focus;
    };
    const pic = $('[data-pic]');
    const at = (e) => { const r = pic.querySelector('img').getBoundingClientRect(); focus = { x: lim((e.clientX - r.left) / r.width * 100), y: lim((e.clientY - r.top) / r.height * 100) }; draw(); };
    let drag = false;
    pic.addEventListener('pointerdown', (e) => { drag = true; pic.setPointerCapture(e.pointerId); at(e); });
    pic.addEventListener('pointermove', (e) => { if (drag) at(e); });
    ['pointerup', 'pointercancel'].forEach((n) => pic.addEventListener(n, () => { drag = false; }));
    pic.addEventListener('keydown', (e) => {
      const d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key], n = e.shiftKey ? 10 : 1;
      if (!d) return;
      e.preventDefault();
      const f = point(); focus = { x: lim(f.x + d[0] * n), y: lim(f.y + d[1] * n) }; draw();
    });
    const close = async () => {
      if (busy) return;
      if (dirty() && !await ask({ title: t('Ungespeicherte Änderungen verwerfen?'), ok: t('Verwerfen') })) return;
      dlg.close();
    };
    dlg.addEventListener('click', async (e) => {
      e.stopPropagation();
      const b = e.target.closest('button');
      if (!b || busy) return;
      const err = $('.ie-err');
      err.hidden = true;
      try {
        if (b.dataset.ratio) {
          // the crop dialog starts at the point chosen here, even if it is not saved yet
          const item = await crop(b.dataset.ratio, point());
          if (item) { result = item; m = { ...m, crops: item.crops }; tiles(); draw(); }
          dlg.querySelector(`[data-ratio="${b.dataset.ratio}"]`)?.focus();
        } else if (b.hasAttribute('data-remove')) { focus = null; draw(); }
        else if (b.hasAttribute('data-cancel')) close();
        else if (b.hasAttribute('data-save')) {
          busy = true; b.disabled = true;
          if (dirty()) result = await save(focus);
          dlg.close();
        }
      } catch (ex) { err.textContent = ex.message; err.hidden = false; b.disabled = false; } finally { busy = false; }
    });
    dlg.addEventListener('cancel', (e) => { e.preventDefault(); close(); });
    dlg.addEventListener('close', () => { dlg.remove(); resolve(result); });
    tiles(); draw();
    dlg.showModal();
    pic.focus();
  });
}
