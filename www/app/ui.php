<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/render.php';
require_once __DIR__ . '/mailer_ui.php';

function ui_handle(string $method, string $path, array $query, array $post): never
{
    // UI работает только если задан MODER_TOKEN_MODER (иначе вход невозможен)
    $moderToken = getenv('MODER_TOKEN_MODER') ?: '';
    // Cookie-секрет: отдельный MODER_UI_SECRET или производный от токена (детерминированный)
    $secret = getenv('MODER_UI_SECRET') ?: '';
    if ($secret === '' && $moderToken !== '') {
        $secret = hash('sha256', 'moder-ui|' . $moderToken);
    }
    if ($moderToken === '' || $secret === '') {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        echo layout('Не настроено', '<div class="card" style="max-width:520px;margin:80px auto"><h1>Сервис не настроен</h1><p class="muted">Задайте MODER_TOKEN_MODER в окружении (см. <code>.env.example</code>) и перезапустите контейнер.</p></div>');
        exit;
    }

    // --- /mailer/ : вьювер состояния мейлера (свой токен ops, до moder-проверки) ---
    if ($path === '/mailer' || $path === '/mailer/') {
        ui_mailer_page();
    }
    if ($path === '/mailer/logout') {
        setcookie('moder_ops', '', ['expires' => 1, 'path' => '/']);
        header('Location: /mailer/');
        exit;
    }

    // Выход
    if ($path === '/logout') {
        setcookie('moder_ui', '', ['expires' => 1, 'path' => '/']);
        header('Location: /'); exit;
    }

    // Вход через POST-форму (токен не попадает в access.log)
    $loginError = null;
    if ($path === '/login' && $method === 'POST') {
        $tok = trim((string)($post['token'] ?? ''));
        if ($tok !== '' && hash_equals($moderToken, $tok)) {
            setcookie('moder_ui', $secret, [
                'expires' => time() + 86400 * 7,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => isset($_SERVER['HTTPS']),
            ]);
            header('Location: /'); exit;
        }
        $loginError = 'Неверный токен';
    }

    // Совместимость: вход по ссылке ?ui_token=...
    if (isset($query['ui_token']) && hash_equals($moderToken, (string)$query['ui_token'])) {
        setcookie('moder_ui', $secret, [
            'expires' => time() + 86400 * 7,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => isset($_SERVER['HTTPS']),
        ]);
        header('Location: /'); exit;
    }

    $moder = (auth_role() === 'moder') || (isset($_COOKIE['moder_ui']) && hash_equals($secret, (string)$_COOKIE['moder_ui']));
    if (!$moder) {
        http_response_code(401);
        header('Content-Type: text/html; charset=utf-8');
        echo ui_login_page($loginError);
        exit;
    }

    $m = [];  // безопасная инициализация для preg_match-групп
    switch (true) {
        case $path === '/' || $path === '/index.php':
            echo ui_list($query); exit;
        case preg_match('#^/item/([0-9a-f-]{36})$#', $path, $m):
            try {
                echo ui_item($m[1]); exit;
            } catch (ApiError $ex) {
                http_response_code(404);
                echo layout('Не найдено', '<div class="card" style="max-width:520px;margin:60px auto"><h1>Запись не найдена</h1><p class="muted">' . e($ex->getMessage()) . '</p><p><a href="/">← К очереди</a></p></div>');
                exit;
            }
        case preg_match('#^/item/([^/]+)$#', $path):
            http_response_code(400);
            echo layout('Неверный id', '<div class="card" style="max-width:520px;margin:60px auto"><h1>Неверный id</h1><p class="muted">Ожидается UUID, получено: <code>' . e($m[1]) . '</code></p><p><a href="/">← К очереди</a></p></div>');
            exit;
        case preg_match('#^/item/([0-9a-f-]{36})/edit$#', $path, $m) && $method === 'GET':
            echo ui_edit($m[1]); exit;
        case preg_match('#^/item/([0-9a-f-]{36})/update$#', $path, $m) && $method === 'POST':
            ui_update($m[1], $post); exit;
        case preg_match('#^/item/([0-9a-f-]{36})/(approve|reject|revoke|mark)$#', $path, $m) && $method === 'POST':
            ui_action($m[1], $m[2], $post); exit;
        case $path === '/bulk' && $method === 'POST':
            ui_bulk($post); exit;
        case $path === '/stats':
            echo ui_stats(); exit;
        default:
            http_response_code(404);
            echo layout('404', '<h1>Не найдено</h1><p><a href="/">← Назад</a></p>');
            exit;
    }
}

function ui_login_page(?string $error = null): string
{
    $errHtml = $error !== null ? '<div class="notice notice-no" style="text-align:left">' . e($error) . '</div>' : '';
    return layout('Вход', <<<HTML
<div class="card" style="max-width:420px;margin:80px auto">
  <h1 style="text-align:center">◆ moder</h1>
  <p class="muted" style="text-align:center;margin-top:0">Очередь премодерации</p>
  {$errHtml}
  <form method="post" action="/login" style="display:flex;flex-direction:column;gap:10px;margin-top:16px">
    <input type="password" name="token" placeholder="Токен модератора"
           style="background:#12151c;border:1px solid var(--br);color:var(--txt);border-radius:9px;padding:11px 14px;font:inherit;width:100%"
           autofocus required>
    <button type="submit" style="width:100%">Войти</button>
  </form>
</div>
HTML);
}

function ui_action(string $id, string $action, array $post): void
{
    $item = fetch_item($id);
    $actor = 'moder-ui';
    // Возврат туда, откуда пришли: из списка -> обратно в список (с сохранением фильтров),
    // из карточки -> в карточку.
    $fromList = (($post['back'] ?? '') === 'list');
    $backQs = isset($post['back_qs']) ? (string)$post['back_qs'] : '';
    if ($fromList && $backQs !== '' && preg_match('/^[?&][\w=&%.:+\-]*$/', $backQs)) {
        $returnUrl = '/' . $backQs;
    } elseif ($fromList) {
        $returnUrl = '/';
    } else {
        $returnUrl = "/item/$id";
    }

    if ($action === 'revoke') {
        if ($item['status'] !== 'approved') {
            flash('Отозвать можно только одобренное (не применённое) задание');
            header("Location: $returnUrl"); exit;
        }
        db()->prepare("UPDATE moderation_queue SET status='pending', reviewed_by=NULL, reviewed_at=NULL, claimed_at=NULL WHERE id=? AND status='approved'")->execute([$id]);
        log_event($id, $actor, 'revoked', 'одобрение отозвано');
        if ($item['claimed_at'] !== null) {
            flash('Внимание: задание уже было взято воркером — отозвано, но проверьте дубли');
        } else {
            flash('Одобрение отозвано, задание вернулось на модерацию');
        }
        header("Location: $returnUrl"); exit;
    }

    if ($action === 'mark') {
        // Ручная пометка результата для НЕ-email (телега и т.п.). Email — только через mailer.
        if ($item['type'] === 'email') {
            flash('Email нельзя отметить вручную — им занимается mailer');
            header("Location: $returnUrl"); exit;
        }
        if ($item['status'] !== 'approved') {
            flash('Отметить можно только одобренное (approved) задание');
            header("Location: $returnUrl"); exit;
        }
        $outcome = (string)($post['outcome'] ?? '');
        $comment = trim((string)($post['comment'] ?? ''));
        if ($outcome === 'applied') {
            db()->prepare("UPDATE moderation_queue SET status='applied', applied_at=NOW(), apply_error=NULL WHERE id=? AND status='approved'")
                ->execute([$id]);
            log_event($id, $actor, 'manual_applied', $comment !== '' ? $comment : 'отмечено вручную');
            flash('Отмечено как отправленное');
        } elseif ($outcome === 'failed') {
            if ($comment === '') { flash('Укажите, что не вышло'); header("Location: $returnUrl"); exit; }
            db()->prepare("UPDATE moderation_queue SET status='failed', apply_error=? WHERE id=? AND status='approved'")
                ->execute([$comment, $id]);
            log_event($id, $actor, 'manual_failed', $comment);
            flash('Отмечено как не отправленное');
        } else {
            flash('Неизвестный результат');
        }
        header("Location: $returnUrl"); exit;
    }

    if ($action === 'approve') {
        if ($item['status'] !== 'pending') { flash('Запись уже обработана'); header("Location: $returnUrl"); exit; }
        db()->prepare("UPDATE moderation_queue SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'")->execute([$actor, $id]);
        log_event($id, $actor, 'approved', isset($post['comment']) ? trim((string)$post['comment']) : null);
    } else {
        $reason = trim((string)($post['rejection_reason'] ?? ''));
        if ($reason === '') { flash('Укажите причину отказа'); header("Location: $returnUrl"); exit; }
        if ($item['status'] !== 'pending') { flash('Запись уже обработана'); header("Location: $returnUrl"); exit; }
        db()->prepare("UPDATE moderation_queue SET status='rejected', reviewed_by=?, reviewed_at=NOW(), rejection_reason=? WHERE id=? AND status='pending'")->execute([$actor, $reason, $id]);
        log_event($id, $actor, 'rejected', $reason);
    }
    flash($action === 'approve' ? 'Одобрено' : 'Отклонено');
    header("Location: $returnUrl"); exit;
}

