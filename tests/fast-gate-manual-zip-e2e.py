#!/usr/bin/env python3
"""Manual ZIP replacement through the real wp-admin UI (docs/manual-zip-update.md).

WordPress deletes the old plugin directory before it places the new one. The
plugin cannot protect that gap; the site operator must block visitors first.
This drives the documented procedure on the disposable Apache/WordPress
lifecycle site and checks its preconditions, that the block covers direct URLs,
recovery from a failed replacement, and that protection is back BEFORE the
block is lifted. Visitors come from a second container with another address.
"""
import json
import os
import subprocess
import sys
import time
import urllib.request
import zipfile

BASE = "http://127.0.0.1:8096"
SETTINGS = BASE + "/wp-admin/admin.php?page=esp-settings"
SECTION = "#esp-fast-gate"
MAIN = "easy-slug-protect/easy-slug-protect.php"
ROOT = "/var/www/html"
SYNC = "/tmp/esp-fg-manual"
TEXT = "FG-CI-PROTECTED-TEXT"
CONTAINER = os.environ.get("ESP_FG_CI_CONTAINER", "")
OUTSIDE = CONTAINER + "-outside"
MEDIA = "/wp-content/uploads/fg-life-protected.jpg"
UNMANAGED = "upload type outside ESP"
# Anonymous answers of a protected site. The codes are exact, so that an error
# page or a failed connection never passes as "denied".
READY = {
    "front": 200, "page": 302, "page by ID": 301, "REST item": 403, "REST list": 200,
    "search": 200, "feed": 200, "login": 200, "ajax": 400, "xmlrpc": 405,
    "protected media": 403, "protected media query": 404, "public media": 200,
    "missing media": 404, UNMANAGED: 200, "core file": 200, "plugin file": 200,
    "gate script": 403, "ledger": 403, "keys": 403,
}
# New files are in place, but nothing has verified them yet.
UNVERIFIED = dict(READY, **dict.fromkeys((
    "front", "page", "page by ID", "REST item", "REST list", "search", "feed",
    "protected media", "protected media query", "public media"), 503))
VISIT = r"""
$in = json_decode(stream_get_contents(STDIN), true); $out = [];
foreach ($in['urls'] as $name => $path) {
    $c = curl_init($in['base'] . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => ['Host: 127.0.0.1:8096']]);
    $body = curl_exec($c); // false also when the transfer breaks after the headers
    $out[$name] = ['code' => $body === false ? 0 : curl_getinfo($c, CURLINFO_RESPONSE_CODE),
        'text' => strpos((string)$body, $in['text']) !== false,
        'jpeg' => strncmp((string)$body, "\xff\xd8\xff", 3) === 0];
}
echo json_encode($out);
"""
checks = 0


def check(ok, message):
    global checks
    if not ok:
        raise RuntimeError("Manual ZIP E2E: " + message)
    checks += 1


def build(source, target):
    """The same version number with different code, like any test build."""
    with zipfile.ZipFile(source) as original, zipfile.ZipFile(target, "w") as out:
        for entry in original.infolist():
            data = original.read(entry)
            if entry.filename == MAIN:
                data = data.rstrip() + b"\n// Disposable CI rebuild of the same version.\n"
            out.writestr(entry, data)


def docker(*args, stdin=None):
    done = subprocess.run(["docker", *args], input=stdin, capture_output=True, text=True)
    if done.returncode:
        raise RuntimeError("docker " + args[0] + " failed: " + done.stderr[-300:])
    return done.stdout.strip()


def address(field):
    return docker("inspect", "-f", "{{range .NetworkSettings.Networks}}{{." + field + "}}{{end}}",
                  CONTAINER)


def fixture(action):
    with urllib.request.urlopen(BASE + "/?esp_fg_ci_manual=" + action, timeout=60) as reply:
        return json.loads(reply.read())


class Site:
    def __init__(self):
        self.original = docker("exec", CONTAINER, "cat", ROOT + "/.htaccess") + "\n"
        self.urls = {}

    def block(self, enabled):
        # Require ip is inherited below uploads/. A RewriteRule here is not:
        # uploads/.htaccess has its own rewrite rules, which replace it.
        # Loopback stays allowed for Fast Gate's own HTTP verification.
        rule = "<RequireAny>\nRequire ip 127.0.0.1 ::1 " + address("Gateway") + "\n</RequireAny>\n"
        docker("exec", "-i", CONTAINER, "tee", ROOT + "/.htaccess",
               stdin=(rule if enabled else "") + self.original)

    def visit(self, outside):
        """Anonymous requests, from outside or from an address the block allows."""
        base = "http://" + address("IPAddress") + ":8096" if outside else BASE
        return json.loads(docker("exec", "-i", OUTSIDE if outside else CONTAINER, "php", "-r", VISIT,
                                 stdin=json.dumps({"base": base, "text": TEXT, "urls": self.urls})))

    def expect(self, when, codes, outside, text=(), jpeg=()):
        expected = {name: {"code": code, "text": name in text, "jpeg": name in jpeg}
                    for name, code in codes.items()}
        seen = self.visit(outside)
        check(seen == expected, when + ": unexpected answers " + json.dumps(
            {name: seen.get(name) for name in {**expected, **seen} if seen.get(name) != expected.get(name)}))

    def assert_blocked(self, when):
        self.expect(when, dict.fromkeys(self.urls, 403), outside=True)

    def assert_protected(self, when, outside):
        self.expect(when, READY, outside, text=[UNMANAGED], jpeg=["public media"])


