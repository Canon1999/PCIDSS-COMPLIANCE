#!/usr/bin/env python3
"""Optional real Chromium browser checks. No screenshots/traces of credentials."""
import argparse
import json
from pathlib import Path
from evaluation_http import totp

def run(args):
    from playwright.sync_api import sync_playwright, expect
    fixture = json.loads(Path(args.fixture).read_text())
    account = fixture["accounts"]["local"]
    base = "http://127.0.0.1:8765"
    checks = []
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        context = browser.new_context(viewport={"width": 1280, "height": 800})
        page = context.new_page()
        page.goto(base + "/login")
        page.get_by_label("Email address").fill(account["email"])
        page.get_by_label("Password", exact=True).fill(account["password"])
        page.get_by_role("button", name="Sign in").click()
        expect(page).to_have_url(base + "/mfa/challenge")
        page.get_by_label("Code", exact=True).fill(totp(account["seed"]))
        page.get_by_role("button", name="Sign in").click()
        expect(page).to_have_url(base + "/dashboard")
        checks.append("BROWSER-01 real rendered login and MFA")
        page.get_by_role("link", name="Assessments", exact=True).click()
        expect(page.get_by_text("Synthetic local assessment 1", exact=True)).to_be_visible()
        expect(page.get_by_text("Synthetic foreign assessment 1", exact=True)).to_have_count(0)
        checks.append("BROWSER-02 navigation and tenant visibility")
        page.set_viewport_size({"width": 390, "height": 844})
        page.goto(base + "/account")
        expect(page.get_by_label("Display name")).to_be_visible()
        page.get_by_label("Display name").fill("Evaluation profile")
        page.get_by_role("button", name="Save profile").click()
        expect(page.get_by_label("Display name")).to_have_value("Evaluation profile")
        checks.append("BROWSER-03 mobile viewport profile form")
        context.close()
        browser.close()
    return {"revision": args.revision, "checks": [{"id": c, "status": "passed"} for c in checks],
            "limitations": ["Chromium only", "Not a WCAG conformance or human usability assessment"]}

if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--fixture", required=True)
    parser.add_argument("--output", required=True)
    parser.add_argument("--revision", required=True)
    args = parser.parse_args()
    try:
        result = run(args)
        Path(args.output).write_text(json.dumps(result, indent=2) + "\n")
        print("Browser evaluation passed; redacted JSON written.")
    except Exception as exc:
        print("Browser evaluation failed: " + type(exc).__name__)
        raise SystemExit(1)
