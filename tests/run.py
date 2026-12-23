"""Runs the tool against a stand-in for cPanel's command, real web servers with certificates, and an ntfy server.

NTFY=http://127.0.0.1:2586 uses a running ntfy. Without it a small stand-in receives the messages."""
import http.server
import json
import os
import pathlib
import ssl
import subprocess
import sys
import tempfile
import threading
import time
import urllib.request

TOOL = pathlib.Path(__file__).parent.parent / "cpanel-ntfy.php"
PHP = os.environ.get("PHP", "php")
failed = 0
received = []
seen = set()
status = {"code": 200}


class Quiet(http.server.BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass


class Site(Quiet):
    def do_GET(self):
        self.send_response(status["code"])
        self.end_headers()
        self.wfile.write(b"hello")


class Ntfy(Quiet):
    def do_POST(self):
        received.append(json.loads(self.rfile.read(int(self.headers["Content-Length"]))))
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b"{}")


def serve(handler, context=None):
    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), handler)
    server.handle_error = lambda *_: None  # a client that refuses the certificate hangs up
    if context:
        server.socket = context.wrap_socket(server.socket, server_side=True)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    return server.server_address[1]


def openssl(*arguments):
    subprocess.run(["openssl", *arguments], check=True, capture_output=True, cwd=home)


def certificate(name, days):
    openssl("req", "-newkey", "rsa:2048", "-nodes", "-keyout", f"{name}.key", "-out", f"{name}.csr", "-subj", "/CN=localhost")
    (home / "san").write_text("subjectAltName=DNS:localhost")
    openssl("x509", "-req", "-in", f"{name}.csr", "-CA", "ca.pem", "-CAkey", "ca.key", "-CAcreateserial", "-days", str(days), "-extfile", "san", "-out", f"{name}.pem")
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(home / f"{name}.pem", home / f"{name}.key")
    return context


def tool(*arguments, code=0):
    env = {**os.environ, "HOME": str(home), "CPANEL_NTFY_UAPI": str(home / "uapi")}
    done = subprocess.run([PHP, "-d", f"curl.cainfo={home}/ca.pem", str(TOOL), *arguments], env=env, capture_output=True, text=True, timeout=60)
    if done.returncode != code:
        expect(f"{arguments}: code {code}", False, (done.returncode, done.stdout, done.stderr))
    return done


def news():
    """The messages since the last call, oldest first."""
    global received
    if not SERVER:
        new, received = received, []
        return new
    with urllib.request.urlopen(f"{SERVER}/{TOPIC}/json?poll=1&since=all") as answer:
        new = [m for m in map(json.loads, answer.read().splitlines()) if m["event"] == "message" and m["id"] not in seen]
    seen.update(m["id"] for m in new)
    return new


def expect(name, good, detail=""):
    global failed
    print(("ok   " if good else "FAIL ") + name, "" if good else detail)
    failed += not good


def settings(**changes):
    values = {"topic": f"{ADDRESS}/{TOPIC}", "sites": "", "language": "en", **changes}
    (home / ".cpanel-ntfy.ini").write_text("".join(f'{k} = "{v}"\n' if isinstance(v, str) else f"{k} = {v}\n" for k, v in values.items()))


def account(megabytes=100, files=1000, domains=("main.test", "shop.test")):
    answers = {
        "get_quota_info": {"megabytes_used": megabytes, "megabyte_limit": 1000, "inodes_used": files, "inode_limit": 10000},
        "list_domains": {"main_domain": domains[0], "addon_domains": list(domains[1:]), "sub_domains": ["old.main.test"], "parked_domains": []},
    }
    for name, data in answers.items():
        (home / name).write_text(json.dumps({"result": {"status": 1, "data": data}}))
    (home / "uapi").write_text(f'#!/bin/sh\ncat "{home}/$3"\n')
    (home / "uapi").chmod(0o755)


