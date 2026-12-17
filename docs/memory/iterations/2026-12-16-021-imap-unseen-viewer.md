# Iteration 021 — просмотр непрочитанных писем (imapcheck + imapd)

Date: 2026-12-16
Commit: <sha>

## Goal
Из вьювера `/mailer/` по клику на число непрочитанных видеть список тем, а по клику на тему —
тело письма. Не сбивая счётчик непрочитанных (без отметки `\Seen`).

## Changes
- `mailer/imap_util.py` (новый, stdlib): общие IMAP-хелперы. `list_unseen(acc, limit)` —
  заголовки непрочитанных (uid/from/subject/date) через `BODY.PEEK[HEADER.FIELDS]`;
  `fetch_message(acc, uid)` — тело письма (text+html) через `BODY.PEEK[]`. PEEK — не ставит `\Seen`.
- `mailer/imap_state.py`: к счётчикам добавлен `unseen_list` (заголовки непрочитанных,
  `IMAP_UNSEEN_LIST_LIMIT`, по умолчанию 50). Явный `sys.path.insert` каталога скрипта
  (нужно при запуске через `deploy/run_with_env.py` / runpy).
- `mailer/imap_httpd.py` (новый, stdlib): mini HTTP-сервис на 127.0.0.1:39012 —
  `GET /health`, `GET /message?from=&uid=` (тело письма). Авторизация `X-Auth` (=
  `IMAP_HTTP_TOKEN` или `MODER_TOKEN_OPS`).
- `www/app/api.php`: новый `GET /api/mailer/message` (ops) — проксирует imapd через curl.
- `www/app/mailer_ui.php`: бейдж непрочитанных стал кнопкой (`.unseen-open`); две модалки
  (`#unseenModal` — список тем, `#msgModal` — тело). HTML-тело письма рендерится в
  `sandbox` iframe (srcdoc), как в `render.php`; текст — `<pre>`/`details`.
- `docker-compose.yml`: сервис `imapd` + PHP env `IMAP_HTTP_HOST/PORT`, imapcheck env
  `IMAP_UNSEEN_LIST_LIMIT`.
- `mailer/Dockerfile`: COPY `imap_util.py`, `imap_httpd.py`.
- `.env.example`, `mailer/README.md`: новые переменные и раздел про imapd.

## Tests
- `python3 -c "ast.parse(...)"` на новые py-файлы; `php -l` на api.php, mailer_ui.php.
- `GET /api/mailer/inbox` (ops-cookie) -> у всех 3 ящиков `unseen_list` заполнен (5/20/45).
- `GET /api/mailer/message?from=hello@apitly.ru&uid=155` -> subj/body/html ок (200).
- Проверка «не сбивает счётчик»: 3× fetch тела -> перезапуск imapcheck -> счётчики 5/20/45
  не изменились (PEEK работает).
- Коды: baduid=422, unknown_account=404, noauth=401.
- pm2 (изолированный `PM2_HOME=/opt/gate.apitly.ru/.pm2`): `gate-imapd` запущен рядом с
  `gate-imapcheck/gate-mailer/gate-nginx`, `pm2 save`.

## Notes / next
- Тело письма тянется синхронно в запросе (IMAP ~1-2 c). Если станет заметно — кеш/предзагрузка.
- Прикреплённые файлы (attachments) пока не показываем — только текст/HTML части.
- Просмотр помечает письмо прочитанным только если пользователь сам так решит (UI не имеет
  такой кнопки; всё через PEEK). Если нужно «отметить прочитанным» — отдельное действие.
