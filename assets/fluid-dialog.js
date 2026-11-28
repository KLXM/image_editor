/*
 * Anbindung an fluid: registriert den Bild-Editor als Dialog (Klxm\ImageEditor\FluidDialog). Der Editor selbst
 * (image-editor.js) lädt erst beim ersten Öffnen.
 */
(() => {
  'use strict';
  let loading = null;
  const load = (config) => {
    if (window.ImageEditor) return Promise.resolve(window.ImageEditor);
    loading ||= new Promise((resolve, reject) => {
      const s = document.createElement('script');
      s.src = String(config.js).replace(/&amp;/g, '&');
      s.onload = () => resolve(window.ImageEditor);
      s.onerror = () => reject(new Error('Image editor could not be loaded.'));
      document.head.append(s);
    });
    return loading;
  };

  window.fluid.registerDialog('image_editor', {
    async run(action, ctx) {
      const IE = await load(ctx.config);
      if (ctx.config.texts) IE.setTexts(ctx.config.texts);
      ctx.addStyle(ctx.config.css);
      if (ctx.layer) IE.setLayer(ctx.layer);
      const opts = { file: ctx.file, api: ctx.config.api };
      if (action === 'adjust') return IE.adjust(opts);
      if (action === 'crop') return IE.crop({ ...opts, ratio: ctx.ratio });
      return IE.open({ ...opts, tool: 'crop' });
    },
  });
})();
