#!/usr/bin/env python3
"""Общие IMAP-хелперы для imapcheck и imapd (только stdlib).

ВАЖНО: читаем через BODY.PEEK[...] — это НЕ помечает письма прочитанными
(в отличие от RFC822/BODY[], которые сбрасывают флаг \\Seen и портят счётчик).
"""
from __future__ import annotations

import email
import imaplib
from email.header import decode_header, make_header
from typing import Any


def imap_host(smtp_host: str) -> str:
    """SMTP-хост -> парный IMAP-хост (та же логика, что была в imap_state)."""
    return 'imap.corp.apitly.ru' if 'corp' in smtp_host else 'imap.mail.ru'


def _dec(raw: bytes | str | None) -> str:
    """MIME-декодирование заголовка в human-readable строку."""
    if raw is None:
        return ''
    if isinstance(raw, bytes):
        try:
            raw = raw.decode('utf-8', 'replace')
        except Exception:
            raw = str(raw)
    try:
        return str(make_header(decode_header(raw)))
    except Exception:
        return raw


def _uid_from_data(data: list[bytes | None], keyword: bytes) -> list[str]:
    """imaplib возвращает UID-ы вперемешку с b'LIST'/'UID' — вычленяем числа."""
    out: list[str] = []
    for line in data or []:
        if not line:
            continue
        s = line.decode('utf-8', 'replace') if isinstance(line, bytes) else str(line)
        parts = s.split()
        if len(parts) >= 2 and parts[0].upper() == keyword.decode():
            out.append(parts[1])
    return out


def list_unseen(acc: dict, limit: int = 50) -> list[dict[str, Any]]:
    """Список заголовков НЕПРОЧИТАННЫХ (\\Seen не выставлен = UNSEEN).

    Возвращает по каждому: uid, from, subject, date. Читает только заголовки (peek).
    """
    h = imap_host(acc.get('host', ''))
    M = imaplib.IMAP4_SSL(h, 993, timeout=15)
    try:
        M.login(acc['user'], acc['pass'])
        M.select('INBOX', readonly=True)
        typ, data = M.uid('SEARCH', None, 'UNSEEN')
        uids: list[str] = []
        if typ == 'OK' and data and data[0]:
            uids = data[0].decode('utf-8', 'replace').split()
        # Последние limit писем (свежие в конце списка).
        uids = uids[-limit:] if limit and len(uids) > limit else uids
        res: list[dict[str, Any]] = []
        for uid in reversed(uids):  # новые сверху
            typ, d = M.uid('FETCH', uid,
                           '(BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE)])')
            raw = b''
            if d:
                for chunk in d:
                    if isinstance(chunk, tuple) and len(chunk) >= 2:
                        raw = chunk[1]
                        break
            msg = email.message_from_bytes(raw) if raw else None
            res.append({
                'uid': uid,
                'from': _dec(msg.get('From')) if msg else '',
                'subject': _dec(msg.get('Subject')) if msg else '',
                'date': _dec(msg.get('Date')) if msg else '',
            })
        return res
    finally:
        try:
            M.logout()
        except Exception:
            pass


def fetch_message(acc: dict, uid: str) -> dict[str, Any]:
    """Полное письмо по UID (peek, не помечает прочитанным).

    Возвращает from/subject/date/body (text) + html (если есть html-часть).
    """
    h = imap_host(acc.get('host', ''))
    M = imaplib.IMAP4_SSL(h, 993, timeout=20)
    try:
        M.login(acc['user'], acc['pass'])
        M.select('INBOX', readonly=True)
        typ, d = M.uid('FETCH', uid, '(BODY.PEEK[])')
        raw = b''
        if d:
            for chunk in d:
                if isinstance(chunk, tuple) and len(chunk) >= 2:
                    raw = chunk[1]
                    break
        if not raw:
            return {'uid': uid, 'from': '', 'subject': '', 'date': '',
                    'body': '', 'html': '', 'error': 'empty'}
        msg = email.message_from_bytes(raw)
        text_parts: list[str] = []
        html_parts: list[str] = []
        if msg.is_multipart():
            for part in msg.walk():
                ctype = part.get_content_type()
                disp = (part.get('Content-Disposition') or '')
                if 'attachment' in disp.lower():
                    continue
                if ctype == 'text/plain':
                    payload = part.get_payload(decode=True) or b''
                    text_parts.append(_decode_payload(part, payload))
                elif ctype == 'text/html':
                    payload = part.get_payload(decode=True) or b''
                    html_parts.append(_decode_payload(part, payload))
        else:
            payload = msg.get_payload(decode=True) or b''
            ctype = msg.get_content_type()
            if ctype == 'text/html':
                html_parts.append(_decode_payload(msg, payload))
            else:
                text_parts.append(_decode_payload(msg, payload))
        return {
            'uid': uid,
            'from': _dec(msg.get('From')),
            'subject': _dec(msg.get('Subject')),
            'date': _dec(msg.get('Date')),
            'body': '\n\n'.join(p for p in text_parts if p).strip(),
            'html': '\n'.join(html_parts).strip(),
        }
    finally:
        try:
            M.logout()
        except Exception:
            pass


def _decode_payload(part: Any, payload: bytes) -> str:
    charset = part.get_content_charset() or 'utf-8'
    try:
        return payload.decode(charset, 'replace')
    except Exception:
        try:
            return payload.decode('utf-8', 'replace')
        except Exception:
            return str(payload)