def gate(page, action, expected):
    page.goto(SETTINGS, wait_until="domcontentloaded")
    form = 'form:has(input[value="esp_fast_gate_' + action + '"]) input[type="submit"]'
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.locator(SECTION).locator(form).click()
    text = page.locator(SECTION).inner_text()
    check("操作が完了しました。" in text and "状態: " + expected in text, "Fast Gate " + action)


def upload(page, archive):
    page.goto(BASE + "/wp-admin/plugin-install.php?tab=upload", wait_until="domcontentloaded")
    page.set_input_files("#pluginzip", archive)
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.click("#install-plugin-submit")


def overwrite(page, mode):
    """Confirm "Replace current with uploaded" and stop or fail inside Core's gap."""
    link = page.locator("a.update-from-upload-overwrite")
    check(link.count() == 1, "Core offers to replace the running plugin")
    docker("exec", CONTAINER, "sh", "-eu", "-c",
           "mkdir -p {0}; rm -f {0}/*; echo {1} > {0}/mode; chown -R www-data {0}".format(SYNC, mode))
    page.evaluate("url => { window.location.href = url; }", link.get_attribute("href"))


def finished(page):
    """Core still refreshes update data and deletes the uploaded ZIP after its result text."""
    page.wait_for_url(lambda url: "overwrite=" in url, wait_until="load")


def wait_for(condition, message):
    for _ in range(600):
        if condition():
            return
        time.sleep(.1)
    raise RuntimeError("Manual ZIP E2E: timed out: " + message)


def exists(path):
    return subprocess.run(["docker", "exec", CONTAINER, "test", "-e", path]).returncode == 0


def audit(page):
    """Re-run the read-only inspection from its button and return the stored result."""
    page.goto(SETTINGS, wait_until="domcontentloaded")
    with page.expect_navigation(wait_until="domcontentloaded"):
        page.locator("#esp-daily-audit button[type=submit]").click()
    return page.locator("#esp-daily-audit").inner_text()


def audited(page, when):
    text = audit(page)
    check("点検コード: なし" in text and "管理ルールのファイル照合: 正常" in text and
          "未確認" not in text, when + ": inspection finds nothing wrong " + text)


def verified_again(page, site, when):
    """The operator's checklist while the block is still in force."""
    page.goto(SETTINGS, wait_until="domcontentloaded")
    now = fixture("status")
    check(now["enabled"] and now["loaded"] and now["runtime"] == "READY" and now["rewrite_current"],
          when + ": active, verified and current Rewrite " + json.dumps(now))
    # The deleted upload must not leave an orphaned index row (#85). A kept
    # upload may still wait for its rebuild; "prepare" below settles it.
    check(not now["index"]["orphan"] and not now["maintenance"],
          when + ": no orphaned index row or maintenance file is left " + json.dumps(now))
    audited(page, when + ", WordPress route")
    site.assert_protected(when + ", WordPress route", outside=False)
    gate(page, "prepare", "準備完了")
    gate(page, "enable", "稼働中")
    audited(page, when + ", Fast Gate")
    site.assert_protected(when + ", Fast Gate", outside=False)


