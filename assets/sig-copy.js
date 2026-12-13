// "Copy" on the signature page: puts one signature on the clipboard as rich text (HTML + plain text),
// ready to paste into Apple Mail, Outlook or Gmail. Logos are absolute links to this server.
(function () {
  document.querySelectorAll('.variant').forEach(function (card) {
    var button = card.querySelector('.sig-copy');
    var body = card.querySelector('.sig-body');
    if (!button || !body) return;
    button.hidden = false;
    button.addEventListener('click', function () {
      var html = body.innerHTML.trim();
      var text = body.innerText.trim();
      var done = function () { button.textContent = 'Copied ✓'; setTimeout(function () { button.textContent = 'Copy'; }, 2500); };
      if (navigator.clipboard && window.ClipboardItem) {
        navigator.clipboard.write([new ClipboardItem({
          'text/html': new Blob([html], { type: 'text/html' }),
          'text/plain': new Blob([text], { type: 'text/plain' })
        })]).then(done, fallback);
      } else {
        fallback();
      }
      function fallback() {
        var range = document.createRange();
        range.selectNodeContents(body);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        if (document.execCommand('copy')) done();
        sel.removeAllRanges();
      }
    });
  });
})();