function flash(?string $msg = null): ?string
{
    if ($msg !== null) { $_SESSION['flash'] = $msg; return null; }
    $m = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $m;
}

/**
 * Массовые действия над выбранными записями (approve/reject).
 * Работаем только с pending — остальные молча пропускаем и сообщаем в flash.
 */
function ui_bulk(array $post): void
{
    $rawIds = $post['ids'] ?? [];
    if (!is_array($rawIds)) { $rawIds = []; }
    $ids = [];
    foreach ($rawIds as $v) {
        if (is_string($v) && preg_match('/^[0-9a-f-]{36}$/', $v)) { $ids[] = $v; }
    }
    $ids = array_values(array_unique($ids));
    if ($ids === []) {
        flash('Ничего не выбрано');
        header('Location: /'); exit;
    }

    $action = (string)($post['action'] ?? 'approve');
    $comment = trim((string)($post['comment'] ?? ''));
    $reason = trim((string)($post['rejection_reason'] ?? ''));
    $actor = 'moder-ui';

    if ($action === 'reject' && $reason === '') {
        flash('Для массового отказа нужна причина');
        header('Location: /'); exit;
    }

    $pdo = db();
    $done = 0;
    $skipped = 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $pdo->beginTransaction();
    try {
        if ($action === 'approve') {
            $st = $pdo->prepare("UPDATE moderation_queue SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE status='pending' AND id IN ($in)");
            $st->execute(array_merge([$actor], $ids));
            $done = $st->rowCount();
            foreach ($ids as $id) { log_event($id, $actor, 'approved_bulk', $comment !== '' ? $comment : null); }
        } else {
            $st = $pdo->prepare("UPDATE moderation_queue SET status='rejected', reviewed_by=?, reviewed_at=NOW(), rejection_reason=? WHERE status='pending' AND id IN ($in)");
            $st->execute(array_merge([$actor, $reason], $ids));
            $done = $st->rowCount();
            foreach ($ids as $id) { log_event($id, $actor, 'rejected_bulk', $reason); }
        }
        $skipped = count($ids) - $done;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash('Ошибка массового действия: ' . $e->getMessage());
        header('Location: /'); exit;
    }

    $verb = $action === 'approve' ? 'одобрено' : 'отклонено';
    $msg = "{$verb}: {$done}";
    if ($skipped > 0) { $msg .= " (пропущено {$skipped} — уже обработаны)"; }
    flash($msg);
    header('Location: /'); exit;
}

function ui_list(array $q): string
{
    // Дефолты применяем ТОЛЬКО на «холодном» заходе (нет ни одного GET-параметра).
    // Если пользователь явно выбрал «Все» (status= пустой) — уважаем выбор,
    // иначе страница будет «отскакивать» обратно на pending.
    $firstLoad = ($_GET === []);
    if ($firstLoad) {
        $q['status'] = 'pending';
        $q['schedule'] = 'today';
    }
    if (!isset($q['status'])) { $q['status'] = 'pending'; }
    if (!isset($q['schedule']) || $q['schedule'] === '') { $q['schedule'] = 'all'; }
    [$where, $args] = build_filters($q, 'moder');
    [$total, $rows] = query_items($where, $args, $q);

    $fStatus = (string)($q['status'] ?? 'pending');
    $fProject = (string)($q['project'] ?? '');
    $fType = (string)($q['type'] ?? '');
    $fAgent = (string)($q['agent_name'] ?? '');
    $fQ = (string)($q['q'] ?? '');
    $fSched = (string)($q['schedule'] ?? 'today');
    $fDateFrom = (string)($q['date_from'] ?? '');
    $fDateTo = (string)($q['date_to'] ?? '');

    $projects = db()->query('SELECT DISTINCT project FROM moderation_queue ORDER BY project')->fetchAll(PDO::FETCH_COLUMN);
    $agents = db()->query('SELECT DISTINCT agent_name FROM moderation_queue ORDER BY agent_name')->fetchAll(PDO::FETCH_COLUMN);

    $counts = db()->query("SELECT status, COUNT(*) c FROM moderation_queue GROUP BY status")->fetchAll();
    $cnt = array_column($counts, 'c', 'status');

    $opt = static function (array $items, string $cur, string $allLabel = 'Все'): string {
        $h = '<option value="">' . e($allLabel) . '</option>';
        foreach ($items as $v) {
            $h .= '<option value="' . e((string)$v) . '"' . ((string)$v === $cur ? ' selected' : '') . '>' . e((string)$v) . '</option>';
        }
        return $h;
    };

    $statusOpts = [
        'pending' => 'На модерации',
        'approved' => 'Одобрено (в работе)',
        'sending' => 'Отправляется (в работе)',
        'manual' => 'Ждут ручной отметки',
        'applied' => 'Применено',
        'rejected' => 'Отклонено',
        'failed' => 'Ошибка применения',
        'active' => 'Активные (pending+approved)',
        'sent' => 'Отправлено ранее',
        'archive' => 'Архив',
        '' => 'Все',
    ];

    $rowsHtml = '';
    foreach ($rows as $r) {
        $id = (string)$r['id'];
        $tl = $r['type'];
        $badge = status_badge($r['status']);
        $canReview = $r['status'] === 'pending';

        // чекбокс (только для pending — остальные не выбираются)
        $cb = $canReview
            ? '<input type="checkbox" class="rowcb" name="ids" value="' . e($id) . '" form="bulkForm" onclick="event.stopPropagation()">'
            : '<span class="muted">—</span>';

        // текущие query-параметры для возврата в тот же список
        $backQs = '';
        if (!empty($_GET)) {
            $qs = $_GET;
            unset($qs['ui_token']);
            if ($qs) { $backQs = '?' . http_build_query($qs); }
        }
        $backField = '<input type="hidden" name="back" value="list">'
                   . '<input type="hidden" name="back_qs" value="' . e($backQs) . '">';

        $quick = '';
        if ($canReview) {
            $quick = '<div class="quick" onclick="event.stopPropagation()">'
                . '<form method="post" action="/item/' . e($id) . '/approve" style="display:inline">'
                . $backField
                . '<button class="qbtn q-ok" title="Одобрить" type="submit">✓</button></form>'
                . '<button class="qbtn q-no" title="Отклонить" type="button" onclick="quickReject(\'' . e($id) . '\')">✗</button>'
                . '</div>';
        } elseif ($r['status'] === 'approved') {
            $quick = '<div class="quick" onclick="event.stopPropagation()">'
                . '<form method="post" action="/item/' . e($id) . '/revoke" style="display:inline" onsubmit="return confirm(\'Отозвать одобрение?\')">'
                . $backField
                . '<button class="qbtn q-rev" title="Отозвать одобрение" type="submit">↺</button></form>'
                . '</div>';
        }

        $rowsHtml .= '<tr class="row' . ($canReview ? ' row-pending' : '') . '" onclick="location.href=\'/item/' . e($id) . '\'">';
        $rowsHtml .= '<td class="cbcell">' . $cb . '</td>';
        $rowsHtml .= '<td>' . $badge . '</td>';
        $rowsHtml .= '<td><span class="tag">' . e($tl) . '</span></td>';
        $rowsHtml .= '<td><div class="ttl">' . e($r['title']) . '</div><div class="muted small">' . e(mb_substr($r['reason'], 0, 130)) . (mb_strlen($r['reason']) > 130 ? '…' : '') . '</div></td>';
        $rowsHtml .= '<td>' . e($r['project']) . '</td>';
        $rowsHtml .= '<td>' . e($r['agent_name']) . '</td>';
        $rowsHtml .= '<td class="muted small nowrap">' . e($r['created_at']) . '</td>';
        $rowsHtml .= '<td class="nowrap">' . sched_cell($r['scheduled_at'], $r['status']) . '</td>';
        // дополнительные поля из payload (справа, таблица скроллится вправо)
        $pl = json_decode((string)$r['payload'], true);
        if (!is_array($pl)) { $pl = []; }
        $tagsVal = '';
        $parts = [];
        foreach ([($r['tag1'] ?? null), ($r['tag2'] ?? null), ($r['tag3'] ?? null)] as $t) {
            if (is_string($t) && trim($t) !== '') {
                $parts[] = '<span class="tagchip" title="' . e($t) . '">' . e($t) . '</span>';
            }
        }
        if ($parts !== []) {
            $tagsVal = '<span class="taglist">' . implode('', $parts) . '</span>';
        }
        $fromVal = isset($pl['from']) && is_string($pl['from']) ? $pl['from'] : '';
        $toVal = '';
        if (isset($pl['to'])) {
            $toVal = is_array($pl['to']) ? implode(', ', array_map('strval', $pl['to'])) : (string)$pl['to'];
        }
        $subjVal = isset($pl['subject']) && is_string($pl['subject']) ? $pl['subject'] : '';
        $bodyVal = isset($pl['body']) && is_string($pl['body']) ? $pl['body'] : '';

        $rowsHtml .= '<td class="qcell">' . $quick . '</td>';
        $rowsHtml .= '<td class="extra-cell">' . ($tagsVal !== '' ? $tagsVal : '<span class="muted">—</span>') . '</td>';
        $rowsHtml .= '<td class="extra-cell">' . ($fromVal !== '' ? '<span class="clip">' . e($fromVal) . '</span>' : '<span class="muted">—</span>') . '</td>';
        $rowsHtml .= '<td class="extra-cell">' . ($toVal !== '' ? '<span class="clip">' . e($toVal) . '</span>' : '<span class="muted">—</span>') . '</td>';
        $rowsHtml .= '<td class="extra-cell">' . ($subjVal !== '' ? '<span class="clip wide">' . e($subjVal) . '</span>' : '<span class="muted">—</span>') . '</td>';
        $bodyEsc = e($bodyVal);
        $rowsHtml .= '<td class="extra-cell">' . ($bodyVal !== '' ? '<span class="clip wide body-preview" data-body="' . e($bodyVal) . '" title="Открыть письмо целиком">' . e(mb_substr($bodyVal, 0, 200)) . (mb_strlen($bodyVal) > 200 ? '…' : '') . '</span>' : '<span class="muted">—</span>') . '</td>';
        $rowsHtml .= '</tr>';
    }
    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="14" class="muted" style="text-align:center;padding:40px">Записей нет</td></tr>';
    }

    $fl = flash();
    $flash = $fl !== null ? '<div class="flash">' . e($fl) . '</div>' : '';

    $limit = (int)($q['limit'] ?? 50);
    $offset = (int)($q['offset'] ?? 0);
    $qs = $_GET; unset($qs['offset']);
    $mk = static function (int $off) use ($qs) { $qs['offset'] = $off; return '?' . http_build_query($qs); };
    $pager = '<div class="pager">';
    $pager .= 'Всего: <b>' . $total . '</b>';
    if ($offset > 0) { $pager .= ' · <a href="' . e($mk(max(0, $offset - $limit))) . '">← назад</a>'; }
    if ($offset + $limit < $total) { $pager .= ' · <a href="' . e($mk($offset + $limit)) . '">ещё →</a>'; }
    $pager .= '</div>';

    // счётчик просроченных и будущих (для чипсов)
    [$dStartU, $dEndU] = day_bounds_utc();
    $scOver = (int)db()->query("SELECT COUNT(*) FROM moderation_queue WHERE scheduled_at IS NOT NULL AND scheduled_at < " . db()->quote($dStartU) . " AND status IN ('pending','approved','failed')")->fetchColumn();
    $scFut  = (int)db()->query("SELECT COUNT(*) FROM moderation_queue WHERE scheduled_at IS NOT NULL AND scheduled_at > " . db()->quote($dEndU) . " AND status IN ('pending','approved','failed')")->fetchColumn();

    $countChip = static function (string $k, string $label) use ($cnt): string {
        $c = $k === '' ? array_sum($cnt) : (int)($cnt[$k] ?? 0);
        return '<a class="chip" href="/?status=' . e($k) . '">' . e($label) . ' <b>' . $c . '</b></a>';
    };

    $chipsHtml = $countChip('pending','На модерации') . $countChip('approved','Одобрено') . $countChip('applied','Применено') . $countChip('rejected','Отклонено') . $countChip('failed','Ошибки');
    $chipsHtml .= '<a class="chip' . ($scOver > 0 ? ' chip-warn' : '') . '" href="/?schedule=overdue&status=active">Просрочено <b>' . $scOver . '</b></a>';
    $chipsHtml .= '<a class="chip" href="/?schedule=future&status=active">Будущие <b>' . $scFut . '</b></a>';
    $schedOpts = [
        'today' => 'Сегодня',
        'all' => 'Все',
        'overdue' => 'Просроченные',
        'future' => 'Будущие',
        'asap' => 'Без даты (asap)',
    ];
    $schedOptsHtml = '';
    foreach ($schedOpts as $v => $lab) {
        $schedOptsHtml .= '<option value="' . e($v) . '"' . ($v === $fSched ? ' selected' : '') . '>' . e($lab) . '</option>';
    }
    $statusOptsHtml = buildStatusOptions($statusOpts, $fStatus);
    $projectOptsHtml = $opt($projects, $fProject, 'Проект: все');
    $typeOptsHtml = $opt(cfg('types'), $fType, 'Тип: все');
    $agentOptsHtml = $opt($agents, $fAgent, 'Агент: все');

    $bulkPanel = <<<'BULK'
