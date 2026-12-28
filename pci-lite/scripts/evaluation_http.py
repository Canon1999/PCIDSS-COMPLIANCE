#!/usr/bin/env python3
"""Loopback-only, disposable HTTP checks. Never log response bodies, cookies or factors."""
import argparse
import base64
import copy
import hashlib
import hmac
import http.cookiejar
import json
import math
import statistics
import struct
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from html.parser import HTMLParser
from pathlib import Path


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class TokenParser(HTMLParser):
    token = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "input" and attrs.get("name") == "_token":
            self.token = attrs.get("value")


def require(condition, label):
    if not condition:
        raise RuntimeError(label)


def totp(seed, step=None):
    step = int(time.time()) // 30 if step is None else step
    digest = hmac.new(base64.b32decode(seed), struct.pack(">Q", step), hashlib.sha1).digest()
    offset = digest[-1] & 15
    return f"{(struct.unpack('>I', digest[offset:offset + 4])[0] & 0x7fffffff) % 1000000:06d}"


class Client:
    def __init__(self, base):
        self.base = base
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}),
                                                  NoRedirect(), urllib.request.HTTPCookieProcessor(self.jar))

    def request(self, path, data=None, expected=200):
        require(path.startswith("/") and not path.startswith("//"), "invalid local path")
        request = urllib.request.Request(self.base + path,
                                         data=urllib.parse.urlencode(data).encode() if data is not None else None)
        start = time.perf_counter()
        try:
            response = self.opener.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            status, headers, body = response.code, response.headers, response.read()
        elapsed = (time.perf_counter() - start) * 1000
        require(status in (expected if isinstance(expected, tuple) else (expected,)),
                f"{path}: expected {expected}, received {status}")
        return headers, body.decode("utf-8", errors="replace"), elapsed

    def token(self, path):
        _, body, _ = self.request(path)
        parser = TokenParser()
        parser.feed(body)
        require(bool(parser.token), f"{path}: missing CSRF input")
        return parser.token

    def location(self, headers, path):
        require(urllib.parse.urlparse(headers.get("Location", "")).path == path,
                f"expected redirect to {path}")

    def password(self, account):
        token = self.token("/login")
        headers, _, _ = self.request("/login", {"_token": token, "email": account["email"],
                                                "password": account["password"]}, 302)
        self.location(headers, "/mfa/challenge")
        self.location(self.request("/dashboard", expected=302)[0], "/login")
        return self.token("/mfa/challenge")

    def verify(self, token, code):
        return self.request("/mfa/challenge", {"_token": token, "method": "totp", "code": code}, 302)[0]


