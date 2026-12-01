# Agent instructions

> **Точка входа.** Прочитай это первым делом при старте сессии, до любых правок кода.

## Порядок чтения при старте

1. `docs/memory/PROJECT.md` — что за продукт и как устроен (медленная память)
2. `docs/memory/STATE.md` — где мы сейчас (быстрая память, **самое важное**)
3. `docs/memory/CONVENTIONS.md` — как здесь принято писать код
4. последние 2–3 файла из `docs/memory/iterations/` (по имени = по дате)

По необходимости: `DECISIONS.md` (почему так, а не иначе), `GLOSSARY.md` (термины), `BACKLOG.md` (что сознательно отложено).

## Правила

- **Не переизобретай.** Прежде чем предлагать архитектурное изменение — проверь `DECISIONS.md`.
- **Не «чини» отложенное.** Если это в `BACKLOG.md` как known issue — согласуй, прежде чем трогать.
- **Один источник правды.** «Где мы сейчас» живёт только в `STATE.md`, не дублируй его в `PROJECT.md`.
- **Ссылайся на код.** В iteration-файлах указывай конкретные файлы и функции.

## End of iteration checklist

1. Все тесты проходят (или явно описано, почему нет)
2. Обнови `docs/memory/STATE.md` — секции Done / In progress / Next / Blockers
3. Создай `docs/memory/iterations/YYYY-MM-DD-NNN-<slug>.md` по шаблону (см. `docs/memory/iterations/_TEMPLATE.md`)
4. Если было архитектурное решение — допиши ADR в `DECISIONS.md`
5. Если появился TODO/техдолг — допиши в `BACKLOG.md`
6. `git add -A && git commit -m "iter NNN: <summary>" && git push`

## Быстрый старт проекта

```bash
cp .env.example .env && chmod 600 .env   # заполнить секреты
docker compose up -d
curl http://127.0.0.1:39010/health
```

Полная документация — `README.md`. API — `www/app/API.md`.
