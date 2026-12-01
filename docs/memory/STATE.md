# Current state

Last updated: 2026-11-30

> Единственное место, где написано «где мы сейчас». Не дублируй в PROJECT.md.

## Done

- Docker-стек: PHP 8.5.12 FPM + MySQL 9.4 + nginx 1.29 + phpMyAdmin 5.2, Caddy снаружи (TLS).
- Схема БД `moderation_queue` + `moderation_events` (`www/app/schema.sql`, авто-миграция).
- REST API: create/list/get/approve/reject/revoke/delete + devops claim/applied/failed.
- Идемпотентность по `idempotency_key`, защита от гонок, атомарный `claim` (SKIP LOCKED).
- UI модера: логин по токену, список с фильтрами и счётчиками, карточка с полиморфным превью.
- Полиморфный рендер payload: email (sandboxed iframe), article (markdown), site_change (diff), ad, other.
- Fail-closed авторизация по токенам из ENV (agent/moder/devops/ops).
- `/health` без авторизации.
- Bulk-действия, быстрые ✓/✗, отзыв одобрения, body-модалка в списке.
- Плановое время `scheduled_at` (UTC в БД, локально в UI); фильтры today/overdue/future/asap.
- Свободные метки `payload.tags` (без структуры и фильтрации) + отображение в UI и SPA.
- Версионные миграции (`schema_meta`): v1 scheduled_at, v2 template, v3 удаление generated-колонок.
- `DELETE /api/queue/{id}` — только pending, атомарно, hard delete вместе с историей.
- Внятные ошибки API: 400 invalid_id, 422 missing_param, 404 с id, 404 со списком эндпоинтов.
- **Мобильный SPA `/m/`** — изолированный UI: сайдбар задач + панель деталей,
  независимый скролл, History API, фильтры в bottom-sheet, рендер всех типов payload.
- **Mailer** (контейнер `mailer`): claim approved email -> SMTP -> applied/failed.
  Отдельные SMTP-креды на каждый from, дневной лимит, batch/spread, окно, dry-run.
  Сейчас 3 отправителя: evgeny@corp.apitly.ru, hello@autrich.ru, hello@apitly.ru.
- **IMAP-счётчик непрочитанных** (контейнер `imapcheck`): опрос INBOX по каждому ящику,
  пишет `imap.json` в state volume; вьювер показывает бейджи и сводку.
- **Вьювер `/mailer/`** (роль ops): аккаунты, конфиг, прогресс лимита, очередь approved,
  зависшие, последние отправки/ошибки, heartbeat; кнопка «проверить почту», автообновление.
- **Страница `/stats`**: срезы по дням / статусам / отправителям / типам / проектам /
  агентам / модераторам / namespace тегов / месяцам + последние ошибки. Период 7-365 дней.
- Инфраструктурные фиксы: mem_limit всем сервисам против OOM, nginx резолвит php
  динамически (resolver 127.0.0.11), mysql экономные настройки.
- Документация: `README.md`, `www/app/API.md`, `examples/` с рабочими JSON, memory layer.

## In progress

- (пусто)

## Next

- Реальная логика apply для НЕ-email типов (git merge+deploy / cms / ads api). Email — есть.
- Тесты (сейчас только ручные curl-проверки).
- Аутентификация UI через Caddy basicauth / OAuth вместо токена в форме.
- Короткие ID для человека либо поиск по `idempotency_key`.
- Структуризация `tags` и фильтрация по ним (когда станет ясна структура).
- RBAC по проектам (когда модеров станет больше одного).

## Blockers

- (нет — сертификат Let's Encrypt выпущен 2026-11-16, действует до 2027-02-14)
