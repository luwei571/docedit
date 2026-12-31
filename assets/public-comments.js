(function () {
  var cfg = window.PUBLIC_DOC;
  if (!cfg) return;
  var form = document.getElementById('public-comment-form');
  var list = document.getElementById('public-comment-list');
  var empty = document.getElementById('public-comment-empty');
  var count = document.getElementById('public-comment-count');
  var tip = document.getElementById('public-comment-tip');
  var nameInput = document.getElementById('public-guest-name');
  var bodyInput = document.getElementById('public-comment-body');

  try {
    var saved = localStorage.getItem('docedit_guest_name');
    if (saved) nameInput.value = saved;
  } catch (e) {}

  function render(items) {
    list.innerHTML = '';
    items.forEach(function (c) {
      var article = document.createElement('article');
      article.className = 'comment-item' + (c.resolved ? ' is-resolved' : '');
      var head = document.createElement('div');
      head.className = 'comment-head';
      var author = document.createElement('strong');
      author.textContent = c.author;
      var time = document.createElement('span');
      time.textContent = c.time_label;
      head.appendChild(author);
      if (c.guest) {
        var guest = document.createElement('span');
        guest.className = 'comment-guest';
        guest.textContent = '访客';
        head.appendChild(guest);
      }
      head.appendChild(time);
      if (c.resolved) {
        var rs = document.createElement('span');
        rs.className = 'comment-resolved';
        rs.textContent = '已解决';
        head.appendChild(rs);
      }
      article.appendChild(head);
      if (c.quote) {
        var quote = document.createElement('blockquote');
        quote.className = 'comment-quote';
        quote.textContent = c.quote;
        article.appendChild(quote);
      }
      var body = document.createElement('p');
      body.className = 'comment-body';
      body.textContent = c.body;
      article.appendChild(body);
      list.appendChild(article);
    });
    count.textContent = items.length;
    empty.hidden = items.length > 0;
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var guest = nameInput.value.trim();
    var body = bodyInput.value.trim();
    if (!guest || !body) return;
    tip.textContent = '发表中…';
    fetch(cfg.commentsUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'add',
        id: cfg.id,
        token: cfg.token,
        _csrf: cfg.csrf,
        guest_name: guest,
        body: body
      })
    }).then(function (r) { return r.json(); }).then(function (res) {
      if (!res.ok) throw new Error(res.error || '发表失败');
      try { localStorage.setItem('docedit_guest_name', guest); } catch (e) {}
      bodyInput.value = '';
      tip.textContent = '已发表';
      render(res.comments || []);
      setTimeout(function () { tip.textContent = ''; }, 2500);
    }).catch(function (err) {
      tip.textContent = err.message || '发表失败';
    });
  });
})();
