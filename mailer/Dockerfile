FROM python:3.13-slim

RUN useradd -u 10001 -m mailer && mkdir -p /data && chown mailer:mailer /data

WORKDIR /app
COPY mailer.py /app/mailer.py
COPY imap_state.py /app/imap_state.py
COPY imap_util.py /app/imap_util.py
COPY imap_httpd.py /app/imap_httpd.py

USER mailer

CMD ["python", "-u", "/app/mailer.py"]
