# Перенос moder → новому серверу

Код — из GitHub. Отдельно переносятся `.env` (секреты) и дамп БД.

## 1. Предпосылки на новом сервере
- Docker Engine + compose plugin
- Caddy 2 (системный, для TLS/фронта)
- DNS: A-запись gate.apitly.ru -> IP нового сервера

## 2. Код
    git clone git@github.com:john252525/moder.git /opt/moder
    cd /opt/moder

## 3. Секреты (НЕ в git)
Скопировать `.env` со старого сервера в `/opt/moder/.env` (chmod 600).
Либо: `cp .env.example .env` и заполнить токены/пароли/MAILER_ACCOUNTS.

## 4. Данные БД
    docker compose up -d mysql
    # дождаться healthy
    docker exec -i moder-mysql-1 mysql -uroot -p"$MYSQL_ROOT_PASSWORD" < /path/to/dump.sql

Дамп: `mysqldump --single-transaction --routines --triggers --databases moder`.

## 5. Стек
    ./moder start        # или: docker compose up -d
    curl -s localhost:39010/health   # {"status":"ok"...}

## 6. Caddy
    cp deploy/gate.apitly.ru.caddy /etc/caddy/sites/gate.apitly.ru.caddy
    chown caddy:caddy /etc/caddy/sites/gate.apitly.ru.caddy
    systemctl reload caddy
    curl -s -o /dev/null -w "%{http_code}\n" https://gate.apitly.ru/health   # 200

## 7. Проверка
- /health = 200 (php+mysql ok)
- / = 401 без токена; логин модера -> список
- /phpmyadmin/ = 200
- mailer: docker logs moder-mailer-1 -> "starting ... dry_run=..."
  MAILER_DRY_RUN=0 в проде — проверить, что аккаунты подхватились.

## Важно
- `.env`, `backups/`, `mysql/`, `logs/` — gitignored, руками.
- Caddy-конфиг домена — в deploy/gate.apitly.ru.caddy.
- Порты nginx/phpmyadmin слушают только 127.0.0.1 (NGINX_PORT/PMA_PORT).
