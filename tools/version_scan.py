#!/usr/bin/env python3
"""Which OJS versions do Indonesian journals run?

Takes journal homepages from the OpenAlex sources API (country ID, type
journal), fetches each one, and reads the generator meta tag that OJS writes:
<meta name="generator" content="Open Journal Systems 3.3.0.13">.
Prints the count per minor version. Standard library only.

    python3 tools/version_scan.py --sample 600 --workers 32
"""

from __future__ import annotations

import argparse
import collections
import concurrent.futures
import json
import re
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request

OPENALEX = "https://api.openalex.org/sources"
UA = "arn-ojs-version-scan/1.0 (+https://reviewer.aksara.science)"
META = re.compile(rb"<meta[^>]+name=[\"']generator[\"'][^>]*>", re.I)
CONTENT = re.compile(rb"content=[\"']([^\"']*)[\"']", re.I)
OJS = re.compile(r"Open Journal Systems\s+(\d+)\.(\d+)(?:\.(\d+))?", re.I)


def homepages(limit: int, seed: int) -> list[str]:
    """Homepage URLs of a random sample of Indonesian journals, from OpenAlex."""
    urls: list[str] = []
    for page in range(1, (limit + 199) // 200 + 1):
        query = urllib.parse.urlencode(
            {
                "filter": "country_code:ID,type:journal",
                "select": "id,homepage_url",
                "sample": limit,
                "seed": seed,
                "per-page": 200,
                "page": page,
            }
        )
        try:
            with urllib.request.urlopen(
                urllib.request.Request(f"{OPENALEX}?{query}", headers={"User-Agent": UA}),
                timeout=30,
            ) as resp:
                results = json.load(resp)["results"]
        except urllib.error.HTTPError as exc:
            # OpenAlex without a key has a small shared daily budget
            print(f"OpenAlex stopped at {len(urls)} homepages: {exc}", file=sys.stderr)
            break
        urls += [r["homepage_url"] for r in results if r.get("homepage_url")]
        if not results:
            break
    return urls


def version(url: str, timeout: float) -> str:
    """'3.3', '3.4', ... for OJS; 'not OJS' or 'unreachable' otherwise."""
    ctx = ssl.create_default_context()
    ctx.check_hostname = False  # many journal sites have broken certificates
    ctx.verify_mode = ssl.CERT_NONE
    try:
        req = urllib.request.Request(url, headers={"User-Agent": UA})
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as resp:
            body = resp.read(300_000)
    except Exception:
        return "unreachable"
    for tag in META.findall(body):
        content = CONTENT.search(tag)
        if not content:
            continue
        found = OJS.search(content.group(1).decode("utf-8", "replace"))
        if found:
            return f"{found.group(1)}.{found.group(2)}"
    return "not OJS"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--sample", type=int, default=600, help="journals to sample from OpenAlex")
    parser.add_argument("--workers", type=int, default=32)
    parser.add_argument("--timeout", type=float, default=15)
    parser.add_argument("--seed", type=int, default=1)
    args = parser.parse_args()

    sample = sorted(set(homepages(args.sample, args.seed)))
    print(f"OpenAlex: fetching {len(sample)} homepages", file=sys.stderr)

    counts: collections.Counter[str] = collections.Counter()
    with concurrent.futures.ThreadPoolExecutor(args.workers) as ex:
        for result in ex.map(lambda u: version(u, args.timeout), sample):
            counts[result] += 1

    ojs = {k: v for k, v in counts.items() if k[0].isdigit()}
    total_ojs = sum(ojs.values())
    print(f"\nFetched {len(sample)}; OJS {total_ojs}")
    for key in sorted(ojs, key=lambda k: tuple(int(p) for p in k.split("."))):
        print(f"  OJS {key:<6} {ojs[key]:>5}  {100 * ojs[key] / max(total_ojs, 1):5.1f}% of OJS")
    for key in ("not OJS", "unreachable"):
        print(f"  {key:<10} {counts[key]:>5}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
