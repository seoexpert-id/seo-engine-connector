/* SEO Engine Connector: the editor box. Lists the changes waiting in SEO Engine for this post, and in the block editor
 * also says so at the top, before anyone edits a field one of them would change. Reads only; writes nothing.
 * Styled by assets/css/sec-admin.css (.sec-box). */
(function () {
  var box = document.getElementById('sec-waiting');
  if (!box || !window.wp || !wp.apiFetch) return;

  function el(tag, text, attrs) {
    var e = document.createElement(tag);
    if (text) e.textContent = text;
    Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); });
    return e;
  }
  function say(text) { box.textContent = ''; box.appendChild(el('p', text)); }
  function head(count, text) {
    var h = el('div', '', { class: 'sec-box__head' });
    h.appendChild(el('span', String(count), { class: 'sec-box__count' + (count ? '' : ' sec-box__count--zero'), 'aria-hidden': 'true' }));
    h.appendChild(el('span', text));
    return h;
  }

  wp.apiFetch({ path: '/seo-engine/v1/editor/waiting/' + box.dataset.post }).then(function (items) {
    box.textContent = '';
    if (!items.length) {
      box.appendChild(head(0, 'Nothing waiting in SEO Engine for this page.'));
      return;
    }
    var text = items.length === 1 ? '1 change is waiting in SEO Engine for this page.' : items.length + ' changes are waiting in SEO Engine for this page.';
    box.appendChild(head(items.length, text));
    var list = el('ul', '', { class: 'sec-box__list' });
    items.forEach(function (a) {
      var li = el('li', '', { class: 'sec-box__item' });
      li.appendChild(/^https?:\/\//.test(a.url) ? el('a', a.label, { href: a.url, target: '_blank', rel: 'noopener' }) : el('strong', a.label));
      if (a.preview) li.appendChild(el('div', a.preview, { class: 'sec-box__preview' }));
      list.appendChild(li);
    });
    box.appendChild(list);
    var tell = 'Editing these fields here outdates the waiting change. Apply or reject it in SEO Engine first.';
    box.appendChild(el('p', tell, { class: 'sec-box__note' }));

    var data = window.wp.data;   // other plugins load the editor's stores on the classic screen too, so ask the page
    if (data && document.body.classList.contains('block-editor-page')) {
      var fields = items.map(function (a) { return a.label; }).filter(function (l, i, all) { return all.indexOf(l) === i; });
      data.dispatch('core/notices').createWarningNotice(text.replace('.', ': ') + fields.join(', ') + '. ' + tell, {
        id: 'sec-waiting',
        actions: /^https?:\/\//.test(items[0].url) ? [{ label: 'Open in SEO Engine', url: items[0].url }] : []
      });
    }
  }, function (e) {
    say((e && e.message) || 'SEO Engine could not be reached.');
  });
})();
