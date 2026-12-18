#!/usr/bin/env python3
"""Send a signed ARN event to the plugin, as ARN would (pool-api.yaml, "Signing").

    python3 tools/send_event.py --base http://localhost:8090/index.php/jua/arn \\
        --secret whsec_dev --type job.accepted --submission 1 \\
        --name "Siti Rahma" --email siti@example.ac.id

Prints the HTTP status and the body. --bad-signature signs with another secret;
--print only prints the event and its headers. Standard library only.
"""

from __future__ import annotations

import argparse
import hashlib
import hmac
import json
import sys
import time
import urllib.error
import urllib.request
import uuid


def event(args: argparse.Namespace) -> dict:
    data: dict = {}
    if args.type in ("job.funded", "job.accepted"):
        data["reviewer"] = {
            "reviewer_id": args.reviewer_id,
            "name": args.name,
            "orcid": args.orcid,
            "email": args.email,
        }
        if args.type == "job.funded":
            data["round"] = args.round
    elif args.type == "job.cancelled":
        data.update(reason="editor", refunded=True, reposted=False)
    elif args.type == "job.expired":
        data["round"] = args.round
    if args.submission is not None and args.type.startswith("job."):
        data["external_ref"] = str(args.submission)
    return {
        "id": args.event_id,
        "type": args.type,
        "created_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "job_id": args.job_id,
        "data": data,
    }


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    p.add_argument("--base", required=True, help="the base URL the journal gave ARN")
    p.add_argument("--journal-id", default="00000000-0000-4000-8000-000000000001", help="ARN's journal id")
    p.add_argument("--secret", required=True)
    p.add_argument("--type", default="job.accepted")
    p.add_argument("--submission", help="the OJS submission id (external_ref)")
    p.add_argument("--job-id", default=str(uuid.uuid4()))
    p.add_argument("--event-id", default="evt_" + uuid.uuid4().hex[:20])
    p.add_argument("--reviewer-id", default=str(uuid.uuid4()))
    p.add_argument("--name", default="Siti Rahma")
    p.add_argument("--email", default="siti.rahma@example.ac.id")
    p.add_argument("--orcid", default="0000-0002-1825-0097")
    p.add_argument("--round", type=int, default=1)
    p.add_argument("--bad-signature", action="store_true")
    p.add_argument("--skew", type=int, default=0, help="seconds added to the timestamp")
    p.add_argument("--print", action="store_true")
    args = p.parse_args()

    body = json.dumps(event(args), separators=(",", ":")).encode()
    ts = str(int(time.time()) + args.skew)
    secret = "whsec_wrong" if args.bad_signature else args.secret
    sig = "v1=" + hmac.new(secret.encode(), ts.encode() + b"." + body, hashlib.sha256).hexdigest()
    headers = {
        "Content-Type": "application/json",
        "ARN-Event-Id": args.event_id,
        "ARN-Timestamp": ts,
        "ARN-Signature": sig,
    }
    url = f"{args.base.rstrip('/')}/pool/webhooks/{args.journal_id}"
    if args.print:
        print(url, json.dumps(headers, indent=1), body.decode(), sep="\n")
        return 0
    req = urllib.request.Request(url, data=body, headers=headers, method="POST")
    try:
        with urllib.request.urlopen(req, timeout=60) as resp:
            print(resp.status, resp.read().decode())
    except urllib.error.HTTPError as exc:
        print(exc.code, exc.read().decode())
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
