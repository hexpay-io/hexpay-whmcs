/* Auto theme: sets data-hexpay-scheme by the page background behind the button. May be included many times. */
(function () {
  var w = window, d = document;
  if (w.hexpayScheme) { w.hexpayScheme(); return; }

  var canvas;
  // CSS colour -> [r, g, b, alpha]. oklch(), color() etc. are painted on a 1x1 canvas and read back.
  function parse(css) {
    if (/^rgba?\(/.test(css)) {
      var m = css.match(/[\d.]+/g) || [];
      return m.length < 3 ? null : [+m[0], +m[1], +m[2], m.length > 3 ? +m[3] : 1];
    }
    try {
      canvas = canvas || d.createElement('canvas').getContext('2d', { willReadFrequently: true });
      canvas.canvas.width = canvas.canvas.height = 1;
      canvas.fillStyle = 'rgba(0,0,0,0)'; // kept when the colour is not understood
      canvas.fillStyle = css;
      canvas.fillRect(0, 0, 1, 1);
      var p = canvas.getImageData(0, 0, 1, 1).data;
      return [p[0], p[1], p[2], p[3] / 255];
    } catch (e) { return null; }
  }
  function background(el) {
    var c = parse(w.getComputedStyle(el).backgroundColor || '');
    return c && c[3] > 0.5 ? c : null;
  }
  function luminance(c) {
    var v = [0, 1, 2].map(function (i) {
      var x = c[i] / 255;
      return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
  }
  function update() {
    var buttons = d.querySelectorAll('.hexpay-btn--auto');
    for (var i = 0; i < buttons.length; i++) {
      var el = buttons[i].parentElement, c = null;
      while (el && !(c = background(el))) { el = el.parentElement; }
      if (c) {
        buttons[i].setAttribute('data-hexpay-scheme', luminance(c) < 0.2 ? 'dark' : 'light');
      } else {
        buttons[i].removeAttribute('data-hexpay-scheme'); // no opaque background: CSS markers decide
      }
    }
  }
  var timer;
  function soon() { update(); clearTimeout(timer); timer = setTimeout(update, 400); } // after theme transitions

  w.hexpayScheme = update;
  update();
  var observer = new MutationObserver(soon),
      opts = { attributes: true, attributeFilter: ['class', 'style', 'data-theme', 'data-bs-theme'] };
  observer.observe(d.documentElement, opts);
  observer.observe(d.body, opts);
  w.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', soon);
  d.addEventListener('DOMContentLoaded', update);
  w.addEventListener('load', update);
})();
