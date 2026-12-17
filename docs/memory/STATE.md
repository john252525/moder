# Current state

Last updated: 2026-12-16 (iter 021 — просмотр непрочитанных)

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


## Done (iter 021)

- Просмотр непрочитанных писем из `/mailer/`: клик по числу непрочитанных ящика открывает
  список тем, клик по теме — тело письма.
- `mailer/imap_util.py` (новый, stdlib): `list_unseen` (заголовки через `BODY.PEEK[HEADER.FIELDS]`),
  `fetch_message` (тело text+html через `BODY.PEEK[]`). PEEK — флаг `\Seen` не ставится,
  счётчик непрочитанных не сбивается (проверено: 3 чтения → перезапуск поллера → 5/20/45 без изменений).
- `mailer/imap_state.py`: счётчики + `unseen_list` (uid/from/subject/date, `IMAP_UNSEEN_LIST_LIMIT`=50).
  Явный `sys.path.insert` (запуск через runpy/`deploy/run_with_env.py`).
- `mailer/imap_httpd.py` (новый, stdlib): mini HTTP на 127.0.0.1:39012 — `GET /health`,
  `GET /message?from=&uid=`. Авторизация `X-Auth` (= `IMAP_HTTP_TOKEN` | `MODER_TOKEN_OPS`).
- PHP: `GET /api/mailer/message` (ops) — проксирует imapd (curl). Коды: 422 bad uid, 404 unknown account, 401 noauth.
- UI `/mailer/`: модалки `#unseenModal` (список) + `#msgModal` (тело). HTML — в sandbox iframe, текст — `<pre>`/details.
- Docker-совместимость в репо: compose-сервис `imapd` + PHP env `IMAP_HTTP_HOST/PORT`, `mailer/Dockerfile` COPY новых py-файлов.
- pm2 (изолированный `PM2_HOME=/opt/gate.apitly.ru/.pm2`): `gate-imapd` + прежние 3, `pm2 save`.
- ADR-015, iteration `2026-12-16-021-imap-unseen-viewer.md`.

## Migration to new server (2026-12-08, DONE)

Перенос moder → новый сервер 109.172.6.35 (`/opt/gate.apitly.ru`) **завершён нативно** (без Docker:
в LXC cgroup read-only, runc не может монтировать cgroup — подтверждено, Docker не используем).

**Итог на новом сервере (109.172.6.35, pixinvent, Ubuntu 22.04, aarch64, LXC):**
- Секреты: `.env` (chmod 600) и `dump.sql` (chmod 600) распакованы в `/opt/gate.apitly.ru`, zip удалён.
- Пакеты: nginx 1.18, php-fpm 8.1 (pdo_mysql/mysqli/mbstring/curl/xml/zip/gd/intl/bcmath/opcache), mysql-server 8.0.46, python3 3.10, caddy 2.11.9, pm2 (node 12/npm 8).
- БД: дамп (schema_version=4, 3 таблицы, 105 записей) импортирован в MySQL 8.0; создан пользователь `moder`@localhost.
- php-fpm: env из `.env` проброшен через systemd drop-in `EnvironmentFile=/opt/gate.apitly.ru/php-fpm.env` + `clear_env=no` в пуле.
- nginx: слушает 127.0.0.1:39010, root `www/public`, fastcgi на unix-сокет php8.1-fpm; запущен под pm2 (`deploy/nginx-native/`).
- Caddy: `/etc/caddy/Caddyfile` = `deploy/gate.apitly.ru.caddy` (reverse_proxy → 39010; блок /phpmyadmin/ оставлен, PMA нативно не поднят). Под systemd, TLS Let's Encrypt.
- mailer + imapcheck (python3, stdlib): под pm2 (`gate-mailer`, `gate-imapcheck`) через `deploy/run_with_env.py` (парсит `.env`). Состояние в `/opt/gate.apitly.ru/state/` (`MAILER_STATE_DIR`). `MAILER_DRY_RUN=0` (прод), очередь approved email пуста — реальных писем не шлёт.
- pm2: `pm2 save` + `pm2 startup systemd` (автозапуск nginx+mailer+imapcheck). php-fpm/mysql/caddy — systemd enabled.
- DNS: gate.apitly.ru → 109.172.6.35.

**Проверено снаружи (https://gate.apitly.ru):**
- `/health` = 200 ok (php 8.1.2, mysql 8.0.46); `/` без токена = 401; `/m/` = 200; http→https = 308.
- Логин модера → список = 200; `/stats` = 200; `/mailer/` (ops-логин) = 200; API list (moder-token) = 200, без токена = 401.
- imapcheck: все 3 ящика опрошены без ошибок; mailer: «no approved emails in queue, idling».

**Детали нативного деплоя (артефакты в git):**
- `deploy/nginx-native/{nginx-main.conf,gate.conf}` — nginx под pm2 (foreground, свои pid/tmp).
- `deploy/run_with_env.py` — запуск python-воркеров с env из `.env`.
- Systemd drop-in: `/etc/systemd/system/php8.1-fpm.service.d/gate-env.conf`.
- docker НЕ используется (cgroup read-only в LXC). Старый сервер moder.apitly.ru — отдельный, не трогали.


### Инцидент после ребута сервера (2026-12-16)

Сервер перезагружался 16.12 ~11:32. После загрузки:
- **Системный пакетный nginx** (`nginx.service`, enabled при apt install) стартовал первым и занял `:80`
  → **Caddy упал** (`listen tcp :80: bind: address already in use`). /health снаружи не отвечал.
- **pm2 dump перезаписан чужим процессом** (`topaiagent.ru` в том же `/root/.pm2` под root) —
  наши `gate-nginx/gate-mailer/gate-imapcheck` из списка пропали (файлы/конфиги целы).
- php-fpm + mysql оставались active; наш nginx на 127.0.0.1:39010 не был запущен.

**Починено (2026-12-16):**
- `systemctl disable --now nginx` — освободили :80 (системный дефолтный nginx нашему стеку не нужен,
  наш nginx работает под pm2 на 39010). Caddy стартовал, 80/443 заняты.
- Заново запущены под pm2: `gate-nginx`, `gate-imapcheck`, `gate-mailer`; `pm2 save`
  (теперь в dump: topaiagent.ru + наши 3).
- Перепроверено снаружи: /health=200 ok, /=401, /m/=200, логин→список 302→200, /stats=200,
  /mailer (ops) 302→200, api noauth=401. imapcheck 3/3 ok, mailer «no approved emails, idling».

**Изоляция pm2 (2026-12-16):** на этом сервере в /root/.pm2 живёт чужой проект topaiagent.ru,
который затирал наш dump. Наши процессы вынесены в ОТДЕЛЬНЫЙ `PM2_HOME=/opt/gate.apitly.ru/.pm2`
(в .gitignore) и поднимаются своим systemd-юнитом `pm2-gate.service` (enabled, PM2_HOME задан,
Wants/After mysql+php8.1-fpm+caddy, ExecStart=`pm2 resurrect`). Общий /root/.pm2/dump.pm2 пересохранён
и содержит только topaiagent.ru — пересечения нет. Управление нашими процессами:
`PM2_HOME=/opt/gate.apitly.ru/.pm2 pm2 list|logs|restart all`.
Системный пакетный nginx — `systemctl disable --now nginx` (держать disabled, :80 нужен Caddy).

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
