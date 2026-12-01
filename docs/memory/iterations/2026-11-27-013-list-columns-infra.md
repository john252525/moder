# Iteration 013 — колонки payload в списке + фиксы UI/инфры

Date: 2026-11-26..27
Commit: n/a (несколько коммитов)

## Goal
Удобство списка и устойчивость инфраструктуры.

## Changes
- ui(list): колонки tags/from/to/subject/body, горизонтальный скролл (width:auto,
  clip+ellipsis), body в модалке (клик не уводит в карточку — capture+stopImmediatePropagation).
- Убран hover-превью письма и его конфиг MODER_UI_EMAIL_HOVER.
- nginx: resolver 127.0.0.11 + fastcgi_pass $php_upstream — пересоздание php
  больше не даёт 502.
- docker-compose: mem_limit всем сервисам (php 320m, nginx 96m, pma 160m, mailer 128m).
  Причина: системный OOM убивал mysqld в петле, оставался сирота на ibdata1.

## Tests
- пересоздание php -> /health 200 без рестарта nginx; список рендерит все колонки;
  body-модалка открывается без навигации.
---
