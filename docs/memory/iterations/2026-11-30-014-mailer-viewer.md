# Iteration 014 — вьювер /mailer/ + ops-токен

Date: 2026-11-30
Commit: de3dbb6

## Goal
Видеть состояние отправки и известные ящики без захода в контейнер.

## Changes
- mailer пишет accounts.json (без паролей) и heartbeat last_loop в state volume.
- MODER_TOKEN_OPS; auth_roles() возвращает ВСЕ совпавшие роли, require_role пересекает.
- GET /api/mailer/status (ops): аккаунты, конфиг, прогресс лимита, очередь approved,
  зависшие, последние отправки/ошибки.
- /mailer/: логин по ops-токену, автообновление 30с, JS вынесен в /m/mailer.js.
- php монтирует mailer_state:ro + получает MAILER_* env для отображения.

## Tests
- cookie и header дают 200; agent/devops -> 403; anon -> 401.
---
