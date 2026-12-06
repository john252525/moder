# Iteration 020 — домен gate, сырые статусы, теги в колонках, светлая тема, редактирование, фильтр по датам

Date: 2026-12-06
Commit: <sha>

## Goal
Семь доработок по запросу: домен, сырой вывод, необязательные title/reason, теги в колонках как единый источник, светлая тема, редактирование карточки, фильтр по датам.

## Changes
- .env/README/API.md: moder.apitly.ru -> gate.apitly.ru; deploy/gate.apitly.ru.caddy (Caddy вне папки).
- core.php/api.php: str_opt; title/reason необязательны.
- ui.php: тип/статус — сырые строки из БД (цвет сохранён).
- Теги: api.php пишет только tag1..3 (payload без tags); item_to_array отдаёт tags[]; render_tags_line(tags); список/карточка/stats/SPA — из колонок. Бэкфилл 105/105, payload очищен.
- Светлая тема: [data-theme=light], кнопка, localStorage, inline head-script.
- Редактирование: GET /item/{id}/edit, POST /item/{id}/update, все колонки + payload JSON.
- Фильтр дат: date_from/date_to в build_filters (created_at, пояс модератора) и в форме.

## Tests
- API date_from/date_to: 105 в диапазоне, 0 для 2099.
- Теги: создание -> tag1..3, payload без tags; API tags[]; карточка/список/stats рендерят из колонок.
- edit/update: title/status/tag1/reviewed_by/payload обновились в БД; 302.
- Тема: data-theme=light, кнопка, moder-theme в HTML.
- title/reason необязательны (создана запись без них).
- Все страницы 200, /health ok.

## Notes / next
- Системный Caddy переименовать вручную (deploy/gate.apitly.ru.caddy). Хост под OOM-риском.