def run(archive):
    from playwright.sync_api import sync_playwright
    site = Site()
    page_id = fixture("setup")["page"]
    check(page_id > 0, "protected page fixture")
    site.urls = {
        "front": "/", "page": "/fg-test-secret/", "page by ID": "/?page_id=%d" % page_id,
        "REST item": "/wp-json/wp/v2/pages/%d" % page_id,
        "REST list": "/?rest_route=/wp/v2/pages", "search": "/?s=protected", "feed": "/feed/",
        "login": "/wp-login.php", "ajax": "/wp-admin/admin-ajax.php", "xmlrpc": "/xmlrpc.php",
        "protected media": MEDIA, "protected media query": "/index.php?esp-media=fg-life-protected.jpg",
        "public media": "/wp-content/uploads/fg-life-public.jpg",
        "missing media": "/wp-content/uploads/esp-missing-probe.jpg",
        UNMANAGED: "/wp-content/uploads/fg-ci-unlisted.m4a",
        "core file": "/wp-includes/js/jquery/jquery.min.js",
        "plugin file": "/wp-content/plugins/easy-slug-protect/front/esp-styles.css",
        "gate script": "/wp-content/plugins/easy-slug-protect/gate/fast-gate.php",
        "ledger": "/wp-content/esp-fast-gate-v2/gate-ledger.sqlite",
        "keys": "/wp-content/esp-fast-gate-v2/keys.php",
    }
    docker("run", "--detach", "--rm", "--name", OUTSIDE, "esp-fast-gate-apache-ci", "sleep", "infinity")
    try:
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(headless=True)
            page = browser.new_context(locale="ja-JP").new_page()
            page.set_default_timeout(60000)
            page.set_default_navigation_timeout(120000)
            page.goto(BASE + "/wp-login.php", wait_until="domcontentloaded")
            page.fill("#user_login", "fg-ci")
            page.fill("#user_pass", "disposable-CI-only")
            with page.expect_navigation(wait_until="domcontentloaded"):
                page.click("#wp-submit")

            # 1. Precondition: a running Fast Gate refuses the ZIP untouched.
            gate(page, "enable", "稼働中")
            member = browser.new_context().request
            check(member.get(BASE + "/?esp_fg_ci_auth=session").ok, "visitor signed in before the update")
            before = fixture("status")
            upload(page, archive)
            check("高速ゲートを管理画面から無効化した後" in page.locator("#wpbody-content").inner_text() and
                  page.locator("a.update-from-upload-overwrite").count() == 0,
                  "running Fast Gate must be disabled before a manual replacement")
            check(fixture("status") == before and before["serving"] and not before["index"]["blocked"],
                  "refused ZIP changes neither files, state nor media index " + json.dumps(before))
            site.assert_protected("before the update", outside=True)

            # 2. Block, then disable. The unmanaged upload type proves that the
            # block itself, not ESP, is what covers every direct URL.
            check(site.visit(outside=True)[UNMANAGED]["text"], "unmanaged type needs a block")
            site.block(True)
            site.assert_blocked("before replacing")
            gate(page, "disable", "準備完了")
            # An older build whose managed Rewrite lacked one media extension.
            docker("exec", CONTAINER, "sed", "-i", "s/|avif|/|/", ROOT + "/wp-content/uploads/.htaccess")
            check("rewrite_mismatch" in audit(page), "inspection reports the outdated Rewrite")

            # 3. Replace, stopped where WordPress has already deleted the plugin.
            upload(page, archive)
            overwrite(page, "pause")
            wait_for(lambda: exists(SYNC + "/paused"), "Core reached the replacement gap")
            gap = fixture("status")
            check(gap["on_disk"] is None and not gap["loaded"] and not gap["maintenance"],
                  "Core has no plugin and no maintenance mode in the gap " + json.dumps(gap))
            seen = site.visit(outside=False)
            check(seen["page"]["code"] == 200 and seen["page"]["text"] and seen["REST item"]["text"],
                  "without the block this gap is readable; it is why the block is mandatory")
            site.assert_blocked("while files are being replaced")
            docker("exec", CONTAINER, "touch", SYNC + "/continue")
            finished(page)
            after = fixture("status")
            check(after["on_disk"] != before["on_disk"] and after["runtime"] == "VERIFY_REQUIRED",
                  "same-version replacement is not trusted until verified " + json.dumps(after))
            site.expect("replaced but unverified", UNVERIFIED, outside=False, text=[UNMANAGED])

            # 4. Protection is back before the block is lifted, and after.
            verified_again(page, site, "after replacing")
            site.assert_blocked("until the operator lifts the block")
            site.block(False)
            site.assert_protected("after lifting the block", outside=True)
            image = member.get(BASE + MEDIA)
            check(image.ok and image.body()[:3] == b"\xff\xd8\xff", "earlier visitor session still works")

            # 5. The replacement fails after the old files are gone.
            site.block(True)
            gate(page, "disable", "準備完了")
            upload(page, archive)
            overwrite(page, "fail")
            finished(page)
            check("Injected failure" in page.locator("#wpbody-content").inner_text() and
                  fixture("status")["on_disk"] is None, "failed replacement left no plugin files")
            site.assert_blocked("after a failed replacement")
            # Core drops a plugin whose files are missing from the active list.
            page.goto(BASE + "/wp-admin/plugins.php", wait_until="domcontentloaded")
            upload(page, archive)
            back = fixture("status")
            check(back["on_disk"] == after["on_disk"] and not back["enabled"] and
                  site.visit(outside=False)["page"]["text"],
                  "restored files alone do not restore protection " + json.dumps(back))
            page.goto(BASE + "/wp-admin/plugins.php", wait_until="domcontentloaded")
            with page.expect_navigation(wait_until="domcontentloaded"):
                page.click("#activate-easy-slug-protect")
            verified_again(page, site, "after recovery")
            site.assert_blocked("until the recovery is confirmed")
            site.block(False)
            site.assert_protected("after recovery without the block", outside=True)
            gate(page, "disable", "準備完了")
            browser.close()
    finally:
        site.block(False)
        subprocess.run(["docker", "rm", "-f", OUTSIDE], capture_output=True)
    check(fixture("teardown")["removed"], "fixture removed")
    print("FG_MANUAL_ZIP_REPLACEMENT " + json.dumps({
        "checks_passed": checks, "refused_while_running": "passed", "blocked_gap": "passed",
        "same_version_reverified": "passed", "failed_replacement_recovery": "passed"}), flush=True)


if __name__ == "__main__":
    if sys.argv[1] == "build":
        build(sys.argv[2], sys.argv[3])
    elif sys.argv[1] == "run":
        run(sys.argv[2])
    else:
        raise SystemExit("Expected build or run")
