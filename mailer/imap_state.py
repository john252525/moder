#!/usr/bin/env python3
"""Poll IMAP INBOX for all sender accounts, write imap.json to state volume."""
import imaplib
import json
import os
import re
import time
from pathlib import Path

ACCOUNTS = json.loads(os.environ.get('MAILER_ACCOUNTS', '{}') or '{}')
STATE_FILE = os.environ.get('MAILER_STATE_FILE', '/data/state.json')
STATE_DIR = Path(STATE_FILE).parent
OUT = STATE_DIR / 'imap.json'
POLL = int(os.environ.get('IMAP_POLL_SECONDS', '60'))


def imap_host(smtp_host: str) -> str:
    return 'imap.corp.apitly.ru' if 'corp' in smtp_host else 'imap.mail.ru'


def check(addr: str, acc: dict) -> dict:
    h = imap_host(acc.get('host', ''))
    try:
        M = imaplib.IMAP4_SSL(h, 993, timeout=10)
        M.login(acc['user'], acc['pass'])
        _typ, data = M.status('INBOX', '(MESSAGES UNSEEN)')
        M.logout()
        s = data[0].decode() if data else ''
        m = re.search(r'MESSAGES\s+(\d+)', s)
        u = re.search(r'UNSEEN\s+(\d+)', s)
        return {'from': addr, 'imap': h,
                'messages': int(m.group(1)) if m else None,
                'unseen': int(u.group(1)) if u else None,
                'error': None}
    except Exception as e:
        return {'from': addr, 'imap': h, 'messages': None, 'unseen': None,
                'error': f'{type(e).__name__}: {e}'}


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
