# Iteration 019 — глобальное окно отправки

Date: 2026-12-06
Commit: <sha при коммите>

## Goal
Закрыть «полуночный» риск: MAILER_WINDOW действует всегда, не только в spread.

## Changes
- mailer/mailer.py: in_window() — окно для всех режимов, поддержка окна через полночь; seconds_until_window() — после конца окна ждём до завтрашнего старта.
- BACKLOG.md: убраны закрытые пункты (окно, per-from). DECISIONS.md: ADR-013. STATE.md: Done iter 019.

## Tests
- MAILER_WINDOW=09:00-10:00 в batch вне окна (MSK 17:26) -> "outside send window, sleeping 900s" (раньше слал сразу).
- Возврат 09:00-18:00 -> внутри окна, idling.
- ast mailer.py ok.

## Notes / next
- Окно 09-18 MSK. Для ночной отправки по явной команде — отдельный флаг, не сейчас.
