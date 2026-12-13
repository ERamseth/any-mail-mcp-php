// Visual signature editor (progressive enhancement: without JavaScript the HTML field is used directly).
(function () {
  var form = document.querySelector('form.sig-edit');
  if (!form || !document.execCommand) return;
  var area = form.querySelector('.sig-html');
  var editor = form.querySelector('.sig-editor');
  var bar = form.querySelector('.sig-toolbar');
  var linkbar = form.querySelector('.sig-linkbar');
  var linkInput = linkbar.querySelector('input');
  var logo = form.getAttribute('data-logo') || '';
  var mode = 'visual';
  var saved = null;

  var toVisual = function (html) { return logo ? html.split('cid:logo').join(logo) : html; };
  var toEmail = function (html) { return logo ? html.split(logo.replace(/&/g, '&amp;')).join('cid:logo').split(logo).join('cid:logo') : html; };

  editor.innerHTML = toVisual(area.value);
  bar.hidden = false;
  editor.hidden = false;
  area.hidden = true;
  form.querySelector('.sig-html-label').hidden = true;
  form.querySelector('.sig-html-hint').hidden = true;
  try { document.execCommand('styleWithCSS', false, true); } catch (e) { /* older browsers */ }

  var keep = function () {
    var s = window.getSelection();
    if (s.rangeCount && editor.contains(s.anchorNode)) saved = s.getRangeAt(0).cloneRange();
  };
  var restore = function () {
    editor.focus();
    if (saved) { var s = window.getSelection(); s.removeAllRanges(); s.addRange(saved); }
  };
  var currentLink = function () {
    var n = saved ? saved.commonAncestorContainer : null;
    while (n && n !== editor) { if (n.nodeName === 'A') return n; n = n.parentNode; }
    return null;
  };
  editor.addEventListener('keyup', keep);
  editor.addEventListener('mouseup', keep);
  editor.addEventListener('blur', keep);

  var setMode = function (m) {
    if (m === mode) return;
    if (m === 'html') { area.value = toEmail(editor.innerHTML); } else { editor.innerHTML = toVisual(area.value); }
    mode = m;
    editor.hidden = m === 'html';
    area.hidden = m !== 'html';
    form.querySelector('.sig-html-hint').hidden = m !== 'html';
    linkbar.hidden = true;
    bar.querySelectorAll('[data-cmd]').forEach(function (b) { b.disabled = m === 'html'; });
    bar.querySelectorAll('[data-mode]').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-mode') === m); });
  };

  // Toolbar buttons must not take the focus away from the text.
  bar.addEventListener('mousedown', function (ev) { if (ev.target.closest('button')) ev.preventDefault(); });
  bar.addEventListener('click', function (ev) {
    var b = ev.target.closest('button');
    if (!b) return;
    if (b.hasAttribute('data-mode')) { setMode(b.getAttribute('data-mode')); return; }
    var cmd = b.getAttribute('data-cmd');
    keep();
    if (cmd === 'link') {
      var a = currentLink();
      linkInput.value = a ? a.getAttribute('href') : '';
      linkbar.hidden = false;
      linkInput.focus();
      return;
    }
    restore();
    if (cmd === 'logo') {
      document.execCommand('insertHTML', false, '<img src="' + logo + '" alt="" height="40" style="height:40px">');
    } else {
      document.execCommand(cmd, false, null);
    }
    keep();
  });
  bar.querySelector('input[type=color]').addEventListener('input', function (ev) {
    restore();
    document.execCommand('foreColor', false, ev.target.value);
    keep();
  });

  var applyLink = function () {
    var url = linkInput.value.trim();
    if (url && !/^(https?:|mailto:|tel:)/i.test(url)) url = (url.indexOf('@') > 0 ? 'mailto:' : 'https://') + url;
    var a = currentLink();
    restore();
    if (!url) { /* nothing */ } else if (a) {
      a.setAttribute('href', url);
    } else if (saved && !saved.collapsed) {
      document.execCommand('createLink', false, url);
    } else {
      var label = url.replace(/^(https?:\/\/|mailto:|tel:)/i, '');
      document.execCommand('insertHTML', false, '<a href="' + url.replace(/"/g, '&quot;') + '">' + label.replace(/</g, '&lt;') + '</a>');
    }
    linkbar.hidden = true;
    keep();
  };
  linkbar.addEventListener('click', function (ev) {
    var b = ev.target.closest('button');
    if (!b) return;
    var what = b.getAttribute('data-link');
    if (what === 'apply') applyLink();
    if (what === 'remove') { var a = currentLink(); restore(); if (a) { var r = document.createRange(); r.selectNodeContents(a); var s = window.getSelection(); s.removeAllRanges(); s.addRange(r); } document.execCommand('unlink', false, null); linkbar.hidden = true; }
    if (what === 'close') { linkbar.hidden = true; restore(); }
  });
  linkInput.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter') { ev.preventDefault(); applyLink(); }
    if (ev.key === 'Escape') { linkbar.hidden = true; restore(); }
  });

  form.addEventListener('submit', function () {
    if (mode === 'visual') area.value = toEmail(editor.innerHTML);
  });
})();
