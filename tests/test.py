#!/usr/bin/env python3
"""End-to-end tests for Hello, run against a throwaway copy. Usage: python3 tests/test.py"""
import base64, http.cookiejar, io, json, os, re, shutil, signal, subprocess, tempfile, time, urllib.error, urllib.parse, urllib.request
from pathlib import Path

SRC = (Path(__file__).resolve().parent.parent / "hello.php").read_text()
PORT = 8878
BASE = f"http://127.0.0.1:{PORT}/hello.php"
PW = "a-long-test-password"
# a 1x1 JPEG
JPEG = "/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA="
failures = []

def check(name, ok):
    print(("ok   " if ok else "FAIL ") + name)
    if not ok:
        failures.append(name)

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a):
        return None

class Client:
    def __init__(self):
        self.o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect)
        self.csrf = ""
    def raw(self, url, data=None, headers=None):
        try:
            with self.o.open(urllib.request.Request(url, data=data, headers=headers or {}), timeout=30) as r:
                return r.status, r.read(), r.headers
        except urllib.error.HTTPError as e:
            return e.code, e.read(), e.headers
    def page(self, query=""):
        html = self.raw(BASE + query)[1].decode()
        m = re.search(r'(?:data-csrf="|name="csrf" value=")([0-9a-f]+)"', html)
        if m:
            self.csrf = m.group(1)
        return html
    def login(self, password):
        self.page()
        data = urllib.parse.urlencode(dict(csrf=self.csrf, do="login", password=password)).encode()
        return self.raw(BASE, data)[0] == 302 and 'id="app"' in self.page()
    def api(self, what, csrf=None, **body):
        s, b, _ = self.raw(f"{BASE}?api={what}", json.dumps(body).encode(), {"X-CSRF-Token": self.csrf if csrf is None else csrf, "Content-Type": "application/json"})
        return s, json.loads(b)

tmp = Path(tempfile.mkdtemp(prefix="hello-test-"))
script = tmp / "hello.php"
script.write_text(SRC)
srv = subprocess.Popen(["php", "-d", "opcache.enable=0", "-S", f"127.0.0.1:{PORT}", "-t", str(tmp)],
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)
try:
    time.sleep(0.8)
    check("no password: setup screen", "Set a password first" in Client().page())
    script.write_text(SRC.replace("const PASSWORD = '';", f"const PASSWORD = '{PW}';", 1))
    o = Client()
    check("signed out: api refused", o.api("save", csrf="x", name="A")[0] == 401)
    check("wrong password refused", not o.login("password"))
    check("owner signs in", o.login(PW))
    check("csrf token required", o.api("save", csrf="nope", name="A")[0] == 403)
    check("name required", o.api("save", name=" ")[0] == 400)
    check("script links refused", o.api("save", name="A", website="javascript:alert(1)")[0] == 400 and o.api("save", name="A", links="data:text/html,x")[0] == 400)
    check("bad phone and email refused", o.api("save", name="A", phone="call me")[0] == 400 and o.api("save", name="A", email="nope")[0] == 400)
    check("non-JPEG photo refused", o.api("save", name="A", photo=base64.b64encode(b"<?php echo 1;").decode())[0] == 400)
    s, r = o.api("save", name="Asha <Mir>", title="Designer", company="Chinar; Co", phone="+91 98765 43210", whatsapp="+91 98765 43210",
                 email="asha@example.com", website="example.com", about="Line one\nLine two", links="instagram.com/asha\nexample.org/work", photo=JPEG)
    check("card made with a readable link name", s == 200 and r["slug"] == "asha-mir")
    v = Client()
    s, b, h = v.raw(BASE + "?asha-mir")
    check("visitor sees the card without a cookie", s == 200 and b"Save contact" in b and "Set-Cookie" not in h)
    check("card text is escaped", b"Asha &lt;Mir&gt;" in b and b"<Mir>" not in b)
    check("tel, WhatsApp and QR", b"tel:+919876543210" in b and b"wa.me/919876543210" in b and b'aria-label="QR code"' in b)
    s, b, h = v.raw(BASE + "?asha-mir&vcf=1")
    card = b.decode().replace("\r\n ", "")
    check("contact file", h["Content-Type"].startswith("text/vcard") and "FN:Asha <Mir>" in card and "ORG:Chinar\\; Co" in card and "NOTE:Line one\\nLine two" in card and "PHOTO;" in card)
    check("contact file lines are folded", all(len(l) <= 76 for l in b.decode().split("\r\n")))
    s, b, h = v.raw(BASE + "?asha-mir&qr=1")
    check("QR download", s == 200 and b.startswith(b"<svg") and "attachment" in h["Content-Disposition"])
    check("link with tracking added still works", v.raw(BASE + "?asha-mir&fbclid=123")[0] == 200)
    check("unknown card is 404", v.raw(BASE + "?nobody")[0] == 404)
    check("data folder reveals nothing", v.raw(f"http://127.0.0.1:{PORT}/hello-data/c-asha-mir.php")[1] == b"")
    check("same name gets a number", o.api("save", name="Asha Mir")[1]["slug"] == "asha-mir-2")
    check("chosen link name cannot be taken", o.api("save", name="X", slug="asha-mir")[0] == 409)
    check("login is never a card", o.api("save", name="Login")[1]["slug"] == "login-card")
    s, r = o.api("save", was="asha-mir", slug="asha", name="Asha Mir", photo="keep", dark=True)
    s, b, h = v.raw(BASE + "?asha")
    check("rename keeps the photo, old link stops", b"data:image/jpeg" in b and b'data-theme="dark"' in b and v.raw(BASE + "?asha-mir")[0] == 404)
    o.api("delete", was="asha")
    check("delete", v.raw(BASE + "?asha")[0] == 404)
    o.api("delete", was="../monitors")
    for _ in range(7):
        Client().login("wrong password here")
    check("lockout survives new cookies", not Client().login(PW))
finally:
    os.killpg(srv.pid, signal.SIGTERM)
    shutil.rmtree(tmp, ignore_errors=True)

print(f"\n{len(failures)} failed" + "".join("\n  " + f for f in failures))
raise SystemExit(1 if failures else 0)
