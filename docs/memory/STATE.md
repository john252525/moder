# Current state

Last updated: 2026-12-06 (iter 020)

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

## Done (iter 017)

- Статус `sending` (at-most-once): claim атомарно переводит approved→sending (CAS), два воркера не возьмут одно; висящий `sending` = сигнал проблемы, авто-recovery нет.
- Идемпотентность devops: `/applied` из `applied` → 200 noop; mailer ретраит mark_applied/failed с backoff (2..30с).
- Теги продублированы в колонки `tag1..tag3` (миграция v4 + бэкфилл; api.php пишет при INSERT; индексы). payload.tags пока остаётся.
- Новый тип `telegram-direct` (личка); старые 10 `other` с `@user` переведены; рендер `render_telegram_direct`.
- Ручная пометка не-email: `POST /api/queue/{id}/mark {outcome,comment}` (moder/ops, только approved и type!=email) + кнопки в карточке UI; фильтр `?status=manual`.
- Бэкфилл реальных текстов 5 телег от 2026-12-03 (добавлена приписка про API, отправленная вручную).

## Done (iter 018)

- Лимит на каждый from-ящик: `MAILER_DAILY_LIMIT_PER_FROM` (0=без лимита) поверх общего daily_limit.
  state.sent_by_from, sendable_froms; claim принимает `from:[...]`; release (sending->approved, attempt-1)
  для случая, когда ящик исчерпал бюджет в середине батча. env в compose/.env.example.

## Done (iter 019)

- Окно `MAILER_WINDOW` действует глобально (batch и spread), поддержка окна через полночь.
  Вне окна воркер спит до открытия. ADR-013.

## Done (iter 020)

- Переименование домена: moder.apitly.ru -> gate.apitly.ru (.env PMA_ABSOLUTE_URI, README, API.md).
  Caddy применён: /etc/caddy/sites/gate.apitly.ru.caddy установлен, старый moder удалён, reload выполнен; gate.apitly.ru/health=200, /phpmyadmin/=200.
- UI: статус и тип выводятся сырой строкой из БД (без переименования), цвет бейджа сохранён (осн. UI + SPA).
- title и reason — необязательные поля API (str_opt).
- Теги: единый источник — колонки tag1..tag3. payload.tags больше не пишется/читается; бэкфилл 105/105
  (0 расхождений), payload очищен от tags. Рендер списка/карточки/статов/SPA — из колонок. API отдаёт tags[].
- Светлая тема: кнопка ◐ в шапке, data-theme=light, localStorage, без мигания (inline script в head).
- Редактирование любого поля модером: GET /item/{id}/edit + POST /item/{id}/update (все колонки + payload JSON,
  без лишней валидации). Кнопка ✎ в карточке.
- Фильтр по датам создания: date_from/date_to (UI-форма + API), по created_at в поясе модератора.

## Migration to new server (2026-12-07, IN PROGRESS)

Цель: перенести moder → новый сервер 109.172.6.35 в `/opt/gate.apitly.ru` (старый `/opt/moder` остаётся рабочим до переключения).

**Сделано на новом сервере (109.172.6.35, hostname pixinvent, Ubuntu 22.04, aarch64, LXC):**
- Установлены: git, docker-ce 29.10.1 + compose v5.8.1, caddy 2.11.9.
- Код залит в `/opt/gate.apitly.ru` (tar-поток, без .git/mysql/logs/backups).
- `.env` перенесён (42 строки, chmod 600).
- Docker переключён на storage-driver `vfs` (overlayfs в LXC не работает: permission denied на mount).

**БЛОКЕР: Docker не запускает контейнеры на этом сервере.**
- `/sys/fs/cgroup` смонтирован RO и "locked" на уровне LXC-хоста (`mount -o remount,rw` → write-protected).
- runc: `error mounting "cgroup" ... permission denied` при создании контейнера.
- `--cgroupns=host` не помог; попытка `docker run`/pull busybox подвесила I/O (vfs очень медленный, 1 CPU).
- ПРИЧИНА: LXC-контейнер без прав на перемонтирование cgroup. Решается только на стороне LXC-хоста
  (privileged/nesting=true + writable cgroup) ИЛИ переездом на полноценную VM/KVM.

**Статус SSH:** после ребута VM (2026-12-07 вечер) новый сервер снова доступен по SSH. docker/containerd не мешают.

**Подтверждено после ребута:** Docker НЕ запускает контейнеры — `docker run hello-world` -> runc
`error mounting "cgroup" ... permission denied` (cgroup read-only, LXC). vfs не помогает. ВЫВОД:
на этом сервере деплой ТОЛЬКО нативный (nginx+php-fpm+mysql+caddy), без Docker.

**Разделение доменов (2026-12-07):**
- Старый сервер (этот, /opt/moder): возвращён `moder.apitly.ru` (Caddy-конфиг восстановлен из /root/moder...bak,
  gate-конфиг убран с него, PMA_ABSOLUTE_URI=moder.apitly.ru, phpmyadmin пересоздан). /health=200, PMA=200.
- Публичный guid.zip УДАЛЁН с этого сервера (секреты), .env/dump оставлены в backups/ для истории.
- Новый сервер 109.172.6.35: A-запись gate.apitly.ru указывает сюда (DNS расходится). Архив
  /opt/gate.apitly.ru/d29ec24b-...zip лежит и ждёт распаковки.

**План на новом сервере (нативно):**
- nginx + php-fpm (>=8.1, код использует never/match) + mysql-server 8.0 (дамп с 9.4 совместим:
  utf8mb4_unicode_ci, без 9.x-конструкций) + caddy (уже стоит).
- python3 для mailer/imapcheck (systemd или cron).
- Импорт dump.sql, .env в /opt/gate.apitly.ru/.env (chmod 600), nginx root -> www/public, caddy -> nginx.
- Проверить снаружи https://gate.apitly.ru/health (ok), / (401), логин, /stats, /mailer (ops).

**Артефакты:**
- Архив с секретами (`.env` + `dump.sql`) скачан НА НОВЫЙ сервер: `/opt/gate.apitly.ru/d29ec24b-bf58-40f9-9a87-8be0ae4d0c13.zip` (ещё НЕ распакован).
- На старом сервере копии для истории: `/opt/moder/backups/env.prod`, `/opt/moder/backups/dump.sql`.
- Публичный URL zip со старого сервера удалён (уже не нужен).
- Дамп: 258198 байт, 3 таблицы (moderation_queue/events/schema_meta), schema_version=4, MySQL 9.4, utf8mb4_unicode_ci.

**Следующий шаг (новая сессия ПРЯМО на новом сервере 109.172.6.35):**
1. Docker НЕ использовать (cgroup read-only). Раскатать нативно: nginx + php-fpm(>=8.1) + mysql-server 8.0 + python3.
2. Распаковать архив, .env -> /opt/gate.apitly.ru/.env (chmod 600), импортировать dump.sql в MySQL.
3. nginx root -> /opt/gate.apitly.ru/www/public (index.php). Caddy (уже установлен) -> reverse_proxy 127.0.0.1:<nginx_port>.
   Конфиг домена: deploy/gate.apitly.ru.caddy (в git).
4. mailer/imapcheck — как systemd-сервисы или cron (python3, stdlib, без зависимостей).
5. Старый сервер продолжает отдавать moder.apitly.ru — новый переключим на gate.apitly.ru после проверки.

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