<form id="bulkForm" method="post" action="/bulk" class="bulkbar" hidden>
  <div class="bb-left">
    <span class="bb-count" id="bbCount">0</span> выбрано
    <button type="button" class="btn-ghost bb-clear" onclick="clearSel()">снять</button>
  </div>
  <div class="bb-right">
    <input type="text" name="comment" placeholder="комментарий к одобрению (необязательно)">
    <button type="submit" name="action" value="approve" class="btn-ok bb-btn">✓ Одобрить выбранные</button>
    <input type="text" name="rejection_reason" placeholder="причина отказа (для отклонения)">
    <button type="submit" name="action" value="reject" class="btn-no bb-btn" onclick="return bulkRejectCheck()">✗ Отклонить</button>
  </div>
</form>
BULK;


    $content = <<<HTML
<div class="toolbar">
  <div class="chips">{$chipsHtml}<a class="chip" href="/stats" title="Сводная статистика">📊 Статистика</a></div>
</div>
{$flash}
<form class="filters" method="get" action="/">
  <input type="search" name="q" placeholder="Поиск по заголовку, причине…" value="{$fQ}">
  <select name="status">{$statusOptsHtml}</select>
  <select name="project">{$projectOptsHtml}</select>
  <select name="type">{$typeOptsHtml}</select>
  <select name="agent_name">{$agentOptsHtml}</select>
  <select name="schedule">{$schedOptsHtml}</select>
  <input type="date" name="date_from" value="{$fDateFrom}" title="Создано с">
  <input type="date" name="date_to" value="{$fDateTo}" title="Создано по">
  <button type="submit">Фильтр</button>
  <a class="btn-ghost" href="/">Сброс</a>
</form>
<div class="tbl-scroll">
<table class="tbl">
  <thead><tr>
    <th class="cbcell"><input type="checkbox" id="selAll" title="Выделить все" onclick="toggleAll(this)"></th>
    <th>Статус</th><th>Тип</th><th>Запись</th><th>Проект</th><th>Агент</th><th>Создано</th><th>Выполнить</th><th></th>
    <th>tags</th><th>from</th><th>to</th><th>subject</th><th>body</th>
  </tr></thead>
  <tbody id="rows">{$rowsHtml}</tbody>
</table>
</div>
<div id="bodyModal" class="modal-back" hidden>
  <div class="modal-box" role="dialog" aria-modal="true">
    <div class="modal-head"><span>Тело письма</span><button type="button" class="modal-x" id="bodyModalClose" aria-label="Закрыть">×</button></div>
    <div class="modal-body" id="bodyModalText"></div>
  </div>
</div>
{$pager}
{$bulkPanel}
<!-- отдельная форма отклонения для быстрых кнопок -->
<form id="quickRejectForm" method="post" action="" hidden></form>
HTML;
    return layout('Очередь модерации', $content, true);
}

