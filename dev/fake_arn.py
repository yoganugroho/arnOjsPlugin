#!/usr/bin/env python3
"""A stand-in for ARN's pool API, for "Test connection" and polling in the dev stack.

    python3 dev/fake_arn.py --port 8095 --events dev/events.json

In the plugin settings use API URL http://host.docker.internal:8095/api/v1 and
key arnk_dev. Serves GET /api/v1/ping and GET /api/v1/connections/me/events
(the events in the JSON file, a list, after the `after` cursor). Standard
library only; never use it outside development.
"""

from __future__ import annotations

import argparse
import json
import pathlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

KEY = "arnk_dev"


def make_handler(events_file: pathlib.Path):
    class Handler(BaseHTTPRequestHandler):
        def _send(self, status: int, body: dict) -> None:
            raw = json.dumps(body).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(raw)))
            self.end_headers()
            self.wfile.write(raw)

        def do_GET(self) -> None:  # noqa: N802
            if self.headers.get("Authorization") != f"Bearer {KEY}":
                return self._send(401, {"code": "unauthorized", "message": "Bad key"})
            url = urlparse(self.path)
            if url.path == "/api/v1/ping":
                return self._send(200, {"journal_name": "Jurnal Uji ARN", "journal_country": "ID", "free_jobs_allowed": True})
            if url.path == "/api/v1/connections/me/events":
                query = parse_qs(url.query)
                after = (query.get("after") or [None])[0]
                limit = int((query.get("limit") or ["100"])[0])
                events = json.loads(events_file.read_text()) if events_file.exists() else []
                if after:
                    ids = [e["id"] for e in events]
                    events = events[ids.index(after) + 1 :] if after in ids else []
                return self._send(200, {"events": events[:limit], "has_more": len(events) > limit})
            return self._send(404, {"code": "not_found", "message": "Not found"})

    return Handler


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    p.add_argument("--port", type=int, default=8095)
    p.add_argument("--events", type=pathlib.Path, default=pathlib.Path("dev/events.json"))
    args = p.parse_args()
    ThreadingHTTPServer(("0.0.0.0", args.port), make_handler(args.events)).serve_forever()


if __name__ == "__main__":
    main()
