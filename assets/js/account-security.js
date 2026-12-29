/**
 * Sign-in & security page (pages/account_security.php):
 * draws the set-up QR code (assets/vendor/qrcode-generator, MIT) as SVG,
 * copy / download / print for backup codes, and confirm before turning off.
 */
(function () {
  'use strict';

  var SVG = 'http://www.w3.org/2000/svg';

  function drawQr(box) {
    if (!box || typeof window.qrcode !== 'function') return;
    var qr = window.qrcode(0, 'M');
    qr.addData(box.getAttribute('data-uri'));
    qr.make();
    var n = qr.getModuleCount();
    var quiet = 4;
    var size = n + quiet * 2;
    var svg = document.createElementNS(SVG, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
    svg.setAttribute('shape-rendering', 'crispEdges');
    svg.setAttribute('aria-hidden', 'true');
    var bg = document.createElementNS(SVG, 'rect');
    bg.setAttribute('width', size);
    bg.setAttribute('height', size);
    bg.setAttribute('fill', '#ffffff');
    svg.appendChild(bg);
    var d = '';
    for (var r = 0; r < n; r++) {
      for (var c = 0; c < n; c++) {
        if (qr.isDark(r, c)) d += 'M' + (c + quiet) + ' ' + (r + quiet) + 'h1v1h-1z';
      }
    }
    var path = document.createElementNS(SVG, 'path');
    path.setAttribute('d', d);
    path.setAttribute('fill', '#0f172a');
    svg.appendChild(path);
    box.appendChild(svg);
  }

  function flashButton(btn, text) {
    var old = btn.textContent;
    btn.textContent = text;
    setTimeout(function () { btn.textContent = old; }, 1600);
  }

  function copy(text, btn) {
    var done = function () { flashButton(btn, 'Copied'); };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, function () { flashButton(btn, 'Copy failed'); });
    } else {
      var t = document.createElement('textarea');
      t.value = text;
      document.body.appendChild(t);
      t.select();
      try { document.execCommand('copy'); done(); } catch (e) { flashButton(btn, 'Copy failed'); }
      t.remove();
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    drawQr(document.getElementById('tfQr'));

    var keyBtn = document.querySelector('[data-copy-key]');
    var key = document.getElementById('tfKey');
    if (keyBtn && key) {
      keyBtn.addEventListener('click', function () { copy(key.textContent.replace(/\s+/g, ''), keyBtn); });
    }

    var list = document.querySelector('[data-codes]');
    if (list) {
      var codes = list.getAttribute('data-codes').split(' ');
      var text = 'ITOL CRM backup codes\n'
        + 'Each code works once. Keep them somewhere safe.\n\n'
        + codes.join('\n') + '\n';
      var b;
      if ((b = document.querySelector('[data-codes-copy]'))) {
        b.addEventListener('click', function () { copy(codes.join('\n'), this); });
      }
      if ((b = document.querySelector('[data-codes-download]'))) {
        b.addEventListener('click', function () {
          var a = document.createElement('a');
          a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
          a.download = 'itol-crm-backup-codes.txt';
          document.body.appendChild(a);
          a.click();
          setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 0);
        });
      }
      if ((b = document.querySelector('[data-codes-print]'))) {
        b.addEventListener('click', function () { window.print(); });
      }
    }

    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
      f.addEventListener('submit', function (e) {
        if (!confirm(f.getAttribute('data-confirm'))) e.preventDefault();
      });
    });
  });
})();
