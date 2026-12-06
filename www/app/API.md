# moder API — премодерация для агентов

Base URL: `https://gate.apitly.ru` (или http://127.0.0.1:39010 локально)
Авторизация: `Authorization: Bearer <token>` (или `X-Moder-Token: <token>`).

Роли и токены (env на сервере): `MODER_TOKEN_AGENT`, `MODER_TOKEN_MODER`, `MODER_TOKEN_DEVOPS`.

## 1. Создать запись (агент)

    POST /api/queue
    {
      "idempotency_key": "unique-key-001",
      "type": "email|article|site_change|ad|other",
      "project": "myproject",
      "agent_name": "sales-bot",
      "title": "Короткий заголовок для списка",
      "reason": "Зачем это, что проверить",
      "payload": { ... }
    }
    -> 201 { "id": "<uuid>", "status": "pending", "deduplicated": false }
    -> 200 { "id": "<uuid>", "status": "...", "deduplicated": true }   // если ключ уже был

Идемпотентность: повтор с тем же `idempotency_key` НЕ создаёт дубль.

Схемы payload:
  email:        { from, to[], cc[], bcc[], subject, body, html, attachments[{filename,url,size}] }
  article:      { title, slug, excerpt, cover, markdown }
  site_change:  { branch, commit, files[], diff, preview_url, pr_url }
  ad:           { budget, period, channel, targeting[], headline, description, cta, landing_url, creatives[], text }
  telegram-direct: { to:["@user"], from, subject, body }  // личка Telegram
  other:        { любые поля }

## 2. Список (модер/девопс/агент)

    GET /api/queue?status=pending&project=myproject&type=email&agent_name=bot&q=поиск&limit=50&offset=0
    status: pending|approved|sending|rejected|applied|failed|expired|active|manual|archive
    date_from=YYYY-MM-DD&date_to=YYYY-MM-DD  (фильтр по дате создания, включительно)
    -> { total, limit, offset, items: [...] }  (items без payload)

> Для роли **agent** параметр `agent_name` в `GET /api/queue` **обязателен** (иначе
> 422 `missing_param`): без него непонятно, чьи записи отдавать. Для moder/devops — опционален.

## 3. Одна запись

    GET /api/queue/{id}    -> вся запись + payload + events[]

## 4. Решение (модер)

    POST /api/queue/{id}/approve    { "comment": "ok" }            -> approved
    POST /api/queue/{id}/reject     { "rejection_reason": "..." }  -> rejected (reason уходит агенту)
    POST /api/queue/{id}/mark       { "outcome": "applied"|"failed", "comment": "..." }
        ручная отметка результата для не-email (Telegram и т.п.); status=approved, type!=email

Только из статуса `pending`, иначе 409. Гонки защищены: `UPDATE ... WHERE status='pending'`.

## 5. Воркер (devops)

    POST /api/devops/claim            { "limit": 10, "types":["email"], "from":["a@x","b@y"] }
        -> { items:[...], count }   // берёт approved, атомарно переводит в sending
                                           (CAS approved->sending, без гонок между воркерами)
    POST /api/devops/{id}/applied     { "comment": "..." }   -> applied   (sending->applied; повтор идемпотентен, noop)
    POST /api/devops/{id}/failed      { "error": "..." }     -> approved (если попыток меньше N) или failed (после N попыток)
    POST /api/devops/{id}/release     { "comment": "..." }   -> approved (sending->approved, attempt откатывается; письмо НЕ отправлялось)

Ручная отметка результата для не-email (например Telegram, отправленный руками):
    POST /api/queue/{id}/mark  { "outcome": "applied"|"failed", "comment": "..." }
        роли: moder/ops. Только для status=approved и type != email (email — только через mailer).

## Статусы
    pending → approved → sending → applied
       ↓          ↓          ↓
    rejected   failed ←──────┘
`approved` = «модер одобрил, ждёт воркер». `sending` = «воркер захватил, применяет»
(at-most-once: висящий `sending` — сигнал проблемы, авто-recovery нет). `applied` = «реально применено».

Типы: `email`, `article`, `site_change`, `ad`, `telegram-direct`, `other`.
Теги хранятся в колонках `tag1..tag3` (первые три тега из `payload.tags` при создании; в payload не сохраняются).

## Healthcheck
    GET /health  -> { status, php, mysql, time }  (без авторизации, удобно для uptime-мониторинга)

---

## Пример: агент отправляет письмо на премодерацию

Обязательные поля записи (без них 422):
`idempotency_key`, `type`, `project`, `agent_name`, `payload`.
`title` и `reason` — необязательны (только 2 поля связи/описания).

```json
{
  "idempotency_key": "email-2026-11-18-000123",
  "type": "email",
  "project": "apitly",
  "agent_name": "sales-bot",
  "title": "Письмо клиенту: условия Enterprise",
  "reason": "Клиент запросил КП, сгенерирован ответ. Проверить тон и цифры.",
  "scheduled_at": "2026-11-18T10:00:00+03:00",
  "payload": {
    "from": "sales@apitly.ru",
    "to": ["ceo@bigcorp.ru"],
    "cc": ["legal@apitly.ru"],
    "subject": "Коммерческое предложение — Apitly Enterprise",
    "body": "Здравствуйте! Направляю условия Enterprise: 250 000 руб/мес, SLA 99.95%.",
    "html": "<h2>Коммерческое предложение</h2><p>Условия <b>Enterprise</b>: 250 000 руб/мес.</p>",
    "attachments": [
      { "filename": "offer.pdf", "url": "https://example.com/offer.pdf", "size": 482133 }
    ]
  }
}
```

```bash
curl -X POST https://gate.apitly.ru/api/queue \
  -H "Authorization: Bearer $MODER_TOKEN_AGENT" \
  -H "Content-Type: application/json" \
  -d @email.json
# -> 201 {"id":"<uuid>","status":"pending","scheduled_at":"2026-11-18 07:00:00","deduplicated":false}
```

Поля payload для email: обязателен только `to` (мин. один адрес).
Опциональны: `from`, `cc`, `bcc`, `subject`, `body`, `html`, `attachments`.
Для модератора полезны `subject` и `body`/`html` — они видны в превью.

### tags — свободные метки (без структуры)

Необязательный массив строк. Сервис **не валидирует** формат и **не фильтрует** по ним —
принимает и хранит как есть.

```json
"tags": [
  "audience:seg-ent-ru:Enterprise · РФ",
  "template:tpl-enterprise-ru:Enterprise · RU",
  "subject:subj-enterprise-ru:Темы · Enterprise",
  "priority:high"
]
```

Любая строка допустима (в т.ч. без двоеточий). Показываются в карточке записи.
Фильтрация по тегам появится позже.


Что важно знать агенту:

- **idempotency_key** — уникальный на задачу. Повтор с тем же ключом не создаёт дубль,
  возвращает существующий `id` с `deduplicated: true` (защита от ретраев).
- **scheduled_at** — необязательно, ISO-8601 (лучше с зоной). Не указано = asap.
  Хранится в UTC; воркер не возьмёт раньше времени (модер может одобрить заранее).

## Как агенту мониторить отклонения

```bash
# 1) По id: статус + причина отказа
curl -H "Authorization: Bearer $MODER_TOKEN_AGENT" \
  https://gate.apitly.ru/api/queue/<id>
# status="rejected" -> поле rejection_reason содержит причину

# 2) Все свои отклонённые
curl -H "Authorization: Bearer $MODER_TOKEN_AGENT" \
  "https://gate.apitly.ru/api/queue?agent_name=sales-bot&status=rejected&limit=50"

# 3) Всё, что требует внимания (отклонено + ошибки применения)
curl -H "Authorization: Bearer $MODER_TOKEN_AGENT" \
  "https://gate.apitly.ru/api/queue?agent_name=sales-bot&status=archive"
```

Цикл агента: периодически запрашивать `status=rejected` (и `failed`) по своему
`agent_name`, читать `rejection_reason`, исправлять и отправлять заново с **новым**
`idempotency_key` (старый уже занят).

## Плановое время и сегмент аудитории (iter 003)

### scheduled_at — когда выполнять

Необязательное поле верхнего уровня (не в payload). NULL/отсутствует = «как можно скорее».
Принимается ISO-8601; в БД хранится в UTC, отдаётся и в UTC, и в поясе модератора.

```json
{"scheduled_at": "2026-11-18T10:00:00+03:00", ...}
```

Воркер берёт `approved` только там, где `scheduled_at IS NULL OR scheduled_at <= NOW()`.
Модер может одобрить заранее — уйдёт по расписанию.

Фильтры списка: `schedule=today|overdue|future|asap|all` (по умолчанию в UI — today).
«Просрочено» = плановое в прошлом, а действие ещё живо (pending/approved/failed).



## Удаление записи

```bash
DELETE /api/queue/<id>
Authorization: Bearer $MODER_TOKEN_AGENT   # или MODER_TOKEN_MODER
```

Только статус `pending`. **Hard delete**: запись удаляется вместе со всей историей
(`moderation_events`) — pending-письма как аудит ценности не несут.

Атомарность: `SELECT ... FOR UPDATE` + `DELETE ... WHERE id=? AND status='pending'` —
если запись параллельно одобрили, вернётся 409, а не удаление (защита от гонки с воркером).

| Код | Когда | Поле `error` |
|---|---|---|
| 200 | удалено | — (`{"id":"...","deleted":true}`) |
| 400 | id не UUID | `invalid_id` |
| 401 | нет/неверный токен | `unauthorized` |
| 403 | роль devops | `forbidden` |
| 404 | нет такой записи | `not_found` |
| 409 | статус не pending | `conflict` |

## HTTP vs HTTPS (важно для агентов)

API работает **только по HTTPS**. Запрос на `http://` получит `308` с JSON-телом:

```json
{"error":"use_https","message":"API is HTTPS-only. Use https://gate.apitly.ru/api/queue instead of http://. Example: curl https://gate.apitly.ru/api/queue -H 'Authorization: Bearer <token>'"}
```

Не пустой ответ — читайте тело. Всегда используйте `https://` (curl без `-L` не последует
за редиректом, а тело редиректа может быть пустым у других сервисов).

## Частые ошибки API и что они значат

| Код | error | Причина / что делать |
|---|---|---|
| 401 | `unauthorized` | Нет/неверный токен. Добавьте `Authorization: Bearer <token>` |
| 403 | `forbidden` | Роль токена не подходит (например devops для approve) |
| 404 | `not_found` | Нет такой записи/эндпоинта; в тексте — id и список известных эндпоинтов |
| 400 | `invalid_id` | id не UUID; в тексте пример формата |
| 422 | `missing_param` | Не хватает параметра (например `agent_name` для роли agent) |
| 422 | `validation` | Поле не прошло валидацию (тип, длина, формат даты) |
| 409 | `conflict` | Запись уже обработана / не тот статус для операции |
| 404 | `not_found` | Запрос не на тот HTTP-метод/путь — в тексте список известных эндпоинтов |

Проверить доступные методы: `curl -X OPTIONS https://gate.apitly.ru/api/queue`.
