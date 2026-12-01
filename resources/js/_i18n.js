/*
 * Interface translations: t('Speichern'), t('{n} Einträge', { n: 3 }) – the German text is the key and
 * also the fallback if no translation exists. The dictionary (German text → text in the user's
 * language) is built by ImageEditorAddon::texts() from lang/*.lang. Sources: ImageEditor.setTexts(dict), in the backend
 * rex.image_editor_i18n, <script type="application/json" id="image-editor-i18n"> or id="cms-i18n" (KLXM Studio),
 * otherwise the first API response (parameter i18n=1).
 */
let dict = null;
let given = false;
const load = () => {
  if (dict !== null) return dict;
  dict = {};
  if (window.rex?.image_editor_i18n && typeof window.rex.image_editor_i18n === 'object') Object.assign(dict, window.rex.image_editor_i18n);
  for (const id of ['cms-i18n', 'image-editor-i18n']) {
    try { Object.assign(dict, JSON.parse(document.getElementById(id)?.textContent || '{}')); } catch { /* ignore */ }
  }
  return dict;
};
export function setTexts(texts) {
  if (texts && typeof texts === 'object') { Object.assign(load(), texts); given = true; }
}
export const hasTexts = () => given || Object.keys(load()).length > 0;
export function t(text, params = {}) {
  let out = load()[text] ?? text;
  for (const [k, v] of Object.entries(params)) out = out.replaceAll('{' + k + '}', String(v));
  return out;
}
