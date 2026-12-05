# Iteration 017 — sending (at-most-once), tag1..tag3, telegram-direct, ручная пометка

Date: 2026-12-05
Commit: <sha при коммите>

## Goal
Убрать риск дублей при отправке (статус `sending` + идемпотентный applied),
продублировать теги в отдельные колонки для эксперимента, ввести тип `telegram-direct`
и дать ручную пометку результата для не-email.

## Changes
- `www/app/config.php`: +тип `telegram-direct` (+label), +статус `sending`.
- `www/app/schema.sql`: колонки `tag1..tag3` + индексы.
- `www/app/db.php`: миграция v4 — add tag1..3, бэкфилл из payload.tags[0..2],
  перевод `other`→`telegram-direct` (to[0] LIKE '@%').
- `www/app/api.php`:
  - INSERT дублирует первые 3 тега в tag1..3;
  - claim: атомарный CAS `approved→sending` (UPDATE ... WHERE status='approved', rowCount),
    убран 10-мин claimed_at recovery;
  - `/applied`: из `sending`, идемпотентно (повтор из applied → noop 200);
  - `/failed`: из `sending`, back в approved либо терминальный failed.
- `mailer/mailer.py`: `_api_with_retry` для mark_applied/mark_failed (2..30с backoff).
- `www/app/core.php`: фильтры active/sending, `manual` (approved & type<>email), alive-статусы +sending.
- `www/app/ui.php`: бейдж/фильтр sending и manual, кнопки ручной пометки для не-email approved,
  ветка sending в карточке, роут `/item/{id}/mark`, обработчик mark (guard: не email).
- `www/app/render.php`: `render_telegram_direct`.
- `www/app/API.md`: статусы, claim/applied/failed, /mark, типы, теги.
- Бэкфилл реальных текстов 5 телег 2026-12-03 (добавлена приписка про API).

## Tests
- php -l всех изменённых php; ast.parse mailer.py.
- миграция: schema_version=4, tag1..3 есть, 10 other→telegram-direct, бэкфилл 105/105/72.
- POST /api/queue с tags -> tag1..3 = a:1/b:2/c:3.
- claim: approved->sending, attempts+1.
- applied дважды: первый applied, второй noop:true.
- mark не-email applied -> status applied; mark email -> отклонено (остаётся approved).
- UI: карточка telegram-direct рендерит tg-bubble/«Кому (Telegram)»; /mailer/ под ops=200, под moder=401.
- list/manual/stats = 200.

## Notes / next
- Окно MAILER_WINDOW в batch по-прежнему игнорируется (см. BACKLOG) — согласовать глобальное окно.
- Лимит на from (per-mailbox) — следующий шаг.
- Висящий `sending` — намеренно без авто-recovery: ручной разбор.
