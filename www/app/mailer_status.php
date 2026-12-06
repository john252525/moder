<?php
declare(strict_types=1);

/**
 * Состояние мейлера для вьювера (только чтение).
 * Источники: volume /mailer-state (ro) + БД. Секретов не отдаём.
 */
function mailer_status(): array
{
    $dir = getenv('MAILER_STATE_DIR') ?: '/mailer-state';
    $stateFile = $dir . '/state.json';
    $accountsFile = $dir . '/accounts.json';

    $state = [];
    if (is_readable($stateFile)) {
        $raw = file_get_contents($stateFile);
        if ($raw !== false) {
            $d = json_decode($raw, true);
            if (is_array($d)) { $state = $d; }
        }
    }

    $accounts = [];
    if (is_readable($accountsFile)) {
        $raw = file_get_contents($accountsFile);
        if ($raw !== false) {
            $d = json_decode($raw, true);
            if (is_array($d)) {
                foreach ($d as $a) {
                    if (!is_array($a)) { continue; }
                    $accounts[] = [
                        'from' => (string)($a['from'] ?? ''),
                        'user' => (string)($a['user'] ?? ''),
                        'host' => (string)($a['host'] ?? ''),
                        'port' => (int)($a['port'] ?? 0),
                        'ssl' => (bool)($a['ssl'] ?? true),
                        'from_name' => (string)($a['from_name'] ?? ''),
                    ];
                }
            }
        }
    }

    $cfg = [
        'dry_run' => getenv('MAILER_DRY_RUN') === '1',
        'mode' => getenv('MAILER_MODE') ?: 'batch',
        'daily_limit' => (int)(getenv('MAILER_DAILY_LIMIT') ?: 0),
        'daily_limit_per_from' => (int)(getenv('MAILER_DAILY_LIMIT_PER_FROM') ?: 0),
        'batch_size' => (int)(getenv('MAILER_BATCH_SIZE') ?: 0),
        'window' => getenv('MAILER_WINDOW') ?: '',
        'tz' => getenv('MAILER_TZ') ?: '',
        'poll_interval' => (int)(getenv('MAILER_POLL_INTERVAL') ?: 0),
        'min_gap' => (int)(getenv('MAILER_MIN_GAP_SECONDS') ?: 0),
        'log_level' => getenv('MAILER_LOG_LEVEL') ?: 'info',
    ];

    $pdo = db();

    $approved = $pdo->query(
        "SELECT id, type, project, title, agent_name, reviewed_at, claimed_at, apply_attempts,
                scheduled_at,
                JSON_UNQUOTE(JSON_EXTRACT(payload, '$.to')) AS recipients,
                JSON_UNQUOTE(JSON_EXTRACT(payload, '$.from')) AS sender
           FROM moderation_queue
          WHERE status = 'approved'
          ORDER BY COALESCE(reviewed_at, created_at) ASC
          LIMIT 200"
    )->fetchAll();

    $sentToday = (int)$pdo->query(
        "SELECT COUNT(*) FROM moderation_queue WHERE DATE(applied_at) = CURDATE()"
    )->fetchColumn();

    $lastSent = $pdo->query(
        "SELECT id, applied_at,
                JSON_UNQUOTE(JSON_EXTRACT(payload, '$.to')) AS recipients
           FROM moderation_queue
          WHERE status = 'applied' AND applied_at IS NOT NULL
          ORDER BY applied_at DESC
          LIMIT 15"
    )->fetchAll();

    $failed = $pdo->query(
        "SELECT id, updated_at, apply_error,
                JSON_UNQUOTE(JSON_EXTRACT(payload, '$.to')) AS recipients
           FROM moderation_queue
          WHERE status = 'failed'
          ORDER BY updated_at DESC
          LIMIT 10"
    )->fetchAll();

    $stuck = $pdo->query(
        "SELECT id, claimed_at, apply_attempts,
                JSON_UNQUOTE(JSON_EXTRACT(payload, '$.to')) AS recipients
           FROM moderation_queue
          WHERE status = 'approved'
            AND claimed_at IS NOT NULL
            AND claimed_at < NOW() - INTERVAL 15 MINUTE"
    )->fetchAll();

    $dailyLimit = $cfg['daily_limit'];
    $left = max(0, $dailyLimit - $sentToday);

    $mapApproved = static function (array $r): array {
        return [
            'id' => $r['id'],
            'type' => $r['type'],
            'project' => $r['project'],
            'title' => $r['title'],
            'agent_name' => $r['agent_name'],
            'recipients' => $r['recipients'],
            'sender' => $r['sender'],
            'reviewed_at' => $r['reviewed_at'],
            'claimed_at' => $r['claimed_at'],
            'apply_attempts' => (int)$r['apply_attempts'],
            'scheduled_at' => $r['scheduled_at'],
        ];
    };
    $mapStuck = static function (array $r): array {
        return [
            'id' => $r['id'],
            'recipients' => $r['recipients'],
            'claimed_at' => $r['claimed_at'],
            'apply_attempts' => (int)$r['apply_attempts'],
        ];
    };
    $mapApplied = static function (array $r): array {
        return ['id' => $r['id'], 'applied_at' => $r['applied_at'], 'recipients' => $r['recipients']];
    };
    $mapFailed = static function (array $r): array {
        return ['id' => $r['id'], 'error' => $r['apply_error'], 'recipients' => $r['recipients']];
    };

    return [
        'server_time' => date('c'),
        'state' => [
            'file_readable' => is_readable($stateFile),
            'day' => $state['day'] ?? null,
            'sent_today_file' => (int)($state['sent_today'] ?? 0),
            'last_loop' => $state['last_loop'] ?? null,
        ],
        'config' => $cfg,
        'accounts' => $accounts,
        'progress' => [
            'daily_limit' => $dailyLimit,
            'sent_today_db' => $sentToday,
            'left_today' => $left,
        ],
        'queue' => [
            'approved' => array_map($mapApproved, $approved),
            'stuck' => array_map($mapStuck, $stuck),
        ],
        'recent' => [
            'applied' => array_map($mapApplied, $lastSent),
            'failed' => array_map($mapFailed, $failed),
        ],
    ];
}