SERVER = os.environ.get("NTFY")
TOPIC = "cpanel-test"
with tempfile.TemporaryDirectory(dir=os.environ.get("TMPDIR")) as folder:
    home = pathlib.Path(folder)
    ADDRESS = SERVER or f"http://127.0.0.1:{serve(Ntfy)}"
    openssl("req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", "ca.key", "-out", "ca.pem", "-days", "30", "-subj", "/CN=Test CA")
    good = f"https://localhost:{serve(Site, certificate('good', 90))}/"
    ending = f"https://localhost:{serve(Site, certificate('ending', 5))}/"
    openssl("req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", "self.key", "-out", "self.pem", "-days", "90", "-subj", "/CN=localhost")
    own = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    own.load_cert_chain(home / "self.pem", home / "self.key")
    selfsigned = f"https://localhost:{serve(Site, own)}/"
    account()

    # Setting up
    done = tool(code=2)
    expect("without settings it says what to do", "cpanel-ntfy.php setup" in done.stderr, done.stderr)
    done = tool("setup")
    ini = home / ".cpanel-ntfy.ini"
    expect("setup writes a private file", ini.stat().st_mode & 0o777 == 0o600 and "https://ntfy.sh/cpanel-" in ini.read_text(), ini.read_text())
    expect("setup never overwrites", "already there" in tool("setup", code=2).stderr)
    settings(topic="https://ntfy.sh/")
    expect("a topic without a name is refused", "full address" in tool(code=2).stderr)

    # The account's own domains
    settings()
    done = tool("check", "--dry-run")
    expect("every domain of the account is opened", "main.test is down" in done.stdout and "shop.test is down" in done.stdout and "old.main" not in done.stdout, done.stdout)
    expect("a dry run sends nothing", news() == [])

    # Quiet when all is well
    settings(sites=good)
    tool("test")
    message = news()[0]
    expect("test message", message["title"] == "Alerts work" and good in message["message"], message)
    done = tool()
    expect("nothing wrong, nothing sent, nothing printed", news() == [] and done.stdout == "" and done.stderr == "", done)

    # Space
    account(megabytes=870)
    tool()
    messages = news()
    expect("disk at 87%", len(messages) == 1 and messages[0]["title"] == "Disk space: 87% used" and "870 MB of 1000 MB" in messages[0]["message"] and messages[0]["priority"] == 4, messages)
    tool()
    expect("the same problem is said once", news() == [])
    account(megabytes=960, files=9000)
    tool()
    messages = {m["title"]: m["priority"] for m in news()}
    expect("worse: said again, louder", messages == {"Disk space: 96% used": 5, "Number of files: 90% used": 4}, messages)
    account()
    tool()
    messages = [m["title"] for m in news()]
    expect("solved", messages == ["Solved: Disk space: 96% used", "Solved: Number of files: 90% used"], messages)

    # A site that falls and comes back
    status["code"] = 503
    tool()
    expect("one failed check is not an outage", news() == [])
    tool()
    messages = news()
    expect("two are", len(messages) == 1 and messages[0]["title"].endswith("is down") and "HTTP 503" in messages[0]["message"] and messages[0]["click"] == good, messages)
    status["code"] = 200
    tool()
    messages = news()
    expect("back", len(messages) == 1 and messages[0]["title"].startswith("Solved: localhost"), messages)

    # Certificates
    settings(sites=f"{good}, {ending}, {selfsigned}")
    tool()
    messages = sorted(m["title"].split("/")[-1].split(": ", 1)[-1] + "|" + m["message"] for m in news())
    expect("a certificate near its end, and one browsers refuse", len(messages) == 2 and messages[0].startswith(("certificate ends soon (days left: 4)", "certificate ends soon (days left: 5)")) and "certificate problem" in messages[1] and "warning" in messages[1], messages)

    # PHP errors
    settings(sites=good)
    tool()
    news()
    log = home / "public_html" / "shop" / "error_log"
    log.parent.mkdir(parents=True)
    log.write_text("[01-Dec-2026 10:00:00 UTC] PHP Fatal error:  Uncaught Error: an old one\n")
    tool()
    expect("what was in the log before is not news", news() == [])
    with log.open("a") as file:
        file.write("[23-Dec-2026 10:00:00 UTC] PHP Warning:  Undefined variable $a\n" + "".join(f"[23-Dec-2026 10:00:0{i} UTC] PHP Fatal error:  Uncaught Error: Call to undefined function price{i}()\n" for i in range(3)))
    tool()
    messages = news()
    expect("three new fatal errors, one message", len(messages) == 1 and messages[0]["title"] == "shop: new PHP errors (3)" and "price2" in messages[0]["message"] and "Warning" not in messages[0]["message"], messages)
    log.write_text("")
    tool()
    expect("an emptied log is not an error", news() == [])

    # Arabic
    settings(sites=good, language="ar")
    account(megabytes=990)
    tool()
    messages = news()
    expect("Arabic", messages[0]["title"] == "المساحة: مستخدم 99%" and "990 ميجابايت من 1000 ميجابايت" in messages[0]["message"], messages)
    account()
    tool()
    message = news()[0]
    expect("Arabic, solved", message["title"] == "انتهت المشكلة: المساحة: مستخدم 99%" and message["message"].startswith("استمرت"), message)
    for seconds, words in {150: "دقيقتين", 200: "3 دقائق", 1250: "20 دقيقة", 3700: "ساعة ودقيقة", 7300: "ساعتين ودقيقة", 11 * 3600 + 5: "11 ساعة"}.items():
        account(megabytes=990)
        tool()
        news()
        memory = home / ".cpanel-ntfy.json"
        memory.write_text(json.dumps({**json.loads(memory.read_text()), "problems": {"disk": {**json.loads(memory.read_text())["problems"]["disk"], "since": time.time_ns() // 10**9 - seconds}}}))
        account()
        tool()
        message = news()[0]["message"]
        expect(f"Arabic, {seconds} seconds", message == f"استمرت {words}.", message)

    # Cron jobs
    settings(sites=good)
    done = tool("run", "--name", "backup", "--", "/bin/sh", "-c", "echo saved")
    expect("a job that works: its output stays, no message", done.stdout == "saved\n" and news() == [], done.stdout)
    done = tool("run", "--name", "backup", "--", "/bin/sh", "-c", "echo start; echo 'mysqldump: Access denied \xff' >&2; exit 3", code=3)
    messages = news()
    expect("a job that fails", len(messages) == 1 and messages[0]["title"] == "Cron job failed: backup" and "code 3" in messages[0]["message"] and "Access denied" in messages[0]["message"], messages)

    # ntfy away
    settings(sites=good, topic="http://127.0.0.1:9/x")
    account(megabytes=990)
    expect("ntfy does not answer", "did not take the alert" in tool(code=2).stderr)
    settings(sites=good)
    tool()
    expect("the alert is not lost: it goes out at the next check", [m["title"] for m in news()] == ["Disk space: 99% used"])

sys.exit(1 if failed else 0)
