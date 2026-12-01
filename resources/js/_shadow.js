/* Replacement for Studio _shadow.js: layer for the dialog – on the website the editor's Shadow DOM layer (setLayer), otherwise body */
let box = null;
export const setLayer = (el) => { box = el; };
export const layerBox = () => box || document.body;

/**
 * Set inline styles from templates: `data-css="…"` instead of `style="…"`. The backend's Content Security Policy blocks
 * style attributes in markup; values set via element.style are allowed.
 */
export const applyCss = (root) => {
  root.querySelectorAll('[data-css]').forEach((el) => { el.style.cssText = el.dataset.css; el.removeAttribute('data-css'); });
  return root;
};