function buildStatusOptions(array $opts, string $cur): string
{
    $h = '';
    foreach ($opts as $v => $label) {
        $h .= '<option value="' . e((string)$v) . '"' . ((string)$v === $cur ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $h;
}

/** Ячейка «Выполнить»: плановое время + бейдж статуса расписания. */
function sched_cell(?string $scheduledUtc, string $status): string
{
    if ($scheduledUtc === null || $scheduledUtc === '') {
        return '<span class="sched sched-asap">asap</span>';
    }
    $local = dt_local_iso($scheduledUtc);
    [$dStart, $dEnd] = day_bounds_utc();
    $alive = in_array($status, ['pending', 'approved', 'sending', 'failed'], true);
    $cls = 'sched';
    $tag = '';
    if ($scheduledUtc < $dStart) {
        if ($alive) { $cls .= ' sched-over'; $tag = ' <span class="mtag mtag-over">просрочено</span>'; }
    } elseif ($scheduledUtc <= $dEnd) {
        $cls .= ' sched-today';
    } else {
        $cls .= ' sched-future';
    }
    $label = $local !== null ? substr($local, 0, 16) : $scheduledUtc;
    return '<span class="' . $cls . '">' . e($label) . '</span>' . $tag;
}

function status_badge(string $s): string
{
    // Выводим статус как есть из БД (без переименования), только цвет по классу.
    $cls = [
        'pending' => 'b-pending',
        'approved' => 'b-approved',
        'sending' => 'b-approved',
        'applied' => 'b-applied',
        'rejected' => 'b-rejected',
        'failed' => 'b-failed',
        'expired' => 'b-failed',
        'sent' => 'b-sent',
    ];
    $c = $cls[$s] ?? 'b-pending';
    return '<span class="badge ' . $c . '">' . e($s) . '</span>';
}

function ui_item(string $id): string
{
    $r = fetch_item($id);
    $payload = json_decode((string)$r['payload'], true) ?: [];
    $events = db()->prepare('SELECT * FROM moderation_events WHERE item_id=? ORDER BY id');
    $events->execute([$id]);
    $evs = $events->fetchAll();

    $tl = $r['type'];
    $rowTags = array_values(array_filter(
        [$r['tag1'] ?? null, $r['tag2'] ?? null, $r['tag3'] ?? null],
        static fn($x): bool => $x !== null && $x !== ''
    ));
    $rendered = render_payload($r['type'], $payload, $rowTags);
    $bodyPayloadJson = e(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

    $evHtml = '';
    foreach ($evs as $ev) {
        $evHtml .= '<li><span class="muted small">' . e($ev['created_at']) . '</span> · <b>' . e($ev['actor']) . '</b> — ' . e($ev['action'])
            . ($ev['comment'] !== null && $ev['comment'] !== '' ? '<div class="cmt">' . e($ev['comment']) . '</div>' : '') . '</li>';
    }

    $actions = '';
    if ($r['status'] === 'pending') {
        $actions = <<<HTML
<form method="post" action="/item/{$id}/approve" class="act act-ok">
  <input type="text" name="comment" placeholder="Комментарий (необязательно)">
  <button class="btn-ok" type="submit">✓ Одобрить</button>
</form>
<form method="post" action="/item/{$id}/reject" class="act act-no" onsubmit="return confirm('Отклонить запись?')">
  <textarea name="rejection_reason" placeholder="Причина отказа (обязательна, агент её получит)" required></textarea>
  <button class="btn-no" type="submit">✗ Отклонить</button>
</form>
HTML;
    } elseif ($r['status'] === 'rejected') {
        $actions = '<div class="notice notice-no">Отклонено: ' . e((string)$r['rejection_reason']) . '</div>';
    } elseif (in_array($r['status'], ['approved','sending','applied'], true)) {
        if ($r['status'] === 'applied') {
            $info = 'Применено: ' . e((string)$r['applied_at']);
        } elseif ($r['status'] === 'sending') {
            $info = 'В работе (sending): взято воркером ' . e((string)$r['claimed_at']) . '. Если висит долго — что-то пошло не так.';
        } else {
            $info = 'Одобрено: ' . e((string)$r['reviewed_at']) . ' · ждёт devops-воркер';
        }
        $actions = '<div class="notice notice-ok">' . $info . '</div>';
        if ($r['apply_error']) { $actions .= '<div class="notice notice-warn">Последняя ошибка: ' . e((string)$r['apply_error']) . '</div>'; }
        if ($r['status'] === 'approved') {
            // Для НЕ-email — ручная пометка результата (например, отправил телегу руками).
            if ($r['type'] !== 'email') {
                $actions .= '<form method="post" action="/item/' . e($id) . '/mark" class="act act-ok" onsubmit="return confirm(\'Отметить как отправленное?\')">'
                    . '<input type="hidden" name="outcome" value="applied">'
                    . '<button class="btn-ok" type="submit">✓ Отправлено (вручную)</button></form>'
                    . '<form method="post" action="/item/' . e($id) . '/mark" class="act act-no" onsubmit="return confirm(\'Отметить как не отправленное?\')">'
                    . '<input type="hidden" name="outcome" value="failed">'
                    . '<textarea name="comment" placeholder="Что не вышло (например: нет такого пользователя)" required></textarea>'
                    . '<button class="btn-no" type="submit">✗ Не вышло</button></form>';
            }
            $actions .= '<form method="post" action="/item/' . e($id) . '/revoke" class="act" onsubmit="return confirm(\'Отозвать одобрение и вернуть на модерацию?\')">'
                . '<button class="btn-rev" type="submit">↺ Отозвать одобрение</button></form>';
        }
    } elseif ($r['status'] === 'failed') {
        $actions = '<div class="notice notice-warn">Не удалось применить: ' . e((string)$r['apply_error']) . '</div>';
    }

    $badge = status_badge($r['status']);
    $project = e($r['project']);
    $ag = e($r['agent_name']);
    $ikey = e($r['idempotency_key']);
    $cr = e($r['created_at']);
    $att = (string)(int)$r['apply_attempts'];
    $ititle = e($r['title']);
    $ireason = nl2br(e($r['reason']));

    $schedRow = sched_cell($r['scheduled_at'] ?? null, $r['status']);

    $meta = <<<HTML
<table class="kv meta">
<tr><th>Статус</th><td>{$badge}</td></tr>
<tr><th>Тип</th><td>{$tl}</td></tr>
<tr><th>Проект</th><td><b>{$project}</b></td></tr>
<tr><th>Агент</th><td>{$ag}</td></tr>
<tr><th>ID</th><td><code>{$id}</code> · key: <code>{$ikey}</code></td></tr>
<tr><th>Создано</th><td>{$cr}</td></tr>
<tr><th>Выполнить</th><td>{$schedRow}</td></tr>
<tr><th>Попыток применения</th><td>{$att}</td></tr>
</table>
HTML;

    $content = <<<HTML
<p><a href="/">← К очереди</a> · <a href="/item/{$id}/edit">✎ Редактировать</a></p>
<h1>{$ititle}</h1>
<p class="reason"><b>Зачем:</b> {$ireason}</p>
<div class="grid">
  <div class="col-main">
    <h3>Содержимое</h3>
    {$rendered}
    <details class="mt"><summary>Payload JSON</summary><pre class="code"><code>{$bodyPayloadJson}</code></pre></details>
  </div>
  <div class="col-side">
    <h3>Метаданные</h3>
    {$meta}
    <div class="actions-wrap">{$actions}</div>
    <h3>История</h3>
    <ul class="events">{$evHtml}</ul>
  </div>
</div>
HTML;
    return layout($r['title'], $content, true);
}

function ui_edit(string $id): string
{
    $r = fetch_item($id);
    $payload = json_decode((string)$r['payload'], true);
    $payloadJson = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

    $f = static function (string $name, string $label, string $val, string $type = 'text', int $rows = 0): string {
        $esc = e($val);
        if ($rows > 0) {
            return '<label class="ef"><span>' . e($label) . '</span><textarea name="' . e($name) . '" rows="' . $rows . '">' . $esc . '</textarea></label>';
        }
        return '<label class="ef"><span>' . e($label) . '</span><input type="' . e($type) . '" name="' . e($name) . '" value="' . $esc . '"></label>';
    };

    $statusOpts = '';
    foreach (cfg('statuses') as $st) {
        $sel = $st === $r['status'] ? ' selected' : '';
        $statusOpts .= '<option value="' . e($st) . '"' . $sel . '>' . e($st) . '</option>';
    }
    $typeOpts = '';
    foreach (cfg('types') as $t) {
        $sel = $t === $r['type'] ? ' selected' : '';
        $typeOpts .= '<option value="' . e($t) . '"' . $sel . '>' . e($t) . '</option>';
    }

    $form = ''
        . '<form method="post" action="/item/' . e($id) . '/update" class="editform">'
        . '<div class="egrid">'
        . '<label class="ef"><span>type</span><select name="type">' . $typeOpts . '</select></label>'
        . $f('project', 'project', (string)$r['project'])
        . $f('agent_name', 'agent_name', (string)$r['agent_name'])
        . $f('idempotency_key', 'idempotency_key', (string)$r['idempotency_key'])
        . $f('title', 'title', (string)$r['title'])
        . '<label class="ef"><span>status</span><select name="status">' . $statusOpts . '</select></label>'
        . $f('scheduled_at', 'scheduled_at (UTC, пусто = asap)', (string)($r['scheduled_at'] ?? ''), 'text')
        . $f('reviewed_by', 'reviewed_by', (string)($r['reviewed_by'] ?? ''))
        . $f('tag1', 'tag1', (string)($r['tag1'] ?? ''))
        . $f('tag2', 'tag2', (string)($r['tag2'] ?? ''))
        . $f('tag3', 'tag3', (string)($r['tag3'] ?? ''))
        . $f('apply_error', 'apply_error', (string)($r['apply_error'] ?? ''))
        . $f('apply_attempts', 'apply_attempts', (string)(int)$r['apply_attempts'], 'number')
        . '</div>'
        . '<label class="ef"><span>reason</span><textarea name="reason" rows="3">' . e((string)$r['reason']) . '</textarea></label>'
        . '<label class="ef"><span>payload (JSON)</span><textarea name="payload" rows="14" class="mono">' . e($payloadJson) . '</textarea></label>'
        . '<div class="eact"><button type="submit" class="btn-ok">💾 Сохранить</button>'
        . '<a class="btn-ghost" href="/item/' . e($id) . '">Отмена</a></div>'
        . '</form>';

    $content = '<p><a href="/item/' . e($id) . '">← К карточке</a></p><h1>Редактирование записи</h1>'
        . '<p class="muted small">Прямое редактирование полей БД (как в phpMyAdmin). Без лишней валидации.</p>'
        . $form;
    return layout('Редактирование', $content, true);
}

function ui_update(string $id, array $post): void
{
    fetch_item($id); // 404 если нет

    $payloadRaw = (string)($post['payload'] ?? '');
    $payload = json_decode($payloadRaw, true);
    if (!is_array($payload)) {
        flash('payload: невалидный JSON — не сохранено');
        header("Location: /item/$id/edit"); exit;
    }
    $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $sched = trim((string)($post['scheduled_at'] ?? ''));
    $schedVal = $sched !== '' ? $sched : null;
    $reviewedBy = trim((string)($post['reviewed_by'] ?? ''));

    $sql = "UPDATE moderation_queue SET
        type=?, project=?, agent_name=?, idempotency_key=?, title=?, reason=?,
        status=?, scheduled_at=?, reviewed_by=?, tag1=?, tag2=?, tag3=?,
        apply_error=?, apply_attempts=?, payload=?
        WHERE id=?";
    db()->prepare($sql)->execute([
        trim((string)($post['type'] ?? 'other')),
        trim((string)($post['project'] ?? '')),
        trim((string)($post['agent_name'] ?? '')),
        trim((string)($post['idempotency_key'] ?? '')),
        (string)($post['title'] ?? ''),
        (string)($post['reason'] ?? ''),
        trim((string)($post['status'] ?? 'pending')),
        $schedVal,
        $reviewedBy !== '' ? $reviewedBy : null,
        trim((string)($post['tag1'] ?? '')) !== '' ? trim((string)$post['tag1']) : null,
        trim((string)($post['tag2'] ?? '')) !== '' ? trim((string)$post['tag2']) : null,
        trim((string)($post['tag3'] ?? '')) !== '' ? trim((string)$post['tag3']) : null,
        trim((string)($post['apply_error'] ?? '')) !== '' ? trim((string)$post['apply_error']) : null,
        (int)($post['apply_attempts'] ?? 0),
        $payloadJson,
        $id,
    ]);
    log_event($id, 'moder-ui', 'edited', 'правка карточки вручную');
    flash('Сохранено');
    header("Location: /item/$id"); exit;
}

function ui_stats(): string
{
    $pdo = db();

    // Диапазон: по умолчанию последние 30 дней
    $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
    $since = (new DateTimeImmutable("-{$days} days"))->format('Y-m-d 00:00:00');

    // Общие цифры по статусам
    $byStatus = [];
    foreach ($pdo->query("SELECT status, COUNT(*) c FROM moderation_queue GROUP BY status")->fetchAll() as $r) {
        $byStatus[$r['status']] = (int)$r['c'];
    }

    // По дням: отправлено / одобрено / отклонено
    $daily = $pdo->prepare("
        SELECT DATE(applied_at) AS d,
               SUM(status='applied') AS sent,
               SUM(status='failed')  AS failed,
               COUNT(*)              AS touched
          FROM moderation_queue
         WHERE applied_at >= ?
         GROUP BY DATE(applied_at)
         ORDER BY d DESC
    ");
    $daily->execute([$since]);
    $byDay = $daily->fetchAll();

    // Одобрения/отказы по дням
    $rev = $pdo->prepare("
        SELECT DATE(reviewed_at) AS d,
               SUM(status IN ('approved','applied','failed')) AS approved,
               SUM(status='rejected')                          AS rejected
          FROM moderation_queue
         WHERE reviewed_at >= ?
         GROUP BY DATE(reviewed_at)
         ORDER BY d DESC
    ");
    $rev->execute([$since]);
    $byReview = [];
    foreach ($rev->fetchAll() as $r) { $byReview[$r['d']] = $r; }

    // По проектам (за период)
    $proj = $pdo->prepare("
        SELECT COALESCE(project,'?') p,
               COUNT(*) n,
               SUM(status='applied') applied,
               SUM(status='failed')  failed,
               SUM(status='rejected') rejected,
               SUM(status='pending') pending
          FROM moderation_queue
         WHERE created_at >= ?
         GROUP BY p
         ORDER BY applied DESC, n DESC
    ");
    $proj->execute([$since]);
    $byProject = $proj->fetchAll();

    // По отправителям (from) за период, только applied
    $fromS = $pdo->prepare("
        SELECT COALESCE(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.from')),'—') f,
               COUNT(*) n
          FROM moderation_queue
         WHERE status='applied' AND applied_at >= ?
         GROUP BY f
         ORDER BY n DESC
    ");
    $fromS->execute([$since]);
    $byFrom = $fromS->fetchAll();

    // По типам за период
    $types = $pdo->prepare("
        SELECT type, COUNT(*) n,
               SUM(status='applied') applied
          FROM moderation_queue
         WHERE created_at >= ?
         GROUP BY type
         ORDER BY applied DESC
    ");
    $types->execute([$since]);
    $byType = $types->fetchAll();

    // --- Агенты (за период) ---
    $agq = $pdo->prepare("
        SELECT agent_name a, COUNT(*) n,
               SUM(status='applied') applied,
               SUM(status='rejected') rejected,
               SUM(status='pending') pending,
               SUM(status='failed') failed
          FROM moderation_queue WHERE created_at >= ?
         GROUP BY a ORDER BY n DESC
    ");
    $agq->execute([$since]);
    $byAgent = $agq->fetchAll();

    // --- Модераторы (за период) ---
    $rvq = $pdo->prepare("
        SELECT COALESCE(reviewed_by,'—') r, COUNT(*) n,
               SUM(status IN ('approved','applied','failed')) approved,
               SUM(status='rejected') rejected
          FROM moderation_queue WHERE reviewed_at >= ?
         GROUP BY r ORDER BY n DESC
    ");
    $rvq->execute([$since]);
    $byReviewer = $rvq->fetchAll();

    // --- Теги (за период): первый namespace каждого тега ---
    $tagq = $pdo->prepare("
        SELECT SUBSTRING_INDEX(t.tag, ':', 1) ns, COUNT(*) n, COUNT(DISTINCT t.id) docs
          FROM (
            SELECT id, tag1 AS tag FROM moderation_queue WHERE tag1 IS NOT NULL
            UNION ALL SELECT id, tag2 FROM moderation_queue WHERE tag2 IS NOT NULL
            UNION ALL SELECT id, tag3 FROM moderation_queue WHERE tag3 IS NOT NULL
          ) t
          JOIN moderation_queue q ON q.id = t.id
         WHERE q.created_at >= ?
         GROUP BY ns ORDER BY docs DESC
    ");
    $tagq->execute([$since]);
    $byTag = $tagq->fetchAll();

    // --- По месяцам (всё время) ---
    $monq = $pdo->query("
        SELECT DATE_FORMAT(created_at,'%Y-%m') m, COUNT(*) created,
               SUM(status='applied') applied
          FROM moderation_queue GROUP BY m ORDER BY m DESC LIMIT 12
    ");
    $byMonth = $monq->fetchAll();
    if ($byMonth !== []) { $byMonth = array_reverse($byMonth); }

    // Последние ошибки
    $errs = $pdo->query("
        SELECT id, title, apply_error, updated_at
          FROM moderation_queue
         WHERE apply_error IS NOT NULL AND apply_error <> ''
         ORDER BY updated_at DESC LIMIT 10
    ")->fetchAll();

    // --- разметка ---
    $e = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $statusRow = '';
    foreach (['pending','approved','applied','rejected','failed','sent'] as $st) {
        $statusRow .= '<tr><td>' . status_badge($st) . '</td><td><b>' . (int)($byStatus[$st] ?? 0) . '</b></td></tr>';
    }
    $statusRow .= '<tr><td class="muted">всего</td><td><b>' . array_sum($byStatus) . '</b></td></tr>';

    $dayRow = '';
    foreach ($byDay as $r) {
        $rv = $byReview[$r['d']] ?? ['approved' => 0, 'rejected' => 0];
        // пропускаем пустые дни (бывает у исторических sent-записей с applied_at)
        if ((int)$r['sent'] === 0 && (int)($r['failed'] ?? 0) === 0
            && (int)$rv['approved'] === 0 && (int)$rv['rejected'] === 0) {
            continue;
        }
        $dayRow .= '<tr>'
            . '<td class="nowrap">' . $e($r['d']) . '</td>'
            . '<td><b class="ok">' . (int)$r['sent'] . '</b></td>'
            . '<td>' . (int)($r['failed'] ?? 0) . '</td>'
            . '<td>' . (int)$rv['approved'] . '</td>'
            . '<td>' . (int)$rv['rejected'] . '</td>'
            . '</tr>';
    }
    if ($dayRow === '') {
        $dayRow = '<tr><td colspan="5" class="muted" style="text-align:center;padding:20px">Нет данных за период</td></tr>';
    }

    $projRow = '';
    foreach ($byProject as $r) {
        $projRow .= '<tr><td><b>' . $e($r['p']) . '</b></td>'
            . '<td>' . (int)$r['n'] . '</td>'
            . '<td><b class="ok">' . (int)$r['applied'] . '</b></td>'
            . '<td>' . (int)$r['failed'] . '</td>'
            . '<td>' . (int)$r['rejected'] . '</td>'
            . '<td>' . (int)$r['pending'] . '</td></tr>';
    }

    $fromRow = '';
    foreach ($byFrom as $r) {
        $fromRow .= '<tr><td><code>' . $e($r['f']) . '</code></td><td><b>' . (int)$r['n'] . '</b></td></tr>';
    }
    if ($fromRow === '') {
        $fromRow = '<tr><td colspan="2" class="muted">Нет отправок</td></tr>';
    }

    $typeRow = '';
    foreach ($byType as $r) {
        $tl = cfg('type_labels')[$r['type']] ?? $r['type'];
        $typeRow .= '<tr><td>' . $e($tl) . '</td><td>' . (int)$r['n'] . '</td><td><b>' . (int)$r['applied'] . '</b></td></tr>';
    }

    $errRow = '';
    foreach ($errs as $r) {
        $errRow .= '<tr><td class="nowrap small muted">' . $e($r['updated_at']) . '</td>'
            . '<td><a href="/item/' . $e($r['id']) . '">' . $e(mb_substr($r['title'], 0, 50)) . '</a></td>'
            . '<td class="small" style="color:#fde68a">' . $e(mb_substr((string)$r['apply_error'], 0, 120)) . '</td></tr>';
    }
    if ($errRow === '') {
        $errRow = '<tr><td colspan="3" class="muted" style="text-align:center;padding:16px">Ошибок нет</td></tr>';
    }

    $daysOpts = '';
    foreach ([7, 14, 30, 90, 365] as $d) {
        $daysOpts .= '<option value="' . $d . '"' . ($d === $days ? ' selected' : '') . '>' . $d . ' дней</option>';
    }

    $agentRow = '';
    foreach ($byAgent as $r) {
        $agentRow .= '<tr><td><code>' . $e($r['a']) . '</code></td>'
            . '<td>' . (int)$r['n'] . '</td>'
            . '<td><b class="ok">' . (int)$r['applied'] . '</b></td>'
            . '<td>' . (int)$r['pending'] . '</td>'
            . '<td>' . (int)$r['rejected'] . '</td>'
            . '<td>' . (int)$r['failed'] . '</td></tr>';
    }
    if ($agentRow === '') { $agentRow = '<tr><td colspan="6" class="muted" style="text-align:center;padding:16px">Нет данных</td></tr>'; }

    $revRow = '';
    foreach ($byReviewer as $r) {
        $revRow .= '<tr><td><b>' . $e($r['r']) . '</b></td>'
            . '<td>' . (int)$r['n'] . '</td>'
            . '<td><b class="ok">' . (int)$r['approved'] . '</b></td>'
            . '<td>' . (int)$r['rejected'] . '</td></tr>';
    }
    if ($revRow === '') { $revRow = '<tr><td colspan="4" class="muted" style="text-align:center;padding:16px">Нет данных</td></tr>'; }

    $tagRow = '';
    foreach ($byTag as $r) {
        $tagRow .= '<tr><td><span class="tagchip">' . $e($r['ns']) . '</span></td>'
            . '<td>' . (int)$r['docs'] . '</td>'
            . '<td class="muted small">' . (int)$r['n'] . ' меток</td></tr>';
    }
    if ($tagRow === '') { $tagRow = '<tr><td colspan="3" class="muted" style="text-align:center;padding:16px">Нет тегов</td></tr>'; }

    $monthRow = '';
    foreach ($byMonth as $r) {
        $monthRow .= '<tr><td class="nowrap">' . $e($r['m']) . '</td>'
            . '<td>' . (int)$r['created'] . '</td>'
            . '<td><b class="ok">' . (int)$r['applied'] . '</b></td></tr>';
    }
    if ($monthRow === '') { $monthRow = '<tr><td colspan="3" class="muted">Нет данных</td></tr>'; }

    $content = <<<HTML
<div class="toolbar">
  <div class="chips">
    <a class="chip" href="/">← к очереди</a>
    <span class="chip">за последние <b>{$days}</b> дн.</span>
  </div>
  <span style="flex:1"></span>
  <form class="filters" method="get" action="/stats">
    <select name="days" onchange="this.form.submit()">{$daysOpts}</select>
    <noscript><button type="submit">Показать</button></noscript>
  </form>
</div>

<div class="grid" style="grid-template-columns:1fr 1fr">
  <div class="col-main">
    <h3>По дням (отправлено)</h3>
    <table class="tbl">
      <thead><tr><th>День</th><th>Отправлено</th><th>Ошибки</th><th>Одобрено</th><th>Отклонено</th></tr></thead>
      <tbody>{$dayRow}</tbody>
    </table>
  </div>
  <div class="col-side">
    <h3>Статусы (всё время)</h3>
    <table class="tbl"><tbody>{$statusRow}</tbody></table>
    <h3 style="margin-top:18px">Отправители (за период)</h3>
    <table class="tbl"><thead><tr><th>From</th><th>Отправлено</th></tr></thead><tbody>{$fromRow}</tbody></table>
    <h3 style="margin-top:18px">По типам</h3>
    <table class="tbl"><thead><tr><th>Тип</th><th>Всего</th><th>Отправлено</th></tr></thead><tbody>{$typeRow}</tbody></table>
  </div>
</div>

<h3 style="margin-top:22px">По проектам</h3>
<table class="tbl">
  <thead><tr><th>Проект</th><th>Всего</th><th>Отправлено</th><th>Ошибки</th><th>Отклонено</th><th>На модерации</th></tr></thead>
  <tbody>{$projRow}</tbody>
</table>

<div class="grid" style="grid-template-columns:1fr 1fr;margin-top:22px">
  <div class="col-main">
    <h3 style="margin-top:0">По агентам (за период)</h3>
    <table class="tbl">
      <thead><tr><th>Агент</th><th>Всего</th><th>Отправлено</th><th>Ждёт</th><th>Отклонено</th><th>Ошибки</th></tr></thead>
      <tbody>{$agentRow}</tbody>
    </table>
  </div>
  <div class="col-side">
    <h3 style="margin-top:0">Модераторы (за период)</h3>
    <table class="tbl">
      <thead><tr><th>Кто</th><th>Решений</th><th>Одобрил</th><th>Отклонил</th></tr></thead>
      <tbody>{$revRow}</tbody>
    </table>
    <h3 style="margin-top:16px">Теги по namespace (за период)</h3>
    <table class="tbl">
      <thead><tr><th>Namespace</th><th>Записей</th><th></th></tr></thead>
      <tbody>{$tagRow}</tbody>
    </table>
  </div>
</div>

<h3 style="margin-top:22px">Динамика по месяцам (всё время)</h3>
<table class="tbl">
  <thead><tr><th>Месяц</th><th>Создано</th><th>Отправлено</th></tr></thead>
  <tbody>{$monthRow}</tbody>
</table>

<h3 style="margin-top:22px">Последние ошибки применения</h3>
<table class="tbl">
  <thead><tr><th>Когда</th><th>Запись</th><th>Ошибка</th></tr></thead>
  <tbody>{$errRow}</tbody>
</table>
HTML;

    return layout('Статистика', $content, true);
}

function layout(string $title, string $content, bool $wide = false): string
{
    $w = $wide ? 'wide' : '';
    $title = e($title);           // ВАЖНО: заголовок может содержать пользовательский текст
    return <<<HTML
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title} — moder</title>
<script>try{if(localStorage.getItem('moder-theme')==='light'){document.documentElement.setAttribute('data-theme','light');}}catch(e){}</script>
<style>
:root{--bg:#0f1115;--card:#171a21;--br:#262b36;--txt:#e6e6e6;--mut:#8b94a3;--acc:#7dd3fc;--ok:#4ade80;--no:#f87171;--wr:#fbbf24}
[data-theme="light"]{--bg:#f4f6fa;--card:#ffffff;--br:#d7dde7;--txt:#1b2130;--mut:#5b6472;--acc:#0369a1;--ok:#15803d;--no:#b91c1c;--wr:#b45309}
[data-theme="light"] body{background:var(--bg);color:var(--txt)}
[data-theme="light"] .tbl tr.row:hover{background:#eef2f8}
[data-theme="light"] .filters input,[data-theme="light"] .filters select,[data-theme="light"] .act input,[data-theme="light"] .act textarea,[data-theme="light"] .bb-right input[type=text]{background:#fff;color:var(--txt);border-color:var(--br)}
[data-theme="light"] code{background:#e9edf3;color:#1b2130}
[data-theme="light"] pre.code,[data-theme="light"] pre.diff,[data-theme="light"] pre.mail-text{background:#f7f9fc;color:#1b2130;border-color:var(--br)}
[data-theme="light"] .tag{background:#e0ecfb;color:#1d4ed8}
[data-theme="light"] .tagchip{background:#e9edf3;color:#334155}
[data-theme="light"] .btn-ghost{background:#e5eaf1;color:var(--txt)}
[data-theme="light"] .editform{margin-top:10px}
.egrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:10px}
.ef{display:flex;flex-direction:column;gap:4px;margin-bottom:10px;font-size:13px;color:var(--mut)}
.ef span{font-weight:600}
.ef input,.ef select,.ef textarea{background:#12151c;border:1px solid var(--br);color:var(--txt);border-radius:8px;padding:8px 10px;font:inherit;width:100%}
.ef textarea.mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
[data-theme="light"] .ef input,[data-theme="light"] .ef select,[data-theme="light"] .ef textarea{background:#fff;color:var(--txt)}
.eact{display:flex;gap:10px;align-items:center;margin-top:6px}
.modal-body{color:#1b2130}
[data-theme="light"] .chip{background:#fff;color:var(--mut)}
[data-theme="light"] .chip b{color:var(--txt)}
[data-theme="light"] .modal-x:hover{background:#e5eaf1}
*{box-sizing:border-box}
body{font:15px/1.55 system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:var(--bg);color:var(--txt);margin:0;padding:24px}
a{color:var(--acc);text-decoration:none}a:hover{text-decoration:underline}
.container{max-width:1200px;margin:0 auto}
.container.wide{max-width:1400px}
h1,h2,h3,h4{margin:.4em 0 .6em}
.muted{color:var(--mut)}.small{font-size:13px}.nowrap{white-space:nowrap}
code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
code{background:#232833;padding:2px 6px;border-radius:5px;font-size:13px}
pre.code,pre.diff,pre.mail-text{background:#0d1016;border:1px solid var(--br);border-radius:10px;padding:14px;overflow:auto;font-size:13px;line-height:1.5;white-space:pre-wrap;word-break:break-word}
.toolbar{margin-bottom:14px}.chips{display:flex;gap:8px;flex-wrap:wrap}
.chip{background:var(--card);border:1px solid var(--br);border-radius:999px;padding:4px 12px;font-size:13px;color:var(--mut)}
.chip b{color:var(--txt)}
.flash{background:#143524;border:1px solid #2b6b47;color:#a7f3c9;padding:10px 14px;border-radius:10px;margin-bottom:14px}
.filters{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;align-items:center}
.filters input,.filters select{background:#12151c;border:1px solid var(--br);color:var(--txt);border-radius:9px;padding:9px 12px;font:inherit}
.filters input[type=search]{min-width:260px;flex:1}
button,.btn-ghost{background:#2563eb;border:none;color:#fff;border-radius:9px;padding:9px 16px;font:inherit;cursor:pointer}
button:hover{filter:brightness(1.1)}
.btn-ghost{background:#232833;color:var(--txt);display:inline-flex;align-items:center}
.tbl{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--br);border-radius:12px;overflow:hidden}
.tbl th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--mut);padding:12px 14px;border-bottom:1px solid var(--br);font-weight:600}
.tbl td{padding:12px 14px;border-bottom:1px solid #1e232d;vertical-align:top}
.tbl tr.row{cursor:pointer}.tbl tr.row:hover{background:#1b2029}
.tbl tr:last-child td{border-bottom:none}
.ttl{font-weight:600;margin-bottom:2px}
.tag{background:#1d2733;color:#9ecbff;border-radius:6px;padding:2px 8px;font-size:12px;white-space:nowrap}
.badge{padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;white-space:nowrap}
.b-pending{background:#3a2f0e;color:#fbbf24}.b-approved{background:#0e2b3a;color:#7dd3fc}
.b-applied{background:#12341f;color:#4ade80}.b-sent{background:#1e2430;color:#94a3b8}
.b-rejected{background:#3a1414;color:#f87171}.b-failed{background:#3a2414;color:#fb923c}
.pager{margin-top:14px;color:var(--mut);display:flex;gap:14px;justify-content:center}
.reason{background:var(--card);border:1px solid var(--br);border-left:3px solid var(--acc);border-radius:0 10px 10px 0;padding:12px 16px}
.grid{display:grid;grid-template-columns:1fr 360px;gap:20px;align-items:start}
@media(max-width:1000px){.grid{grid-template-columns:1fr}}
.col-main,.col-side{background:var(--card);border:1px solid var(--br);border-radius:12px;padding:18px 20px}
.col-side h3:first-child{margin-top:0}
.kv{width:100%;border-collapse:collapse}.kv th{text-align:left;color:var(--mut);font-weight:500;width:150px;padding:6px 0;vertical-align:top;font-size:13px}
.kv td{padding:6px 0;vertical-align:top;font-size:14px;word-break:break-word}
.meta th,.meta td{font-size:13px}
.act{display:flex;flex-direction:column;gap:8px;margin-bottom:12px}
.act input,.act textarea{background:#12151c;border:1px solid var(--br);color:var(--txt);border-radius:9px;padding:9px 12px;font:inherit;width:100%}
.act textarea{min-height:90px;resize:vertical}
.btn-ok{background:#16a34a}.btn-no{background:#dc2626}.btn-rev{background:#b45309;width:100%}
.notice{padding:10px 14px;border-radius:10px;font-size:14px;margin-bottom:10px}
.notice-ok{background:#12341f;border:1px solid #255b39;color:#a7f3c9}
.notice-no{background:#3a1414;border:1px solid #6b2b2b;color:#fecaca}
.notice-warn{background:#3a2f0e;border:1px solid #6b5a2b;color:#fde68a}
.events{list-style:none;padding:0;margin:0;font-size:13px}
.events li{padding:6px 0;border-bottom:1px solid #1e232d}
.cmt{color:var(--mut);font-size:13px;margin-top:2px;white-space:pre-wrap}
.block{margin:0 0 10px}
.email-body{margin-top:10px}
.mail-preview{width:100%;height:420px;border:1px solid var(--br);border-radius:10px;background:#fff}
.site-preview{width:100%;height:420px;border:1px solid var(--br);border-radius:10px;background:#fff}
.mail-text{white-space:pre-wrap;margin:0}
.files{margin:6px 0 0;padding-left:20px}
.art-title{margin:.2em 0 .5em}
.cover{max-width:100%;border-radius:10px;margin:8px 0}
.excerpt{color:var(--mut);font-style:italic}
.md h1,.md h2,.md h3{margin-top:1em}
.md p{margin:.5em 0}
.md blockquote{border-left:3px solid var(--br);margin:.5em 0;padding-left:12px;color:var(--mut)}
.md ul,.md ol{padding-left:22px}
.site_change .diff .d-add{color:#4ade80;background:#0e2b1a;display:block}
.site_change .diff .d-del{color:#f87171;background:#2b0e0e;display:block}
.site_change .diff .d-hunk{color:#7dd3fc;display:block}
.site_change .diff .d-meta{color:#8b94a3;display:block}
.ad-card{border:1px solid var(--br);border-radius:10px;padding:14px;background:#12151c;margin:10px 0}
.ad-h{font-weight:700;font-size:17px}.ad-d{color:#cfd6e0;margin:4px 0}.ad-cta{display:inline-block;background:#2563eb;color:#fff;padding:6px 14px;border-radius:8px;margin-top:8px}
.ad-url{color:var(--ok);margin-top:6px;font-size:13px}
.creatives{display:flex;gap:10px;flex-wrap:wrap;margin-top:10px}
.creative{max-width:300px;max-height:250px;border-radius:8px;border:1px solid var(--br)}
.mt{margin-top:12px}

/* --- список: чекбоксы, быстрые действия, bulk, hover --- */
.cbcell{width:36px;text-align:center}
.ttl{font-weight:600;margin-bottom:2px}
.row-pending:hover{background:#1b2029}
.qcell{width:88px;white-space:nowrap;text-align:right}
.quick{display:inline-flex;gap:6px}
.qbtn{border:none;border-radius:7px;width:30px;height:30px;font-size:15px;cursor:pointer;color:#fff;line-height:1}
.q-ok{background:#16a34a}.q-no{background:#dc2626}.q-rev{background:#b45309}
.qbtn:hover{filter:brightness(1.15)}
/* bulk bar */
.bulkbar{position:sticky;bottom:0;z-index:30;display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;
  background:#171a21;border:1px solid var(--br);border-radius:12px;padding:12px 16px;margin-top:16px;box-shadow:0 -4px 20px rgba(0,0,0,.35)}
.bulkbar[hidden]{display:none}
.bb-left{color:var(--mut);font-size:14px;display:flex;align-items:center;gap:10px}
.bb-count{display:inline-block;min-width:26px;text-align:center;background:#2563eb;color:#fff;border-radius:999px;padding:1px 8px;font-weight:700}
.bb-right{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.bb-right input[type=text]{background:#12151c;border:1px solid var(--br);color:var(--txt);border-radius:9px;padding:8px 12px;font:inherit;min-width:200px}
.bb-btn{white-space:nowrap}
.bb-clear{padding:5px 10px;font-size:13px}
.chip{transition:border-color .15s}.chip:hover{border-color:#3b82f6;text-decoration:none}


.sched{font-size:12px;padding:2px 8px;border-radius:6px;white-space:nowrap}
.sched-asap{background:#1d2733;color:#9ecbff}
.sched-today{background:#3a2f0e;color:#fbbf24}
.sched-future{background:#16203a;color:#93b4ff}
.sched-over{background:#3a1414;color:#f87171}
.mtag{font-size:11px;padding:1px 6px;border-radius:5px}
.mtag-over{background:#3a1414;color:#f87171;border:1px solid #6b2b2b}
.chip-warn{border-color:#6b2b2b;color:#fecaca}
.chip-warn b{color:#f87171}
.tpl{font-size:12px;background:#1e1b2e;border:1px solid #3b3560;color:#c4b5fd;padding:2px 8px;border-radius:6px;white-space:nowrap}
.seg{font-size:12px;color:#cfd6e0;background:#1b2130;border:1px solid var(--br);padding:2px 8px;border-radius:6px;white-space:nowrap}


.aud-line{margin-bottom:10px;font-size:14px}
.aud-k{color:var(--mut);font-size:12px;text-transform:uppercase;letter-spacing:.04em;margin-right:8px}
.aud-v{color:var(--txt);font-weight:600}


.tags-line{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px}
.tagchip{display:inline-block;font-size:12px;background:#1b2130;border:1px solid var(--br);color:#cfd6e0;
  padding:3px 9px;border-radius:999px;white-space:nowrap}


.tbl-scroll{overflow-x:auto;overflow-y:visible;-webkit-overflow-scrolling:touch;border:1px solid var(--br);border-radius:12px;max-width:100%}
/* Таблица расширяется по контенту, а не сжимается в ширину экрана */
.tbl-scroll .tbl{width:auto;min-width:100%;border:none;border-radius:0;border-collapse:separate;border-spacing:0}
.tbl-scroll th{white-space:nowrap}
.tbl-scroll td{white-space:nowrap;vertical-align:top}
/* Доп. колонки: не переносим, но и не даём раздуться бесконечно */
.extra-cell{font-size:12px;color:#cfd6e0}
/* каждое значение ограничено по ширине и обрезается с ellipsis */
.extra-cell>.clip{display:inline-block;max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:top}
.extra-cell>.clip.wide{max-width:420px}
/* теги — вертикальным списком, чтобы не растягивать таблицу */
.extra-cell .taglist{display:flex;flex-direction:column;gap:3px;max-width:340px}
.extra-cell .tagchip{display:inline-block;max-width:340px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}


/* body preview + modal */
.body-preview{cursor:zoom-in;border-bottom:1px dashed #3b4252}
.body-preview:hover{border-bottom-color:var(--acc);color:#9ecbff}
.modal-back{position:fixed;inset:0;background:rgba(0,0,0,.72);z-index:1000;display:flex;align-items:center;justify-content:center;padding:20px}
.modal-back[hidden]{display:none}
.modal-box{background:#12151c;border:1px solid #313846;border-radius:14px;max-width:760px;width:100%;max-height:85vh;display:flex;flex-direction:column;box-shadow:0 20px 60px rgba(0,0,0,.6)}
.modal-head{display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid var(--br);font-weight:600;font-size:14px}
.modal-x{background:none;border:none;color:var(--mut);font-size:20px;line-height:1;cursor:pointer;padding:4px 8px;border-radius:8px}
.modal-x:hover{background:#232833;color:var(--txt)}
.modal-body{padding:16px 18px;overflow:auto;white-space:pre-wrap;word-break:break-word;font-size:14px;line-height:1.6;color:#cfd6e0;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}

</style>
</head>
<body>
<div class="container {$w}">
  <header style="display:flex;align-items:center;gap:16px;margin-bottom:20px">
    <a href="/" style="font-weight:700;font-size:19px;color:var(--txt)">◆ moder</a>
    <span class="muted">очередь премодерации</span><span style="flex:1"></span>
    <button type="button" id="themeToggle" class="btn-ghost" title="Светлая/тёмная тема" style="padding:6px 10px;font-size:13px" onclick="toggleTheme()">◐ тема</button>
    <a href="/logout" class="muted" style="font-size:13px">выйти</a>
  </header>
  {$content}
</div>

<script>
function toggleTheme(){
  var r=document.documentElement;
  var light=r.getAttribute('data-theme')==='light';
  if(light){ r.removeAttribute('data-theme'); try{localStorage.setItem('moder-theme','dark');}catch(e){} }
  else { r.setAttribute('data-theme','light'); try{localStorage.setItem('moder-theme','light');}catch(e){} }
}
function toggleAll(cb){
  document.querySelectorAll('#rows input.rowcb').forEach(function(x){ x.checked = cb.checked; });
  updateBulk();
}
function clearSel(){
  document.querySelectorAll('#rows input.rowcb').forEach(function(x){ x.checked=false; });
  var a=document.getElementById('selAll'); if(a) a.checked=false;
  updateBulk();
}
function updateBulk(){
  var sel = document.querySelectorAll('#rows input.rowcb:checked');
  var bar = document.querySelector('.bulkbar');
  var cnt = document.getElementById('bbCount');
  if(bar){ bar.hidden = sel.length === 0; }
  if(cnt){ cnt.textContent = sel.length; }
}
function bulkRejectCheck(){
  var r = document.querySelector('.bulkbar input[name=rejection_reason]');
  if(r && r.value.trim() === ''){ alert('Для отклонения укажите причину'); r.focus(); return false; }
  return true;
}
// быстрый отказ из строки
function quickReject(id){
  var reason = prompt('Причина отказа (агент её получит):');
  if(reason === null) return;
  if(reason.trim() === ''){ alert('Причина обязательна'); return; }
  var f = document.getElementById('quickRejectForm');
  f.action = '/item/' + id + '/reject';
  var qs = location.search || '';
  f.innerHTML = '<input type="hidden" name="rejection_reason">'
    + '<input type="hidden" name="back" value="list">'
    + '<input type="hidden" name="back_qs">';
  f.querySelectorAll('input')[2].value = qs;
  f.querySelector('input').value = reason;
  f.submit();
}
document.addEventListener('change', function(ev){
  if(ev.target && ev.target.classList && ev.target.classList.contains('rowcb')){ updateBulk(); }
});

// body modal
(function(){
  var back = document.getElementById('bodyModal');
  if (!back) return;
  var txt = document.getElementById('bodyModalText');
  var closeBtn = document.getElementById('bodyModalClose');
  function close(){ back.hidden = true; txt.textContent = ''; }
  // ВАЖНО: capture=true — перехватываем ДО inline onclick на <tr>,
  // иначе браузер успевает перейти на карточку записи.
  document.addEventListener('click', function(ev){
    var el = ev.target.closest && ev.target.closest('.body-preview');
    if (el) {
      ev.preventDefault();
      ev.stopPropagation();
      ev.stopImmediatePropagation();
      txt.textContent = el.getAttribute('data-body') || '';
      back.hidden = false;
      return;
    }
    if (ev.target === back) { close(); }
  }, true);

  // клик по модалке не должен уходить дальше
  back.addEventListener('click', function(ev){
    if (ev.target === back) { close(); }
    ev.stopPropagation();
  });
  if (closeBtn) closeBtn.addEventListener('click', function(e){ e.stopPropagation(); close(); });
  document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && !back.hidden) close(); });
})();
</script>

</body>
</html>
HTML;
}
