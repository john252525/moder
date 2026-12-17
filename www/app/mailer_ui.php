<?php
declare(strict_types=1);

/** Страница состояния мейлера (только показ, роль ops). */
function ui_mailer_page(): never
{
    $opsTokens = cfg('tokens')['ops'] ?? [];
    if ($opsTokens === []) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        echo layout('Не настроено', '<div class="card" style="max-width:520px;margin:60px auto"><h1>Ops-доступ не настроен</h1><p class="muted">Задайте MODER_TOKEN_OPS.</p></div>');
        exit;
    }
    $opsToken = $opsTokens[0];
    $cookieVal = hash('sha256', 'ops|' . $opsToken);
    $isOps = in_array('ops', auth_roles(), true)
        || (isset($_COOKIE['moder_ops']) && hash_equals($cookieVal, (string)$_COOKIE['moder_ops']));

    if (!$isOps && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ops_token'])) {
        if (hash_equals($opsToken, trim((string)$_POST['ops_token']))) {
            setcookie('moder_ops', $cookieVal, [
                'expires' => time() + 86400 * 7,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => isset($_SERVER['HTTPS']),
            ]);
            header('Location: /mailer/');
            exit;
        }
        $loginError = 'Неверный токен';
    }

    if (!$isOps) {
        http_response_code(401);
        header('Content-Type: text/html; charset=utf-8');
        $errHtml = isset($loginError) ? '<div class="notice notice-no">' . e($loginError) . '</div>' : '';
        echo layout('Мейлер — вход', '<div class="card" style="max-width:420px;margin:60px auto">'
            . '<h1 style="text-align:center">Мейлер</h1>'
            . '<p class="muted" style="text-align:center;margin-top:0">Нужен ops-токен</p>'
            . $errHtml
            . '<form method="post" action="/mailer/" style="display:flex;flex-direction:column;gap:10px;margin-top:16px">'
            . '<input type="password" name="ops_token" placeholder="MODER_TOKEN_OPS" required style="background:#12151c;border:1px solid var(--br);color:var(--txt);border-radius:9px;padding:11px 14px;font:inherit">'
            . '<button type="submit">Войти</button></form></div>');
        exit;
    }

    echo layout('Мейлер — состояние', ui_mailer_content() . ui_mailer_js(), true);
    exit;
}

function ui_mailer_content(): string
{
    return <<<'HTMLU'
<div id="m-root">
  <div class="toolbar">
    <div class="chips" id="m-chips"><span class="muted small">загрузка…</span></div>
    <span style="flex:1"></span>
    <a href="/" class="btn-ghost" style="text-decoration:none">← к очереди</a>
    <button type="button" id="m-inbox" class="btn-ghost">✉ проверить почту</button>
    <button type="button" id="m-refresh" class="btn-ghost">⟳ обновить</button>
  </div>
  <div id="m-inbox-summary" class="chips" style="margin-bottom:10px"></div>
  <div id="m-error"></div>
  <div class="grid" style="grid-template-columns:1fr 360px">
    <div class="col-main">
      <h3>Аккаунты (отправители)</h3>
      <div id="m-accounts"><span class="muted small">…</span></div>
      <h3 style="margin-top:18px">Ждут отправки (approved)</h3>
      <div id="m-approved"><span class="muted small">…</span></div>
      <h3 style="margin-top:18px">Последние отправки</h3>
      <div id="m-recent"><span class="muted small">…</span></div>
    </div>
    <div class="col-side">
      <h3>Дневной лимит</h3>
      <div id="m-progress"><span class="muted small">…</span></div>
      <h3 style="margin-top:16px">Настройки</h3>
      <div id="m-config"><span class="muted small">…</span></div>
      <h3 style="margin-top:16px">Состояние</h3>
      <div id="m-state"><span class="muted small">…</span></div>
      <h3 style="margin-top:16px">Проблемы</h3>
      <div id="m-problems"><span class="muted small">—</span></div>
    </div>
  </div>
</div>

<!-- Модалка: список непрочитанных писем ящика -->
<div id="unseenModal" class="modal-back" hidden>
  <div class="modal-box" role="dialog" aria-modal="true" style="max-width:820px">
    <div class="modal-head"><span id="unseenTitle">Непрочитанные</span><button type="button" class="modal-x" data-close="unseenModal" aria-label="Закрыть">×</button></div>
    <div class="modal-body" id="unseenBody" style="font-family:inherit;white-space:normal;padding:0"></div>
  </div>
</div>

<!-- Модалка: тело письма -->
<div id="msgModal" class="modal-back" hidden>
  <div class="modal-box" role="dialog" aria-modal="true" style="max-width:820px">
    <div class="modal-head"><span id="msgTitle">Письмо</span><button type="button" class="modal-x" data-close="msgModal" aria-label="Закрыть">×</button></div>
    <div class="modal-body" id="msgBody" style="font-family:inherit;white-space:normal"></div>
  </div>
</div>
HTMLU;
}

