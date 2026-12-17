#!/usr/bin/env python3
"""IMAP on-demand message fetcher (ops, localhost only).

Зачем: imap_state.py знает только счётчики и заголовки непрочитанных (их кладёт в
imap.json, дёшево). Тело конкретного письма тянется по запросу через этот сервис.

  GET /health                              -> {"status":"ok","accounts":N}
  GET /message?from=<addr>&uid=<digits>    -> {uid,from,subject,date,body,html}

Авторизация: заголовок X-Auth = IMAP_HTTP_TOKEN (= MODER_TOKEN_OPS по умолчанию).
Слушает только 127.0.0.1. Чтение через BODY.PEEK — \\Seen не ставится.
"""
from __future__ import annotations

import json
import os
import sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

sys.path.insert(0, str(Path(__file__).resolve().parent))
from imap_util import fetch_message  # noqa: E402

ACCOUNTS = json.loads(os.environ.get('MAILER_ACCOUNTS', '{}') or '{}')
TOKEN = (os.environ.get('IMAP_HTTP_TOKEN') or os.environ.get('MODER_TOKEN_OPS') or '').strip()
HOST = os.environ.get('IMAP_HTTP_HOST', '127.0.0.1')
PORT = int(os.environ.get('IMAP_HTTP_PORT', '39012'))


class Handler(BaseHTTPRequestHandler):
    server_version = 'imapd/1'

    def log_message(self, fmt, *args):  # noqa: A003 - quiet-ish logs
        print('%s - %s' % (self.address_string(), fmt % args), flush=True)

    def _json(self, data, code: int = 200) -> None:
        body = json.dumps(data, ensure_ascii=False).encode('utf-8')
        self.send_response(code)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):  # noqa: N802
        u = urlparse(self.path)
        if u.path == '/health':
            self._json({'status': 'ok', 'accounts': len(ACCOUNTS)})
            return
        if TOKEN and self.headers.get('X-Auth', '') != TOKEN:
            self._json({'error': 'unauthorized'}, 401)
            return
        if u.path != '/message':
            self._json({'error': 'not_found'}, 404)
            return
        q = parse_qs(u.query)
        addr = (q.get('from') or [''])[0].strip()
        uid = (q.get('uid') or [''])[0].strip()
        if not addr or not uid.isdigit():
            self._json({'error': 'bad_request'}, 400)
            return
        acc = ACCOUNTS.get(addr)
        if not acc:
            self._json({'error': 'unknown_account'}, 404)
            return
        try:
            msg = fetch_message(acc, uid)
        except Exception as e:  # noqa: BLE001 - IMAP errors -> 502
            self._json({'error': 'imap', 'message': f'{type(e).__name__}: {e}'}, 502)
            return
        self._json(msg)


def main() -> None:
    srv = ThreadingHTTPServer((HOST, PORT), Handler)
    print(f'imapd on {HOST}:{PORT} accounts={len(ACCOUNTS)} auth={"on" if TOKEN else "off"}', flush=True)
    srv.serve_forever()


if __name__ == '__main__':
    main()
