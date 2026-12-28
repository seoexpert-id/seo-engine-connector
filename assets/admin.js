/* SEO Engine Connector: the settings screen. A button with data-sec-copy copies the field it names and says so. */
(function () {
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('[data-sec-copy]') : null;
    if (!btn) return;
    var field = document.getElementById(btn.getAttribute('data-sec-copy'));
    if (!field) return;
    var done = btn.parentNode.querySelector('.sec-copy__done');
    function said() {
      if (!done) return;
      done.hidden = false;
      setTimeout(function () { done.hidden = true; }, 2500);
    }
    function fallback() {
      field.focus();
      field.select();
      try { if (document.execCommand('copy')) said(); } catch (err) { /* the field stays selected to copy by hand */ }
    }
    if (navigator.clipboard && window.isSecureContext) {
      // a clipboard that never answers (a window without focus) still leaves the token selected to copy by hand
      var settled = false;
      var wait = setTimeout(function () { if (!settled) { settled = true; fallback(); } }, 1500);
      navigator.clipboard.writeText(field.value).then(function () {
        if (settled) return;
        settled = true; clearTimeout(wait); said();
      }, function () {
        if (settled) return;
        settled = true; clearTimeout(wait); fallback();
      });
    } else {
      fallback();
    }
  });
})();
