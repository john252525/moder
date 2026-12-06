# Iteration 018 — лимит на каждый from-ящик

Date: 2026-12-06
Commit: <sha при коммите>

## Goal
Не дать одному SMTP-ящику выжечь весь общий дневной лимит: добавить лимит на каждый from
поверх общего, не отменяя его.

## Changes
- `mailer/mailer.py`:
  - `MAILER_DAILY_LIMIT_PER_FROM` (0=без лимита); `_rollover`, `from_budget_left`, `sendable_froms`;
  - `claim_emails(limit, froms)` передаёт `from` в claim;
  - в цикле: если у ящика бюджет исчерпан — `release_item` (не отправляя, attempt откатывается),
    иначе отправка + инкремент `sent_today` и `sent_by_from`.
- `www/app/api.php`:
  - claim принимает `from:[...]` (LOWER(JSON payload.from) IN (...));
  - новый `POST /api/devops/{id}/release` (sending→approved, GREATEST(0,attempts-1)).
- `docker-compose.yml`: MAILER_DAILY_LIMIT_PER_FROM в mailer и php.
- `www/app/mailer_status.php`: `config.daily_limit_per_from` для вьювера.
- `.env.example`, `.env` (per_from=8), API.md, STATE.md, ADR-012.

## Tests
- claim with from=[evgeny] -> 0 (тестовое письмо с другого from не попало).
- claim with from=[test-nolimit@example.com] -> 1, статус sending.
- release -> approved, apply_attempts 1->0.
- /api/mailer/status: daily=20, per_from=8 (php видит env).
- mailer поднят с новым кодом (7 вхождений, env=8), health ok.
- php -l api.php/mailer_status.php чисто, ast mailer.py ok.

## Notes / next
- Окно MAILER_WINDOW в batch всё ещё игнорируется (BACKLOG).
- Колхоз с release: claim берёт пачкой; альтернатива — claim по одному per-from, дороже по RTT.
