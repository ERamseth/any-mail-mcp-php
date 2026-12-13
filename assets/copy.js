// Copy buttons: <button class="copy" data-copy="value" hidden> – shown only when the browser can copy.
(function () {
  if (!navigator.clipboard) return;
  document.querySelectorAll('button.copy[data-copy]').forEach(function (button) {
    button.hidden = false;
    button.addEventListener('click', function () {
      navigator.clipboard.writeText(button.getAttribute('data-copy')).then(function () {
        button.textContent = 'Copied ✓';
        setTimeout(function () { button.textContent = 'Copy'; }, 2000);
      });
    });
  });
})();
