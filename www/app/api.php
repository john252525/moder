<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/mailer_status.php';

function api_handle(string $method, string $path, array $query): never
{
    // Терпим хвостовой слэш: /api/queue/ == /api/queue
    if ($path !== '/' && str_ends_with($path, '/')) {
        $path = rtrim($path, '/');
    }
    if ($path === '/api') { $path = '/api/queue'; }  // частый случай

    // OPTIONS — подсказка, какие методы допустимы (для отладки агентами)
    if ($method === 'OPTIONS') {
        json_out(['methods' => ['GET', 'POST', 'DELETE'], 'hint' => 'Use Authorization: Bearer <token>']);
    }
    // --- POST /api/queue : агент создаёт запись (идемпотентно) ---
    if ($path === '/api/queue' && $method === 'POST') {
        require_role('agent', 'moder', 'devops');
        $d = json_body();
        $type = str_req($d, 'type', 32);
        if (!in_array($type, cfg('types'), true)) {
            throw new ApiError(422, 'validation', "Unknown type '{$type}'. Allowed: " . implode(', ', cfg('types')));
        }
        $idempotency = str_req($d, 'idempotency_key', 190);
        $project = str_req($d, 'project', 120);
        $agent = str_req($d, 'agent_name', 120);
        $title = str_opt($d, 'title', 500);
        $reason = str_opt($d, 'reason', 5000);

        $payload = $d['payload'] ?? null;
        if (!is_array($payload)) {
            throw new ApiError(422, 'validation', "Field 'payload' must be a JSON object");
        }
        // Теги — только в колонки tag1..tag3 (единый источник правды), из payload убираем.
        $payloadTags = (isset($payload['tags']) && is_array($payload['tags'])) ? $payload['tags'] : [];
        unset($payload['tags']);
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        // Плановое время: NULL = "как можно скорее". Принимаем ISO-8601 с зоной или без.
        $scheduledAt = null;
        if (array_key_exists('scheduled_at', $d) && $d['scheduled_at'] !== null && $d['scheduled_at'] !== '') {
            $raw = (string)$d['scheduled_at'];
            try {
                $dt = new DateTimeImmutable($raw);
            } catch (Throwable $e) {
                throw new ApiError(422, 'validation', "Field 'scheduled_at' must be a valid datetime (ISO-8601)");
            }
            // храним в UTC (в БД datetime без зоны)
            $scheduledAt = $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            // Проверка идемпотентности
            $st = $pdo->prepare('SELECT id, status FROM moderation_queue WHERE idempotency_key = ? FOR UPDATE');
            $st->execute([$idempotency]);
            $ex = $st->fetch();
            if ($ex) {
                $pdo->commit();
                log_event((string)$ex['id'], $agent, 'duplicate_submit', $idempotency);
                json_out(['id' => $ex['id'], 'status' => $ex['status'], 'deduplicated' => true], 200);
            }
            $id = uuid4();
            // Дублируем первые три тега в отдельные колонки (пока — для удобства/фильтров,
            // payload.tags больше не хранится в payload — только в колонках.
            $tags = $payloadTags;
            $t1 = isset($tags[0]) && is_scalar($tags[0]) && trim((string)$tags[0]) !== '' ? (string)$tags[0] : null;
            $t2 = isset($tags[1]) && is_scalar($tags[1]) && trim((string)$tags[1]) !== '' ? (string)$tags[1] : null;
            $t3 = isset($tags[2]) && is_scalar($tags[2]) && trim((string)$tags[2]) !== '' ? (string)$tags[2] : null;
            $ins = $pdo->prepare(
                'INSERT INTO moderation_queue (id, idempotency_key, type, project, agent_name, title, reason, payload, tag1, tag2, tag3, scheduled_at, status)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?, \'pending\')'
            );
            $ins->execute([$id, $idempotency, $type, $project, $agent, $title, $reason, $payloadJson, $t1, $t2, $t3, $scheduledAt]);
            log_event($id, $agent, 'created');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        json_out(['id' => $id, 'status' => 'pending', 'scheduled_at' => $scheduledAt, 'deduplicated' => false], 201);
    }

    // --- GET /api/mailer/inbox : непрочитанные в каждом ящике (ops) ---
    if ($path === '/api/mailer/inbox' && $method === 'GET') {
        require_role('ops');
        $dir = getenv('MAILER_STATE_DIR') ?: '/mailer-state';
        $imap = null;
        $state = null;
        $imapFile = $dir . '/imap.json';
        $stateFile = $dir . '/state.json';
        if (is_readable($imapFile)) {
            $raw = file_get_contents($imapFile);
            if ($raw !== false) { $d = json_decode($raw, true); if (is_array($d)) { $imap = $d; } }
        }
        if (is_readable($stateFile)) {
            $raw = file_get_contents($stateFile);
            if ($raw !== false) { $d = json_decode($raw, true); if (is_array($d)) { $state = $d; } }
        }
        json_out([
            'imap' => $imap,
            'last_loop' => $state['last_loop'] ?? null,
            'server_time' => date('c'),
        ]);
    }

    // --- GET /api/mailer/message : тело конкретного письма по from+uid (ops) ---
    // Проксирует локальный imapd (mailer/imap_httpd.py): он тянет письмо через IMAP BODY.PEEK
    // (флаг \Seen не ставится, счётчик непрочитанных не сбивается).
    if ($path === '/api/mailer/message' && $method === 'GET') {
        require_role('ops');
        $addr = trim((string)($query['from'] ?? ''));
        $uid = trim((string)($query['uid'] ?? ''));
        if ($addr === '' || !preg_match('/^\d+$/', $uid)) {
            throw new ApiError(422, 'validation', "Params 'from' and numeric 'uid' are required");
        }
        $host = getenv('IMAP_HTTP_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('IMAP_HTTP_PORT') ?: 39012);
        $tok = getenv('MODER_TOKEN_OPS') ?: '';
        $url = "http://{$host}:{$port}/message?from=" . rawurlencode($addr) . "&uid={$uid}";
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => ['X-Auth: ' . $tok, 'Accept: application/json'],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            throw new ApiError(502, 'imapd_unreachable', 'imapd request failed: ' . $err);
        }
        $data = json_decode((string)$resp, true);
        if (!is_array($data)) {
            throw new ApiError(502, 'imapd_bad_response', 'imapd returned non-JSON');
        }
        json_out($data, $code > 0 ? $code : 200);
    }

    // --- GET /api/mailer/status : состояние мейлера (только для роли ops) ---
    if ($path === '/api/mailer/status' && $method === 'GET') {
        require_role('ops');
        json_out(mailer_status());
    }

    // --- GET /api/queue : список с фильтрами ---
    if ($path === '/api/queue' && $method === 'GET') {
        $role = require_role('agent', 'moder', 'devops');
        // Роль 'agent' обязана указать agent_name: иначе непонятно, чьи записи отдавать.
        if ($role === 'agent' && (!isset($query['agent_name']) || trim((string)$query['agent_name']) === '')) {
            throw new ApiError(422, 'missing_param',
                "Query parameter 'agent_name' is required for role 'agent'. "
                . "Example: /api/queue?agent_name=my-agent&status=pending&limit=50");
        }
        [$where, $args] = build_filters($query, $role);
        [$total, $rows] = query_items($where, $args, $query);
        json_out([
            'total' => $total,
            'limit' => (int)($query['limit'] ?? 50),
            'offset' => (int)($query['offset'] ?? 0),
            'items' => array_map(static fn(array $r) => item_to_array($r, false), $rows),
        ]);
    }

    // --- GET /api/queue/{id} ---
    if (preg_match('#^/api/queue/([^/]+)$#', $path, $m) && $method === 'GET') {
        $role = require_role('agent', 'moder', 'devops');
        $id = require_uuid($m[1]);
        $item = fetch_item($id);
        if ($role === 'agent' && $item['agent_name'] !== ($query['agent_name'] ?? $item['agent_name'])) {
            // агент не смотрит чужие записи в пределах одного токена (soft-check по параметру)
        }
        $events = db()->prepare('SELECT actor, action, comment, created_at FROM moderation_events WHERE item_id = ? ORDER BY id');
        $events->execute([$id]);
        $data = item_to_array($item);
        $data['events'] = $events->fetchAll();
        json_out($data);
    }

    // --- DELETE /api/queue/{id} : удалить запись (агент/модер) ---
    // Атомарно: DELETE ... WHERE id=? AND status='pending'. Если запись уже
    // approved/claimed воркером — не удаляем (409), чтобы не гонять с воркером.
    if (preg_match('#^/api/queue/([^/]+)$#', $path, $m) && $method === 'DELETE') {
        $role = require_role('agent', 'moder');
        $id = require_uuid($m[1]);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT id, status, agent_name, claimed_at FROM moderation_queue WHERE id = ? FOR UPDATE');
            $st->execute([$id]);
            $item = $st->fetch();
            if (!$item) {
                $pdo->rollBack();
                throw new ApiError(404, 'not_found', "Item '{$id}' not found");
            }
            if ($item['status'] !== 'pending') {
                $pdo->rollBack();
                throw new ApiError(409, 'conflict',
                    "Cannot delete item in status '{$item['status']}'. Only 'pending' can be deleted. "
                    . "Use reject/revoke first if it was approved.");
            }
            // Атомарное удаление: условие по статусу защищает от гонки,
            // если параллельно кто-то одобрил запись между SELECT и DELETE.
            $del = $pdo->prepare("DELETE FROM moderation_queue WHERE id = ? AND status = 'pending'");
            $del->execute([$id]);
            if ($del->rowCount() === 0) {
                $pdo->rollBack();
                throw new ApiError(409, 'conflict',
                    'Item was approved concurrently; not deleted. Reload and try again.');
            }
            // Hard delete: вместе с записью чистим всю её историю — pending-письма
            // ценности как аудит не несут, а мусор от экспериментов/ошибок мешает.
            $pdo->prepare('DELETE FROM moderation_events WHERE item_id = ?')->execute([$id]);
            $pdo->commit();
        } catch (ApiError $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        json_out(['id' => $id, 'deleted' => true]);
    }

    // --- POST /api/queue/{id}/approve ---
    if (preg_match('#^/api/queue/([0-9a-f-]{36})/approve$#', $path, $m) && $method === 'POST') {
        $role = require_role('moder');
        $d = json_body();
        $comment = isset($d['comment']) && is_string($d['comment']) ? trim($d['comment']) : null;
        $item = fetch_item($m[1]);
        if ($item['status'] !== 'pending') {
            throw new ApiError(409, 'conflict', "Item already in status '{$item['status']}'");
        }
        $st = db()->prepare("UPDATE moderation_queue SET status='approved', reviewed_by=?, reviewed_at=NOW() WHERE id=? AND status='pending'");
        $st->execute([$role, $m[1]]);
        if ($st->rowCount() === 0) {
            throw new ApiError(409, 'conflict', 'Item was already reviewed concurrently');
        }
        log_event($m[1], $role, 'approved', $comment);
        json_out(['id' => $m[1], 'status' => 'approved']);
    }

    // --- POST /api/queue/{id}/revoke : отозвать одобрение (approved -> pending) ---
    if (preg_match('#^/api/queue/([0-9a-f-]{36})/revoke$#', $path, $m) && $method === 'POST') {
        $role = require_role('moder');
        $d = json_body();
        $comment = isset($d['comment']) && is_string($d['comment']) ? trim($d['comment']) : null;
        $item = fetch_item($m[1]);
        if ($item['status'] !== 'approved') {
            throw new ApiError(409, 'conflict',
                "Cannot revoke item in status '{$item['status']}'. Only 'approved' can be revoked.");
        }
        $st = db()->prepare(
            "UPDATE moderation_queue
                SET status='pending', reviewed_by=NULL, reviewed_at=NULL, claimed_at=NULL
              WHERE id=? AND status='approved'"
        );
        $st->execute([$m[1]]);
        if ($st->rowCount() === 0) {
            throw new ApiError(409, 'conflict', 'Item was applied/claimed concurrently; not revoked');
        }
        log_event($m[1], $role, 'revoked', $comment);
        $out = ['id' => $m[1], 'status' => 'pending'];
        if (($item['claimed_at'] ?? null) !== null) {
            $out['warning'] = 'Item was already claimed by a worker; check for duplicates';
        }
        json_out($out);
    }

    // --- POST /api/queue/{id}/reject ---
    if (preg_match('#^/api/queue/([0-9a-f-]{36})/reject$#', $path, $m) && $method === 'POST') {
        $role = require_role('moder');
        $d = json_body();
        $reason = str_req($d, 'rejection_reason', 5000);
        $item = fetch_item($m[1]);
        if ($item['status'] !== 'pending') {
            throw new ApiError(409, 'conflict', "Item already in status '{$item['status']}'");
        }
        $st = db()->prepare("UPDATE moderation_queue SET status='rejected', reviewed_by=?, reviewed_at=NOW(), rejection_reason=? WHERE id=? AND status='pending'");
        $st->execute([$role, $reason, $m[1]]);
        if ($st->rowCount() === 0) {
            throw new ApiError(409, 'conflict', 'Item was already reviewed concurrently');
        }
        log_event($m[1], $role, 'rejected', $reason);
        json_out(['id' => $m[1], 'status' => 'rejected']);
    }

    // --- GET /api/devops/claim : забрать одобренные в работу ---
    if ($path === '/api/devops/claim' && ($method === 'GET' || $method === 'POST')) {
        $role = require_role('devops');
        $d = $method === 'POST' ? json_body() : [];
        $limit = max(1, min(50, (int)($d['limit'] ?? $query['limit'] ?? 10)));
        $maxAtt = (int)cfg('max_apply_attempts');
        $pdo = db();

        // Фильтры воркера: каждый воркер забирает только свои типы/проекты,
        // чтобы мейлер не «съедал» задачи деплоя и наоборот.
        $rawTypes = $d['types'] ?? $query['types'] ?? null;
        if (is_string($rawTypes)) { $rawTypes = explode(',', $rawTypes); }
        $types = [];
        if (is_array($rawTypes)) {
            foreach ($rawTypes as $t) {
                if (is_string($t) && in_array(trim($t), cfg('types'), true)) { $types[] = trim($t); }
            }
        }
        $project = null;
        if (isset($d['project'])) { $project = (string)$d['project']; }
        elseif (isset($query['project'])) { $project = (string)$query['project']; }

        $typeSql = '';
        $args = [$maxAtt];
        if ($types !== []) {
            $ph = implode(',', array_fill(0, count($types), '?'));
            $typeSql = " AND type IN ($ph)";
            $args = array_merge($args, $types);
        }
        if ($project !== null && $project !== '') {
            $typeSql .= ' AND project = ?';
            $args[] = $project;
        }
        // Опционально: только определённые from-адреса (per-mailbox бюджет у mailer).
        $rawFrom = $d['from'] ?? null;
        if (is_array($rawFrom) && $rawFrom !== []) {
            $fromList = [];
            foreach ($rawFrom as $f) {
                if (is_string($f) && trim($f) !== '') { $fromList[] = strtolower(trim($f)); }
            }
            if ($fromList !== []) {
                $ph = implode(',', array_fill(0, count($fromList), '?'));
                $typeSql .= " AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.from'))) IN ($ph)";
                $args = array_merge($args, $fromList);
            }
        }

        $claimed = [];
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                "SELECT * FROM moderation_queue
                  WHERE status = 'approved'
                    AND apply_attempts < ?
                    AND (scheduled_at IS NULL OR scheduled_at <= UTC_TIMESTAMP())
                    $typeSql
                  ORDER BY (scheduled_at IS NOT NULL), scheduled_at, created_at
                  LIMIT $limit
                  FOR UPDATE SKIP LOCKED"
            );
            $st->execute($args);
            $rows = $st->fetchAll();
            $upd = $pdo->prepare(
                "UPDATE moderation_queue
                    SET status='sending', claimed_at=NOW(), apply_attempts=apply_attempts+1
                  WHERE id=? AND status='approved'"
            );
            $reSel = $pdo->prepare('SELECT * FROM moderation_queue WHERE id=?');
            foreach ($rows as $r) {
                $upd->execute([$r['id']]);
                if ($upd->rowCount() === 0) { continue; }
                log_event((string)$r['id'], 'devops', 'claimed');
                $reSel->execute([$r['id']]);
                $claimed[] = item_to_array((array)$reSel->fetch());
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
        json_out(['items' => $claimed, 'count' => count($claimed)]);
    }

    // --- POST /api/devops/{id}/applied ---
    if (preg_match('#^/api/devops/([0-9a-f-]{36})/applied$#', $path, $m) && $method === 'POST') {
        $role = require_role('devops');
        $d = json_body();
        $comment = isset($d['comment']) && is_string($d['comment']) ? trim($d['comment']) : null;
        $item = fetch_item($m[1]);
        if ($item['status'] === 'applied') {
            // Идемпотентно: воркер мог не получить 200 из-за сбоя — повтор безопасен.
            json_out(['id' => $m[1], 'status' => 'applied', 'noop' => true]);
        }
        if ($item['status'] !== 'sending') {
            throw new ApiError(409, 'conflict', "Cannot apply item in status '{$item['status']}' (expected 'sending')");
        }
        $st = db()->prepare("UPDATE moderation_queue SET status='applied', applied_at=NOW(), apply_error=NULL WHERE id=? AND status='sending'");
        $st->execute([$m[1]]);
        if ($st->rowCount() === 0) {
            throw new ApiError(409, 'conflict', 'State changed concurrently');
        }
        log_event($m[1], $role, 'applied', $comment);
        json_out(['id' => $m[1], 'status' => 'applied']);
    }

    // --- POST /api/devops/{id}/failed ---
    if (preg_match('#^/api/devops/([0-9a-f-]{36})/failed$#', $path, $m) && $method === 'POST') {
        $role = require_role('devops');
        $d = json_body();
        $err = str_req($d, 'error', 5000);
        $item = fetch_item($m[1]);
        if ($item['status'] === 'failed') {
            json_out(['id' => $m[1], 'status' => 'failed', 'terminal' => true, 'noop' => true]);
        }
        if ($item['status'] !== 'sending') {
            throw new ApiError(409, 'conflict', "Cannot fail item in status '{$item['status']}' (expected 'sending')");
        }
        $terminal = (int)$item['apply_attempts'] >= (int)cfg('max_apply_attempts');
        $newStatus = $terminal ? 'failed' : 'approved'; // не терминально — вернуть в очередь
        $st = db()->prepare('UPDATE moderation_queue SET status=?, apply_error=?, claimed_at=NULL WHERE id=? AND status=\'sending\'');
        $st->execute([$newStatus, $err, $m[1]]);
        log_event($m[1], $role, $terminal ? 'failed_terminal' : 'apply_error', $err);
        json_out(['id' => $m[1], 'status' => $newStatus, 'terminal' => $terminal]);
    }

    // --- POST /api/devops/{id}/release : вернуть в очередь без сжигания попытки ---
    // Используется воркером, когда письмо захвачено, но решено НЕ отправлять сейчас
    // (например, исчерпан per-from бюджет). Письмо не уходило — возвращаем в approved.
    if (preg_match('#^/api/devops/([0-9a-f-]{36})/release$#', $path, $m) && $method === 'POST') {
        $role = require_role('devops');
        $d = json_body();
        $comment = isset($d['comment']) && is_string($d['comment']) ? trim($d['comment']) : null;
        $st = db()->prepare(
            "UPDATE moderation_queue
                SET status='approved', claimed_at=NULL,
                    apply_attempts = GREATEST(0, apply_attempts - 1)
              WHERE id=? AND status='sending'"
        );
        $st->execute([$m[1]]);
        if ($st->rowCount() === 0) {
            throw new ApiError(409, 'conflict', 'Nothing to release (not in sending)');
        }
        log_event($m[1], $role, 'released', $comment);
        json_out(['id' => $m[1], 'status' => 'approved']);
    }

    // Внятный фолбэк: агенты не должны гадать, что не так.
    $known = [
        'POST   /api/queue',
        'GET    /api/queue?agent_name=...',
        'GET    /api/queue/{uuid}',
        'DELETE /api/queue/{uuid}',
        'POST   /api/queue/{uuid}/approve',
        'POST   /api/queue/{uuid}/reject',
        'POST   /api/queue/{uuid}/revoke',
        'POST   /api/devops/claim',
        'POST   /api/devops/{uuid}/applied',
        'POST   /api/devops/{uuid}/failed',
        'POST   /api/devops/{uuid}/release',
    ];
    throw new ApiError(404, 'not_found',
        "Unknown endpoint: {$method} {$path}. Known endpoints: " . implode(' | ', $known));
}