def run(args):
    fixture = json.loads(Path(args.fixture).read_text())
    local, foreign = fixture["accounts"]["local"], fixture["accounts"]["foreign"]
    client = Client(args.base)
    replay = Client(args.base)
    other = Client(args.base)
    cases = []

    def passed(case):
        cases.append({"id": case, "status": "passed"})
        print(case + " passed", flush=True)

    client.location(client.request("/dashboard", expected=302)[0], "/login")
    client.request("/login", {"email": local["email"], "password": local["password"]}, 419)
    passed("HTTP-01 guest and real CSRF")
    login_token = client.password(local)
    replay_token = replay.password(local)
    other_token = other.password(foreign)
    passed("HTTP-02 password-only denied")
    code = totp(local["seed"])
    if args.race:
        # Requires independent PHP workers and a shared cache / database. Both requests start together.
        from threading import Barrier
        barrier = Barrier(2)
        def attempt(c, token):
            barrier.wait(timeout=5)
            return urllib.parse.urlparse(c.verify(token, code).get("Location", "")).path
        with ThreadPoolExecutor(max_workers=2) as pool:
            first = pool.submit(attempt, client, login_token)
            second = pool.submit(attempt, replay, replay_token)
            results = [first.result(), second.result()]
        require(results.count("/dashboard") == 1, "MFA race: exactly one session must authenticate")
        if results[1] == "/dashboard":
            client, replay = replay, client
        passed("HTTP-03R concurrent MFA single consumption")
    else:
        client.location(client.verify(login_token, code), "/dashboard")
        replay.verify(replay_token, code)
        passed("HTTP-03 sequential MFA replay attempt")
    replay.location(replay.request("/dashboard", expected=302)[0], "/login")
    other.location(other.verify(other_token, totp(foreign["seed"])), "/dashboard")
    headers, body, _ = client.request("/dashboard")
    require("no-store" in headers.get("Cache-Control", ""), "dashboard caching")
    cookie = next((c for c in client.jar if c.name == fixture["session_cookie"]), None)
    require(cookie is not None and any(k.lower() == "httponly" for k in cookie._rest), "session HttpOnly")
    require(any(k.lower() == "samesite" and str(v).lower() in ("lax", "strict")
                for k, v in cookie._rest.items()), "session SameSite")
    passed("HTTP-04 private dashboard and cookie flags")
    _, body, _ = client.request("/assessments")
    require("Synthetic local assessment" in body and "Synthetic foreign assessment" not in body,
            "assessment list isolation")
    client.request(f"/assessments/{foreign['assessment']}", expected=404)
    client.request(f"/reports/{foreign['assessment']}/csv", expected=404)
    other.request(f"/assessments/{local['assessment']}", expected=404)
    other.request(f"/administration/access/{foreign['institution']}", expected=403)
    passed("HTTP-05 cross-tenant and role denials")
    client.request("/account/profile", {"name": "Rejected change"}, 419)
    _, body, _ = client.request("/account")
    require("Rejected change" not in body, "CSRF request changed profile")
    passed("HTTP-06 authenticated CSRF")
    samples = [client.request("/dashboard")[2] for _ in range(args.samples)]
    samples.sort()
    p95 = samples[math.ceil(.95 * len(samples)) - 1]
    metrics = {"sample_count": len(samples), "median_ms": round(statistics.median(samples), 2),
               "p95_ms": round(p95, 2), "max_ms": round(max(samples), 2),
               "assessments_per_tenant": fixture["assessments_per_tenant"],
               "scope": "single authenticated user, sequential loopback GET /dashboard"}
    if args.p95_budget_ms:
        require(p95 <= args.p95_budget_ms, "dashboard p95 budget exceeded")
    token = client.token("/account")
    old_session = Client(args.base)
    for old_cookie in client.jar:
        old_session.jar.set_cookie(copy.copy(old_cookie))
    client.location(client.request("/logout", {"_token": token}, 302)[0], "/login")
    client.location(client.request("/dashboard", expected=302)[0], "/login")
    old_session.location(old_session.request("/dashboard", expected=302)[0], "/login")
    passed("HTTP-07 logout and old cookie replay")
    return {"checks": cases, "performance": metrics, "race_requested": args.race,
            "revision": args.revision, "limitations": ["HTTP only; not TLS or browser rendering",
                "No production database or network performance claim"]}


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--base", default="http://127.0.0.1:8765")
    parser.add_argument("--fixture", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--samples", type=int, default=20, choices=range(5, 201))
    parser.add_argument("--p95-budget-ms", type=float, default=0)
    parser.add_argument("--revision", required=True)
    parser.add_argument("--race", action="store_true")
    args = parser.parse_args()
    url = urllib.parse.urlparse(args.base)
    require(url.scheme == "http" and url.hostname == "127.0.0.1" and url.port and not
            (url.username or url.password or url.path or url.query or url.fragment), "loopback URL required")
    require(args.p95_budget_ms >= 0, "non-negative budget required")
    try:
        result = run(args)
        Path(args.output).write_text(json.dumps(result, indent=2) + "\n")
        print("Evaluation completed; redacted JSON written.")
    except Exception as exc:
        # Never emit arbitrary server response bodies, HTTP headers or exception context.
        print("Evaluation failed: " + (str(exc) if isinstance(exc, RuntimeError) else type(exc).__name__))
        raise SystemExit(1)