function ui_mailer_js(): string
{
    return <<<'JS'
<script>
(function(){
  var root = document.getElementById('m-root');
  if (!root) return;
  function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
  function kvs(obj){return Object.keys(obj).map(function(k){return '<tr><th>'+esc(k)+'</th><td>'+esc(obj[k])+'</td></tr>';}).join('');}
  function set(id,html){var el=document.getElementById(id);if(el)el.innerHTML=html;}
  function render(d){
    var cfg=d.config||{},prog=d.progress||{},st=d.state||{};
    var limit=prog.daily_limit|0,sent=prog.sent_today_db|0,left=prog.left_today|0;
    var ap=(d.queue&&d.queue.approved)||[];
    set('m-chips',
      '<span class="chip">Сегодня <b>'+sent+'</b></span>'+
      '<span class="chip">Лимит <b>'+limit+'</b></span>'+
      '<span class="chip'+(left===0?' chip-warn':'')+'">Осталось <b>'+left+'</b></span>'+
      '<span class="chip">В очереди <b>'+ap.length+'</b></span>');
    window.__ACCOUNTS__ = d.accounts || [];
    renderAccounts();
    set('m-approved',ap.length?'<table class="tbl"><thead><tr><th>Кому</th><th>От</th><th>Проект</th><th>Одобрено</th><th>Взят</th></tr></thead><tbody>'+
      ap.map(function(r){return '<tr><td>'+esc(r.recipients)+'</td><td><code>'+esc(r.sender||'—')+'</code></td><td>'+esc(r.project)+'</td><td class="small muted nowrap">'+esc(r.reviewed_at||'—')+'</td><td class="small">'+esc(r.claimed_at||'ждёт')+'</td></tr>';}).join('')+
      '</tbody></table>':'<p class="muted small">очередь пуста</p>');
    var re=(d.recent&&d.recent.applied)||[];
    set('m-recent',re.length?'<table class="tbl"><thead><tr><th>Когда</th><th>Кому</th></tr></thead><tbody>'+
      re.map(function(r){return '<tr><td class="small muted nowrap">'+esc(r.applied_at)+'</td><td>'+esc(r.recipients)+'</td></tr>';}).join('')+
      '</tbody></table>':'<p class="muted small">нет отправок</p>');
    set('m-progress','<table class="kv">'+
      '<tr><th>Лимит/сутки</th><td>'+limit+'</td></tr>'+
      '<tr><th>Отправлено</th><td>'+sent+'</td></tr>'+
      '<tr><th>Осталось</th><td><b class="'+(left===0?'bad':'ok')+'">'+left+'</b></td></tr></table>');
    set('m-config','<table class="kv">'+kvs({
      'dry_run':cfg.dry_run?'ДА (не отправляет)':'боевой',
      'mode':cfg.mode,'batch_size':cfg.batch_size,'window':cfg.window,
      'tz':cfg.tz,'poll_interval':(cfg.poll_interval||0)+' c','min_gap':(cfg.min_gap||0)+' c'
    })+'</table>');
    set('m-state','<table class="kv">'+
      '<tr><th>state.json</th><td>'+(st.file_readable?'читается':'НЕ читается')+'</td></tr>'+
      '<tr><th>День</th><td>'+esc(st.day||'—')+'</td></tr>'+
      '<tr><th>Счётчик (файл)</th><td>'+esc(st.sent_today_file)+'</td></tr>'+
      '<tr><th>Последний цикл</th><td>'+esc(st.last_loop||'—')+'</td></tr></table>');
    var probs=[];
    var stuck=(d.queue&&d.queue.stuck)||[];
    var failed=(d.recent&&d.recent.failed)||[];
    if(stuck.length)probs.push('<div class="notice notice-warn">Зависших: '+stuck.length+'</div>');
    if(failed.length)probs.push('<div class="notice notice-no">Failed: '+failed.length+'</div>');
    set('m-problems',probs.length?probs.join(''):'<span class="muted small">проблем нет</span>');
  }
  var inboxData = null;

  function unseenFor(from){
    if (!inboxData || !inboxData.accounts) return null;
    for (var i=0;i<inboxData.accounts.length;i++){
      if (inboxData.accounts[i].from === from) return inboxData.accounts[i];
    }
    return null;
  }

  function renderAccounts(){
    var acc = window.__ACCOUNTS__ || [];
    if (!acc.length){
      set('m-accounts','<p class="muted small">аккаунты не заданы</p>');
      return;
    }
    var html = '<table class="tbl"><thead><tr><th>From</th><th>SMTP</th><th>Непрочитанных</th><th>Имя</th></tr></thead><tbody>';
    acc.forEach(function(a){
      var box = unseenFor(a.from);
      var badge;
      if (box === null){
        badge = '<span class="muted small">—</span>';
      } else if (box.error){
        badge = '<span class="badge b-failed" title="'+esc(box.error)+'">ошибка</span>';
      } else if (box.unseen === 0){
        badge = '<span class="badge b-sent">0</span>';
      } else {
        badge = '<button type="button" class="badge b-pending unseen-open" data-from="'+esc(a.from)+'" title="Показать непрочитанные" style="cursor:pointer;border:none">'+esc(box.unseen)+'</button> <span class="muted small">из '+esc(box.messages)+'</span>';
      }
      html += '<tr><td><b>'+esc(a.from)+'</b></td><td><code>'+esc(a.host)+':'+esc(a.port)+'</code></td><td>'+badge+'</td><td>'+esc(a.from_name||'—')+'</td></tr>';
    });
    html += '</tbody></table>';
    set('m-accounts', html);
  }

  function loadInbox(){
    var btn = document.getElementById('m-inbox');
    if (btn) { btn.textContent = '⏳ проверяю…'; }
    fetch('/api/mailer/inbox', {headers:{'Accept':'application/json'}, credentials:'same-origin'})
      .then(function(r){ return r.json().then(function(d){ return {ok:r.ok, code:r.status, d:d}; }); })
      .then(function(x){
        if (!x.ok){
          set('m-inbox-summary','<span class="chip chip-warn">Не удалось: HTTP '+x.code+'</span>');
          return;
        }
        inboxData = (x.d && x.d.imap) || null;
        renderAccounts();
        // Сводка
        if (!inboxData || !inboxData.accounts){
          set('m-inbox-summary','<span class="chip chip-warn">Проверка ещё не запускалась</span>');
          return;
        }
        var total = 0, when = inboxData.checked_at || '—';
        var chips = inboxData.accounts.map(function(a){
          if (a.error) return '<span class="chip chip-warn" title="'+esc(a.error)+'">'+esc(a.from)+': ошибка</span>';
          total += (a.unseen || 0);
          return '<span class="chip">'+esc(a.from)+' <b>'+esc(a.unseen)+'</b></span>';
        }).join('');
        chips = '<span class="chip"><b>'+total+'</b> непрочитанных</span>' + chips +
                '<span class="chip muted">проверено '+esc(when)+'</span>';
        set('m-inbox-summary', chips);
      })
      .catch(function(e){
        set('m-inbox-summary','<span class="chip chip-warn">Сеть: '+esc(e.message)+'</span>');
      })
      .finally(function(){ if (btn) btn.textContent = '✉ проверить почту'; });
  }

  function load(){
    fetch('/api/mailer/status',{headers:{'Accept':'application/json'},credentials:'same-origin'})
      .then(function(r){return r.json().then(function(d){return {ok:r.ok,code:r.status,d:d};});})
      .then(function(x){if(!x.ok){set('m-chips','<span class="chip chip-warn">HTTP '+x.code+': '+esc((x.d&&(x.d.message||x.d.error))||'')+'</span>');return;}set('m-error','');render(x.d);})
      .catch(function(e){set('m-error','<div class="notice notice-no">Сеть: '+esc(e.message)+'</div>');});
  }
  var b=document.getElementById('m-refresh');
  if(b)b.addEventListener('click',load);
  var ib=document.getElementById('m-inbox');
  if(ib)ib.addEventListener('click',loadInbox);
  load();
  // Непрочитанные подтягиваем отдельно (сразу и по клику)
  setTimeout(loadInbox, 800);
  setInterval(load,30000);

  // ---- Непрочитанные: клик по счётчику -> список тем; клик по теме -> тело ----
  var unseenModal = document.getElementById('unseenModal');
  var unseenBody = document.getElementById('unseenBody');
  var unseenTitle = document.getElementById('unseenTitle');
  var msgModal = document.getElementById('msgModal');
  var msgBody = document.getElementById('msgBody');
  var msgTitle = document.getElementById('msgTitle');

  function closeModal(m){ if (m) m.hidden = true; }
  function openModal(m){ if (m) m.hidden = false; }

  function fmtDate(s){
    if (!s) return '';
    var d = new Date(s);
    if (isNaN(d.getTime())) return s;
    return d.toLocaleString();
  }

  function showUnseen(from){
    var box = unseenFor(from);
    unseenTitle.textContent = 'Непрочитанные: ' + from;
    var list = (box && box.unseen_list) || [];
    if (!list.length){
      unseenBody.innerHTML = '<div style="padding:16px 18px" class="muted small">Нет непрочитанных (или список ещё не собран — нажмите «проверить почту»).</div>';
    } else {
      var rows = list.map(function(m){
        return '<tr class="row unseen-item" data-from="'+esc(from)+'" data-uid="'+esc(m.uid)+'" data-subject="'+esc(m.subject||'')+'">'+
          '<td style="white-space:nowrap" class="small muted">'+esc(fmtDate(m.date))+'</td>'+
          '<td class="small">'+esc(m.from)+'</td>'+
          '<td><b>'+esc(m.subject||'(без темы)')+'</b></td></tr>';
      }).join('');
      unseenBody.innerHTML = '<div style="max-height:65vh;overflow:auto"><table class="tbl"><thead><tr><th>Дата</th><th>От</th><th>Тема</th></tr></thead><tbody>'+rows+'</tbody></table></div>';
    }
    openModal(unseenModal);
  }

  function showMessage(from, uid, subject){
    msgTitle.textContent = subject || 'Письмо';
    msgBody.innerHTML = '<div style="padding:16px 18px" class="muted small">загрузка…</div>';
    openModal(msgModal);
    fetch('/api/mailer/message?from='+encodeURIComponent(from)+'&uid='+encodeURIComponent(uid),
          {headers:{'Accept':'application/json'},credentials:'same-origin'})
      .then(function(r){return r.json().then(function(d){return {ok:r.ok,code:r.status,d:d};});})
      .then(function(x){
        if (!x.ok){
          msgBody.innerHTML = '<div style="padding:16px 18px"><div class="notice notice-no">Ошибка: '+esc((x.d&&(x.d.message||x.d.error))||('HTTP '+x.code))+'</div></div>';
          return;
        }
        var d = x.d || {};
        var meta = '<div style="padding:12px 18px;border-bottom:1px solid var(--br)" class="small muted">'+
          '<div><b>От:</b> '+esc(d.from||'')+'</div>'+
          '<div><b>Тема:</b> '+esc(d.subject||'')+'</div>'+
          '<div><b>Дата:</b> '+esc(fmtDate(d.date))+'</div></div>';
        var body = '';
        if (d.html){
          // HTML письма — в песочнице iframe (srcdoc), как в render.php.
          var doc = '<base target="_blank"><style>body{font:14px/1.5 system-ui,Arial,sans-serif;padding:12px;color:#111;background:#fff}</style>' + d.html;
          body = '<iframe sandbox referrerpolicy="no-referrer" style="width:100%;height:420px;border:0;background:#fff" srcdoc="'+esc(doc)+'"></iframe>' +
                 '<details style="padding:0 18px 12px"><summary class="muted small">HTML источника</summary><pre style="white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,Menlo,monospace;font-size:12px">'+esc(d.html)+'</pre></details>';
          if (d.body){
            body += '<details style="padding:0 18px 16px"><summary class="muted small">Текстовая часть</summary><pre style="white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,Menlo,monospace;font-size:13px">'+esc(d.body)+'</pre></details>';
          }
        } else if (d.body){
          body = '<pre style="margin:0;padding:16px 18px;white-space:pre-wrap;word-break:break-word;font-family:ui-monospace,Menlo,monospace;font-size:13px">'+esc(d.body)+'</pre>';
        } else {
          body = '<div style="padding:16px 18px" class="muted small">Пустое тело письма</div>';
        }
        msgBody.innerHTML = '<div style="max-height:65vh;overflow:auto">'+meta+body+'</div>';
      })
      .catch(function(e){
        msgBody.innerHTML = '<div style="padding:16px 18px"><div class="notice notice-no">Сеть: '+esc(e.message)+'</div></div>';
      });
  }

  // Делегирование кликов: счётчик непрочитанных / тема письма / закрытие модалок
  document.addEventListener('click', function(ev){
    var t = ev.target;
    if (!t || !t.closest) return;
    var open = t.closest('.unseen-open');
    if (open){
      ev.preventDefault();
      showUnseen(open.getAttribute('data-from'));
      return;
    }
    var item = t.closest('.unseen-item');
    if (item){
      ev.preventDefault();
      showMessage(item.getAttribute('data-from'), item.getAttribute('data-uid'), item.getAttribute('data-subject')||'');
      return;
    }
    var cl = t.closest('[data-close]');
    if (cl){
      ev.preventDefault();
      closeModal(document.getElementById(cl.getAttribute('data-close')));
      return;
    }
    if (t === unseenModal) closeModal(unseenModal);
    if (t === msgModal) closeModal(msgModal);
  });
  document.addEventListener('keydown', function(e){
    if (e.key === 'Escape'){ closeModal(unseenModal); closeModal(msgModal); }
  });
})();
</script>
JS;
}
