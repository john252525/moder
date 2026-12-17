#!/usr/bin/env python3
"""Poll IMAP INBOX for all sender accounts, write imap.json to state volume.

Пишет по каждому ящику: messages/unseen (счётчики) + unseen_list (заголовки
непрочитанных: uid/from/subject/date). Чтение — через BODY.PEEK, флаг \\Seen
не ставится, счётчик непрочитанных не сбивается.
"""
import json
import os
import sys
import time
from pathlib import Path

# runpy (deploy/run_with_env.py) не кладёт каталог скрипта в sys.path — делаем сами.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from imap_util import imap_host, list_unseen  # noqa: E402

ACCOUNTS = json.loads(os.environ.get('MAILER_ACCOUNTS', '{}') or '{}')
STATE_FILE = os.environ.get('MAILER_STATE_FILE', '/data/state.json')
STATE_DIR = Path(STATE_FILE).parent
OUT = STATE_DIR / 'imap.json'
POLL = int(os.environ.get('IMAP_POLL_SECONDS', '60'))
# Сколько непрочитанных заголовков тянуть на ящик (счётчик — полный, список — ограничен).
UNSEEN_LIMIT = int(os.environ.get('IMAP_UNSEEN_LIST_LIMIT', '50'))


def check(addr: str, acc: dict) -> dict:
    import imaplib
    import re
    h = imap_host(acc.get('host', ''))
    try:
        M = imaplib.IMAP4_SSL(h, 993, timeout=10)
        M.login(acc['user'], acc['pass'])
        _typ, data = M.status('INBOX', '(MESSAGES UNSEEN)')
        M.logout()
        s = data[0].decode() if data else ''
        m = re.search(r'MESSAGES\s+(\d+)', s)
        u = re.search(r'UNSEEN\s+(\d+)', s)
        unseen_list = []
        try:
            unseen_list = list_unseen(acc, limit=UNSEEN_LIMIT)
        except Exception as e:
            print(f'unseen_list {addr}: {type(e).__name__}: {e}', flush=True)
        return {'from': addr, 'imap': h,
                'messages': int(m.group(1)) if m else None,
                'unseen': int(u.group(1)) if u else None,
                'unseen_list': unseen_list,
                'error': None}
    except Exception as e:
        return {'from': addr, 'imap': h, 'messages': None, 'unseen': None,
                'unseen_list': [], 'error': f'{type(e).__name__}: {e}'}


def main() -> None:
    print(f'imap poller: {len(ACCOUNTS)} accounts, {POLL}s interval', flush=True)
    while True:
        data = [check(a, c) for a, c in ACCOUNTS.items()]
        try:
            STATE_DIR.mkdir(parents=True, exist_ok=True)
            OUT.write_text(json.dumps({
                'checked_at': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
                'accounts': data,
            }, ensure_ascii=False, indent=1))
            ok = sum(1 for x in data if x['error'] is None)
            print(f'wrote {OUT} ({ok}/{len(data)} ok)', flush=True)
        except OSError as e:
            print(f'cannot write {OUT}: {e}', flush=True)
        time.sleep(POLL)


if __name__ == '__main__':
    main()
