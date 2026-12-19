#!/usr/bin/env python3
"""Sun Tzu as a Service, revived.

A Python 3 rewrite of gszathmari/suntzu-generator (2015): a word-level Markov
chain trained on Lionel Giles' 1910 translation of The Art of War that makes
up new, plausible-sounding "quotes". Same endpoints as the original API, plus
a portrait for the TRMNL screen.
"""
import json
import os
import random
import re
import time
from collections import defaultdict
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

HERE = os.path.dirname(os.path.abspath(__file__))
CORPUS_FILE = os.path.join(HERE, "data", "artofwar.txt")
PORTRAIT_FILE = os.path.join(HERE, "data", "portrait.png")
ORDER = 2
END = re.compile(r"[.!?]$")


def load_corpus():
    lines = []
    with open(CORPUS_FILE, encoding="utf-8") as f:
        for line in f:
            line = re.sub(r"^\s*Sun Tzu said:\s*", "", line).strip()
            line = re.sub(r"\(\d+\)\s*", "", line)  # drop "(1)" list markers
            if line:
                lines.append(line)
    return lines


LINES = load_corpus()
CORPUS_TEXT = " ".join(LINES)
CHAIN = defaultdict(list)
STARTS = []
for _line in LINES:
    words = _line.split()
    for i in range(len(words) - ORDER):
        key = tuple(words[i : i + ORDER])
        CHAIN[key].append(words[i + ORDER])
        if i == 0 or END.search(words[i - 1]):
            if words[i][:1].isupper():
                STARTS.append(key)


def _walk(max_len):
    key = random.choice(STARTS)
    out = list(key)
    while True:
        text = " ".join(out)
        if len(text) > max_len:
            return None
        if END.search(out[-1]) and len(text) >= 50:
            return text
        nxt = CHAIN.get(tuple(out[-ORDER:]))
        if not nxt:
            return None
        out.append(random.choice(nxt))


def fake_quote(max_len=250):
    """A sentence or two that Sun Tzu never wrote (verbatim lines are rejected)."""
    for _ in range(500):
        q = _walk(max_len)
        if q and q not in CORPUS_TEXT and q.count("(") == q.count(")") and q.count('"') % 2 == 0:
            return q[0].upper() + q[1:]
    return "All warfare is based on deception."


def response(max_len):
    return {
        "quote": fake_quote(max_len),
        "author": "Sun Tzu",
        "source": "The Art of War (probably not)",
        "timestamp": int(time.time()),
    }


class Handler(BaseHTTPRequestHandler):
    server_version = "SunTzuAsAService/2.0"

    def _send(self, status, body, ctype, cache="no-store"):
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Access-Control-Allow-Origin", "*")
        self.send_header("Cache-Control", cache)
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def do_GET(self):
        path = self.path.split("?", 1)[0].rstrip("/") or "/"
        if path == "/v1/getquote":
            body = json.dumps(response(250)).encode()
            self._send(200, body, "application/json")
        elif path == "/v1/gettweet":
            body = json.dumps(response(140)).encode()
            self._send(200, body, "application/json")
        elif path in ("/healthcheck", "/v1/healthcheck"):
            self._send(200, b"OK\n", "text/plain")
        elif path == "/portrait.png":
            with open(PORTRAIT_FILE, "rb") as f:
                self._send(200, f.read(), "image/png", "public, max-age=86400")
        else:
            self._send(404, b"Not found\n", "text/plain")

    do_HEAD = do_GET

    def log_message(self, fmt, *args):
        if os.environ.get("ACCESS_LOG"):
            super().log_message(fmt, *args)


if __name__ == "__main__":
    port = int(os.environ.get("PORT", "8080"))
    print(f"Sun Tzu as a Service on :{port} ({len(LINES)} lines, {len(CHAIN)} states)", flush=True)
    ThreadingHTTPServer(("", port), Handler).serve_forever()
