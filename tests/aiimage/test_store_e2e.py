# -*- coding: utf-8 -*-
"""Armazenamento MinIO do AI Image de ponta a ponta, sem MinIO real nem MySQL.

  * MinIO simulado (este ficheiro): verifica as assinaturas AWS SigV4 (cabeçalho Authorization e URLs
    pré-assinados), x-amz-checksum-sha256 (objecto e partes), If-None-Match, multipart, CopyObject, Range,
    ListObjectsV2, versões/ciclo de vida e a API de administração (info, datausageinfo);
  * PK: api/aiimage_store.php real servido por `php -S` (tests/aiimage/store_router.php, índice num ficheiro);
  * agente: assets/aiimage/pkagent_objstore.py real.
Uso: python3 tests/aiimage/test_store_e2e.py   (código 0 = tudo ok)
"""
import base64
import hashlib
import hmac
import http.server
import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import threading
import time
import urllib.parse
import urllib.request
import xml.etree.ElementTree as ET

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
FAILS = []


def ok(c, msg):
    print(("OK   " if c else "FAIL ") + msg, flush=True)
    if not c:
        FAILS.append(msg)


def free_port():
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    p = s.getsockname()[1]
    s.close()
    return p


AK, SK, REGION = "pkagent", "minio-secret-XYZ-123", "us-east-1"
M = {"buckets": {}, "uploads": {}, "log": [], "fail_part": set(), "drop_get": set(), "tamper": set(), "lifecycle": {}, "versioning": {}, "only": None}
LOCK = threading.Lock()


def q(s):
    return urllib.parse.quote(s, safe="-_.~")


def sigkey(date):
    k = hmac.new(("AWS4" + SK).encode(), date.encode(), hashlib.sha256).digest()
    for x in (REGION, "s3", "aws4_request"):
        k = hmac.new(k, x.encode(), hashlib.sha256).digest()
    return k


class S3(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        pass

    def reply(self, code, body=b"", headers=None):
        if isinstance(body, str):
            body = body.encode()
        self.send_response(code)
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        self.send_header("Content-Length", str(len(body)) if self.command != "HEAD" or code != 200 else (headers or {}).get("Content-Length", str(len(body))))
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def err(self, code, c):
        self.reply(code, "<Error><Code>%s</Code><Message>%s</Message></Error>" % (c, c), {"Content-Type": "application/xml"})

    def auth(self, raw_path, query, body):
        """SigV4 (cabeçalho ou pré-assinado). Devolve None se válida, senão o código de erro."""
        pairs = urllib.parse.parse_qsl(query, keep_blank_values=True)
        qd = dict(pairs)
        if "X-Amz-Signature" in qd:
            amz, signed, payload = qd["X-Amz-Date"], qd["X-Amz-SignedHeaders"], "UNSIGNED-PAYLOAD"
            if time.mktime(time.strptime(amz, "%Y%m%dT%H%M%SZ")) - time.timezone + int(qd["X-Amz-Expires"]) < time.time():
                return "AccessDenied"
            if not qd["X-Amz-Credential"].startswith(AK + "/"):
                return "InvalidAccessKeyId"
            canq = "&".join("%s=%s" % (q(k), q(v)) for k, v in sorted(pairs) if k != "X-Amz-Signature")
            got = qd["X-Amz-Signature"]
        else:
            a = self.headers.get("Authorization") or ""
            if not a.startswith("AWS4-HMAC-SHA256 "):
                return "AccessDenied"
            f = dict(x.strip().split("=", 1) for x in a[17:].split(","))
            if not f["Credential"].startswith(AK + "/"):
                return "InvalidAccessKeyId"
            amz, signed, payload, got = self.headers["x-amz-date"], f["SignedHeaders"], self.headers["x-amz-content-sha256"], f["Signature"]
            if payload != "UNSIGNED-PAYLOAD" and hashlib.sha256(body).hexdigest() != payload:
                return "XAmzContentSHA256Mismatch"
            canq = "&".join("%s=%s" % (q(k), q(v)) for k, v in sorted(pairs))
        canh = "".join("%s:%s\n" % (h, " ".join((self.headers.get(h) or "").split())) for h in signed.split(";"))
        creq = "\n".join([self.command, raw_path, canq, canh, signed, payload])
        scope = "%s/%s/s3/aws4_request" % (amz[:8], REGION)
        sts = "\n".join(["AWS4-HMAC-SHA256", amz, scope, hashlib.sha256(creq.encode()).hexdigest()])
        want = hmac.new(sigkey(amz[:8]), sts.encode(), hashlib.sha256).hexdigest()
        return None if hmac.compare_digest(want, got) else "SignatureDoesNotMatch"

    def handle_any(self):
        raw_path, _, query = self.path.partition("?")
        n = int(self.headers.get("Content-Length") or 0)
        body = self.rfile.read(n) if n else b""
        path = urllib.parse.unquote(raw_path)
        qd = dict(urllib.parse.parse_qsl(query, keep_blank_values=True))
        ua = self.headers.get("User-Agent") or ""
        with LOCK:
            M["log"].append({"m": self.command, "path": path, "q": sorted(k for k in qd if not k.startswith("X-Amz")), "bytes": len(body),
                             "agent": "Python-urllib" in ua, "presigned": "X-Amz-Signature" in qd})
        if path == "/minio/health/live":
            return self.reply(200)
        e = self.auth(raw_path, query, body)
        if e:
            return self.err(403, e)
        if self.command == "DELETE":
            return self.err(405, "MethodNotAllowed")
        parts = path.lstrip("/").split("/", 1)
        b, key = parts[0], (parts[1] if len(parts) > 1 else "")
        if M["only"] and b != M["only"]:   # access key limitada a um bucket (como uma política MinIO só para esse bucket)
            return self.err(403, "AccessDenied")
        if path.startswith("/minio/admin/v3/"):
            what = path.rsplit("/", 1)[-1]
            if what == "info":
                return self.reply(200, json.dumps({"servers": [{"drives": [{"state": "ok", "totalspace": 4 * 10 ** 12, "usedspace": 10 ** 12, "availspace": 3 * 10 ** 12}] * 2}]}))
            return self.reply(200, json.dumps({"lastUpdate": "2026-12-17T10:00:00Z", "bucketsUsageInfo": {
                x: {"size": sum(len(o["data"]) for o in M["buckets"][x].values()), "objectsCount": len(M["buckets"][x])} for x in M["buckets"]}}))
        with LOCK:
            if b == "":
                return self.reply(200, "<ListAllMyBucketsResult><Buckets>%s</Buckets></ListAllMyBucketsResult>" % "".join(
                    "<Bucket><Name>%s</Name><CreationDate>2026-01-01T00:00:00Z</CreationDate></Bucket>" % x for x in M["buckets"]))
            if key == "":
                return self.bucket_op(b, qd, body)
            if b not in M["buckets"]:
                return self.err(404, "NoSuchBucket")
            objs = M["buckets"][b]
            if self.command == "POST" and "uploads" in qd:
                uid = hashlib.sha1(("%s%s%f" % (b, key, time.time())).encode()).hexdigest()
                M["uploads"][uid] = {"b": b, "k": key, "meta": self.meta(), "parts": {}, "algo": self.headers.get("x-amz-checksum-algorithm")}
                return self.reply(200, "<InitiateMultipartUploadResult><UploadId>%s</UploadId></InitiateMultipartUploadResult>" % uid)
            if self.command == "POST" and "uploadId" in qd:
                u = M["uploads"].get(qd["uploadId"])
                if not u:
                    return self.err(404, "NoSuchUpload")
                x = ET.fromstring(body)
                data = b""
                for p in x.findall("Part"):
                    num, et = int(p.find("PartNumber").text), p.find("ETag").text.strip('"')
                    pd = u["parts"].get(num)
                    cs = p.find("ChecksumSHA256")
                    if not pd or pd["etag"] != et or (u["algo"] and (cs is None or cs.text != pd["cs"])):
                        return self.err(400, "InvalidPart")
                    data += pd["data"]
                objs[key] = {"data": data, "meta": u["meta"], "etag": hashlib.md5(data).hexdigest() + "-%d" % len(u["parts"])}
                del M["uploads"][qd["uploadId"]]
                return self.reply(200, "<CompleteMultipartUploadResult><Key>%s</Key></CompleteMultipartUploadResult>" % key)
            if self.command == "PUT" and "partNumber" in qd:
                u = M["uploads"].get(qd.get("uploadId"))
                if not u:
                    return self.err(404, "NoSuchUpload")
                num = int(qd["partNumber"])
                if num in M["fail_part"]:
                    M["fail_part"].discard(num)
                    return self.err(500, "InternalError")
                cs = self.headers.get("x-amz-checksum-sha256")
                if u["algo"] and (not cs or base64.b64encode(hashlib.sha256(body).digest()).decode() != cs):
                    return self.err(400, "BadDigest")
                et = hashlib.md5(body).hexdigest()
                u["parts"][num] = {"data": body, "etag": et, "cs": cs}
                return self.reply(200, headers={"ETag": '"%s"' % et})
            if self.command == "PUT":
                if self.headers.get("If-None-Match") == "*" and key in objs:
                    return self.err(412, "PreconditionFailed")
                src = self.headers.get("x-amz-copy-source")
                if src:
                    sb, _, sk = urllib.parse.unquote(src).lstrip("/").partition("/")
                    so = M["buckets"].get(sb, {}).get(sk)
                    if not so:
                        return self.err(404, "NoSuchKey")
                    objs[key] = {"data": so["data"], "meta": self.meta(), "etag": so["etag"]}
                    return self.reply(200, "<CopyObjectResult><ETag>\"%s\"</ETag></CopyObjectResult>" % so["etag"])
                cs = self.headers.get("x-amz-checksum-sha256")
                if cs and base64.b64encode(hashlib.sha256(body).digest()).decode() != cs:
                    return self.err(400, "BadDigest")
                objs[key] = {"data": body, "meta": self.meta(), "etag": hashlib.md5(body).hexdigest()}
                return self.reply(200, headers={"ETag": '"%s"' % objs[key]["etag"]})
            o = objs.get(key)
            if not o:
                return self.err(404, "NoSuchKey")
            h = {"ETag": '"%s"' % o["etag"], "Content-Type": "application/octet-stream"}
            h.update(o["meta"])
            if self.command == "HEAD":
                h["Content-Length"] = str(len(o["data"]))
                return self.reply(200, b"", h)
            data = o["data"]
            if "%s/%s" % (b, key) in M["tamper"]:
                data = bytes([data[0] ^ 1]) + data[1:]
            rg = self.headers.get("Range")
            code, start = 200, 0
            if rg and rg.startswith("bytes="):
                start = int(rg[6:].split("-")[0])
                code = 206
                h["Content-Range"] = "bytes %d-%d/%d" % (start, len(data) - 1, len(data))
            chunk = data[start:]
            if "%s/%s" % (b, key) in M["drop_get"]:   # corta a ligação a meio (uma vez)
                M["drop_get"].discard("%s/%s" % (b, key))
                self.send_response(code)
                for k, v in h.items():
                    self.send_header(k, v)
                self.send_header("Content-Length", str(len(chunk)))
                self.end_headers()
                self.wfile.write(chunk[:len(chunk) // 2])
                self.wfile.flush()
                self.close_connection = True
                return
            return self.reply(code, chunk, h)

    def meta(self):
        return {k.lower(): v for k, v in self.headers.items() if k.lower().startswith("x-amz-meta-")}

    def bucket_op(self, b, qd, body):
        exists = b in M["buckets"]
        if self.command == "HEAD":
            return self.reply(200 if exists else 404)
        if self.command == "PUT" and "versioning" in qd:
            M["versioning"][b] = b"<Status>Enabled</Status>" in body
            return self.reply(200)
        if self.command == "PUT" and "lifecycle" in qd:
            if base64.b64encode(hashlib.md5(body).digest()).decode() != self.headers.get("Content-MD5", self.headers.get("content-md5")):
                return self.err(400, "InvalidDigest")
            M["lifecycle"][b] = body.decode()
            return self.reply(200)
        if self.command == "PUT":
            if exists:
                return self.err(409, "BucketAlreadyOwnedByYou")
            M["buckets"][b] = {}
            return self.reply(200)
        if not exists:
            return self.err(404, "NoSuchBucket")
        if "lifecycle" in qd:
            return self.reply(200, M["lifecycle"][b]) if b in M["lifecycle"] else self.err(404, "NoSuchLifecycleConfiguration")
        if "versioning" in qd:
            return self.reply(200, "<VersioningConfiguration>%s</VersioningConfiguration>" % ("<Status>Enabled</Status>" if M["versioning"].get(b) else ""))
        if qd.get("list-type") == "2":
            pre, dl, mx = qd.get("prefix", ""), qd.get("delimiter"), int(qd.get("max-keys", 1000))
            keys = sorted(k for k in M["buckets"][b] if k.startswith(pre))
            start = int(qd.get("continuation-token") or 0)
            files, folders = [], []
            for k in keys:
                rest = k[len(pre):]
                if dl and dl in rest:
                    f = pre + rest.split(dl, 1)[0] + dl
                    if f not in folders:
                        folders.append(f)
                else:
                    files.append(k)
            page = files[start:start + mx]
            more = start + mx < len(files)
            x = "".join("<Contents><Key>%s</Key><Size>%d</Size><ETag>\"%s\"</ETag></Contents>" % (k, len(M["buckets"][b][k]["data"]), M["buckets"][b][k]["etag"]) for k in page)
            x += "".join("<CommonPrefixes><Prefix>%s</Prefix></CommonPrefixes>" % f for f in (folders if not start else []))
            x += "<IsTruncated>%s</IsTruncated>" % ("true" if more else "false") + ("<NextContinuationToken>%d</NextContinuationToken>" % (start + mx) if more else "")
            return self.reply(200, "<ListBucketResult>%s</ListBucketResult>" % x)
        return self.err(400, "NotImplemented")

    do_GET = do_PUT = do_POST = do_HEAD = do_DELETE = handle_any


class TS(http.server.ThreadingHTTPServer):
    daemon_threads = True


def main():
    T = tempfile.mkdtemp(prefix="pk-store-")
    s3p, pkp = free_port(), free_port()
    srv = TS(("127.0.0.1", s3p), S3)
    threading.Thread(target=srv.serve_forever, daemon=True).start()
    st_dir = os.path.join(T, "pk")
    os.makedirs(st_dir)
    levels = {"": {"ai-raw": "write", "ai-datasets": "write", "ai-derived": "write", "ai-models": "write", "ai-experiments": "write"},
              "r-ro": {"ai-raw": "read", "ai-datasets": "read", "ai-derived": "read", "ai-models": "none", "ai-experiments": "read"}}
    with open(os.path.join(st_dir, "pk.json"), "w") as f:
        json.dump({"cfg": {"endpoint": "http://127.0.0.1:%d" % s3p, "access_key": AK, "region": REGION, "part_mb": 8, "url_ttl": 600,
                           "cache_gb": 1, "path_style": 1}, "secret": SK, "levels": levels}, f)
    php = subprocess.Popen(["php", "-S", "127.0.0.1:%d" % pkp, os.path.join(ROOT, "tests", "aiimage", "store_router.php")],
                           env=dict(os.environ, ST_DIR=st_dir), stdout=subprocess.DEVNULL, stderr=open(os.path.join(T, "php.log"), "w"))
    try:
        for _ in range(50):
            try:
                socket.create_connection(("127.0.0.1", pkp), 0.2).close()
                break
            except OSError:
                time.sleep(0.1)
        run(T, s3p, pkp, st_dir)
        run_folders(T, s3p)
    finally:
        php.terminate()
        srv.shutdown()
        if not FAILS:
            shutil.rmtree(T, ignore_errors=True)
        else:
            print("pasta de teste: %s (php.log, pk/pk.log)" % T)
    print("\n%d falha(s)" % len(FAILS))
    sys.exit(1 if FAILS else 0)


def run(T, s3p, pkp, st_dir):
    pk = "http://127.0.0.1:%d/api" % pkp

    def admin(action):
        with urllib.request.urlopen(urllib.request.Request(pk + "?action=" + action, data=b"{}", method="POST"), timeout=60) as r:
            return json.loads(r.read())

    # ── administração (página Storage) ──
    t = admin("admin_test")
    st = {s["id"]: s for s in t["steps"]}
    ok(st["auth"]["ok"] and not st["buckets"]["ok"] and "ai-raw" in st["buckets"]["msg"] and not t["ok"], "teste: credenciais ok, buckets em falta")
    bk = admin("admin_buckets")
    ok(all(v["ok"] for v in bk.values()) and len(bk) == 5 and M["versioning"].get("ai-raw") and not M["versioning"].get("ai-models"), "cria os 5 buckets; versões só no ai-raw")
    ok(all("AbortIncompleteMultipartUpload" in M["lifecycle"].get(b, "") for b in M["buckets"]), "ciclo de vida: limpa envios multipart abandonados (Content-MD5 válido)")
    ok(all("já existia" in v["msg"] for v in admin("admin_buckets").values()), "repetir não recria nem apaga nada")
    t = admin("admin_test")
    st = {s["id"]: s for s in t["steps"]}
    ok(t["ok"] and st["write"]["ok"] and t.get("cond_put") is True and st["versioning"]["ok"] and st["admin"]["ok"], "teste completo: escrita, If-None-Match respeitado, versões, API de administração")
    u = admin("admin_usage")
    ok(u["disks"]["total"] == 8 * 10 ** 12 and u["disks"]["free"] == 6 * 10 ** 12 and set(u["buckets"]) == set(M["buckets"]) and u["buckets"]["ai-raw"]["source"] == "admin",
       "capacidade (discos) e uso por bucket pela API do MinIO")

    # ── agente ──
    home = os.path.join(T, "agent")
    os.makedirs(os.path.join(home, "cfg"))
    os.environ["HOME"] = home
    os.environ["PYTHONDONTWRITEBYTECODE"] = "1"
    os.environ["PK_AIIMAGE_CONFIG_DIR"] = os.path.join(home, "cfg")
    os.environ["PK_AIIMAGE_INSTALL_DIR"] = os.path.join(home, "inst")
    with open(os.path.join(home, "cfg", "agent.json"), "w") as f:
        json.dump({"api_url": pk, "token": "pka_test"}, f)
    sys.path.insert(0, os.path.join(ROOT, "assets", "aiimage"))
    import pk_aiimage_agent as boot  # noqa: E402
    import pkagent_objstore as so  # noqa: E402
    so.THREADS = 3
    responses = []
    orig = boot.http_post

    def spy(*a, **kw):
        r = orig(*a, **kw)
        responses.append(json.dumps(r))
        return r
    boot.http_post = spy
    so.save_settings({"enabled": True, "health": "http://127.0.0.1:%d/minio/health/live" % s3p, "part_mb": 8, "cache_gb": 1, "verify_tls": 1})
    h = so.Health().report()
    ok(h["ok"] and h["error"] == "" and h["cache"]["max"] == 1 << 30, "saúde: o agente chega ao MinIO (/minio/health/live)")
    cl = so.Client()

    def mlog():
        return len(M["log"])

    # originais → ai-raw + manifesto
    src = os.path.join(T, "fotos")
    os.makedirs(os.path.join(src, "sub"))
    for n, data in (("a.jpg", b"A" * 5000), ("sub/b.jpg", b"B" * 7000), ("c-copia.jpg", b"A" * 5000)):
        with open(os.path.join(src, n), "wb") as f:
            f.write(data)
    n0 = mlog()
    r = so.ingest(cl, [src], "vinhas", "1")
    sha_a = hashlib.sha256(b"A" * 5000).hexdigest()
    ok(r["stats"]["stored"] == 2 and r["stats"]["exists"] == 1 and r["files"] == 3, "ingest: 3 ficheiros, 2 enviados, 1 duplicado (mesmo SHA-256) não enviado: %s" % r["stats"])
    raw = M["buckets"]["ai-raw"]
    ok(set(raw) == {"sha256/%s/%s/%s" % (s[:2], s[2:4], s) for s in (sha_a, hashlib.sha256(b"B" * 7000).hexdigest())}, "ai-raw: chaves = SHA-256 do conteúdo")
    ok(raw["sha256/%s/%s/%s" % (sha_a[:2], sha_a[2:4], sha_a)]["meta"].get("x-amz-meta-sha256") == sha_a, "SHA-256 gravado nos metadados do objecto")
    man = M["buckets"]["ai-datasets"].get("vinhas/1/manifest.jsonl")
    lines = [json.loads(x) for x in man["data"].decode().splitlines()] if man else []
    ok([x["path"] for x in lines] == ["a.jpg", "c-copia.jpg", "sub/b.jpg"] and lines[0]["sha256"] == sha_a == lines[1]["sha256"], "manifesto ai-datasets/vinhas/1/manifest.jsonl (caminho, SHA-256, tamanho)")
    data_puts = [x for x in M["log"][n0:] if x["m"] == "PUT" and x["bytes"] > 100]
    ok(data_puts and all(x["agent"] and x["presigned"] for x in data_puts), "os dados vão do agente directamente para o MinIO (URLs pré-assinados)")
    ok(not any(x["bytes"] > 2000 for x in M["log"][n0:] if not x["agent"]), "o PK só faz pedidos pequenos de controlo")
    ok(not any(SK in x for x in responses) and not any(AK + "/" in x and "Signature" not in x for x in responses), "a secret do MinIO nunca chega ao agente")
    n0 = mlog()
    r = so.ingest(cl, [src], "vinhas", "1")
    ok(r["stats"]["exists"] == 3 and r["manifest"]["status"] == "exists" and not [x for x in M["log"][n0:] if x["m"] == "PUT"], "repetir: nada é enviado (tudo duplicado, manifesto igual)")
    with open(os.path.join(src, "novo.jpg"), "wb") as f:
        f.write(b"N" * 100)
    try:
        so.ingest(cl, [src], "vinhas", "1")
        ok(False, "manifesto diferente na mesma versão devia ser recusado")
    except so.StoreError as e:
        ok("já existe com outro conteúdo" in str(e), "manifesto diferente na mesma versão → recusado (usa outra versão): %s" % str(e)[:80])
    ok(len(M["buckets"]["ai-datasets"]) == 1, "o manifesto original ficou intacto")

    # multipart
    big = os.path.join(T, "w.bin")
    with open(big, "wb") as f:
        f.write(os.urandom(20 << 20))
    M["fail_part"] = {2}
    n0 = mlog()
    d = so.upload(cl, big, "ai-models", "yolo/1/w.bin")
    parts = [x for x in M["log"][n0:] if x["m"] == "PUT" and "partNumber" in x["q"]]
    with open(big, "rb") as f:
        bigdata = f.read()
    ok(d["status"] == "stored" and M["buckets"]["ai-models"]["yolo/1/w.bin"]["data"] == bigdata, "multipart 20 MB (3 partes de 8 MB) guardado e igual ao original")
    ok(len(parts) == 4, "parte 2 falhou uma vez (HTTP 500) e foi repetida: %d PUT de partes" % len(parts))
    big2 = os.path.join(T, "w2.bin")
    with open(big2, "wb") as f:
        f.write(os.urandom(20 << 20))
    calls = [0]

    def cancel_after_first():
        return calls[0] >= 1

    def prog(done, total):
        calls[0] += 1
    so.THREADS = 1
    try:
        so.upload(cl, big2, "ai-experiments", "e1/w2.bin", progress=prog, cancel=cancel_after_first)
        ok(False, "devia ter sido cancelado")
    except so.Cancelled:
        ok(True, "envio cancelado depois da 1.ª parte")
    n0 = mlog()
    d = so.upload(cl, big2, "ai-experiments", "e1/w2.bin")
    parts = [x for x in M["log"][n0:] if x["m"] == "PUT" and "partNumber" in x["q"]]
    with open(big2, "rb") as f:
        ok(d["status"] == "stored" and len(parts) == 2 and M["buckets"]["ai-experiments"]["e1/w2.bin"]["data"] == f.read(), "retoma: só as 2 partes que faltavam (%d)" % len(parts))
    so.THREADS = 3

    # duplicados noutros buckets → cópia no servidor; nunca substituir
    n0 = mlog()
    d = so.upload(cl, os.path.join(src, "a.jpg"), "ai-derived", "copia/a.jpg")
    ok(d["status"] == "copied" and M["buckets"]["ai-derived"]["copia/a.jpg"]["data"] == b"A" * 5000 and not [x for x in M["log"][n0:] if x["agent"] and x["m"] == "PUT"],
       "mesmo conteúdo noutro bucket → cópia no MinIO (CopyObject), sem enviar os dados")
    other = os.path.join(T, "outro.bin")
    with open(other, "wb") as f:
        f.write(b"x" * 999)
    try:
        so.upload(cl, other, "ai-models", "yolo/1/w.bin")
        ok(False, "substituição devia ser recusada")
    except so.StoreError as e:
        ok("não se substituem" in str(e) and M["buckets"]["ai-models"]["yolo/1/w.bin"]["data"] == bigdata, "chave existente com outro conteúdo → recusado (409), original intacto")
    ok(so.upload(cl, big, "ai-models", "yolo/1/w.bin")["status"] == "exists", "mesma chave e mesmo conteúdo → já existe")
    for bad in ({"bucket": "ai-raw", "key": "fotos/x.jpg"}, {"bucket": "ai-derived", "key": "../x"}, {"bucket": "outro", "key": "x"}):
        try:
            cl.call("put", sha256=hashlib.sha256(b"q").hexdigest(), size=1, **bad)
            ok(False, "chave inválida aceite: %s" % bad)
        except so.StoreError:
            pass
    ok(True, "ai-raw com chave escolhida, '..' e bucket desconhecido → recusados")

    # URLs assinados: conteúdo e cabeçalhos presos ao URL
    p3 = os.path.join(T, "p3.bin")
    with open(p3, "wb") as f:
        f.write(b"conteudo-certo")
    s3sha = hashlib.sha256(b"conteudo-certo").hexdigest()
    r = cl.call("put", bucket="ai-experiments", key="t/p3.bin", sha256=s3sha, size=14)

    def raw_put(url, hdr, data):
        rq = urllib.request.Request(url, data=data, method="PUT")
        for k, v in hdr.items():
            rq.add_header(k, v)
        try:
            with urllib.request.urlopen(rq, timeout=10) as x:
                return x.status
        except urllib.error.HTTPError as e:
            return e.code
    ok(raw_put(r["url"], r["headers"], b"conteudo-falso") == 400, "URL assinado com outro conteúdo (mesmo tamanho) → BadDigest")
    h2 = dict(r["headers"], **{"x-amz-checksum-sha256": base64.b64encode(hashlib.sha256(b"conteudo-falso").digest()).decode()})
    ok(raw_put(r["url"], h2, b"conteudo-falso") == 403, "trocar o checksum no pedido → assinatura inválida (403)")
    h3 = {k: v for k, v in r["headers"].items() if k != "if-none-match"}
    ok(raw_put(r["url"], h3, b"conteudo-certo") == 403, "tirar o If-None-Match → assinatura inválida (403)")
    try:
        cl.call("done", ticket=r["ticket"])
        ok(False, "done sem objecto devia falhar")
    except so.StoreError as e:
        ok("não ficou" in str(e), "concluir sem o objecto no MinIO → recusado (o PK verifica)")
    ok(raw_put(r["url"], r["headers"], b"conteudo-certo") == 200 and cl.call("done", ticket=r["ticket"])["status"] == "stored", "o envio certo passa e é verificado")
    try:
        cl.call("done", ticket=r["ticket"][:-3] + "abc")
        ok(False, "ticket alterado aceite")
    except so.StoreError:
        ok(True, "ticket alterado → recusado")

    # leitura, cache, integridade
    dst = os.path.join(T, "out", "w.bin")
    n0 = mlog()
    d = so.download(cl, dst, "ai-models", "yolo/1/w.bin", cache=False)
    with open(dst, "rb") as f:
        ok(f.read() == bigdata and not d["cached"] and d["sha256"] == hashlib.sha256(bigdata).hexdigest() and [x for x in M["log"][n0:] if x["m"] == "GET" and x["agent"]],
           "leitura do MinIO verificada (SHA-256)")
    n0 = mlog()
    d = so.download(cl, os.path.join(T, "out", "w-2.bin"), "ai-models", "yolo/1/w.bin")
    ok(d["cached"] and not [x for x in M["log"][n0:] if x["m"] == "GET" and x["agent"]], "segunda leitura vem da cache local (sem transferir)")
    cp = so._cpath(d["sha256"])
    ok(os.stat(cp).st_mode & 0o222 == 0, "ficheiros da cache só de leitura")
    os.chmod(cp, 0o644)
    with open(cp, "r+b") as f:
        f.write(b"\0")
    os.chmod(cp, 0o444)
    d = so.download(cl, os.path.join(T, "out", "w-3.bin"), "ai-models", "yolo/1/w.bin")
    with open(os.path.join(T, "out", "w-3.bin"), "rb") as f:
        ok(not d["cached"] and f.read() == bigdata, "ficheiro da cache alterado → descartado e lido de novo")
    M["tamper"].add("ai-experiments/e1/w2.bin")
    try:
        so.download(cl, os.path.join(T, "out", "x.bin"), "ai-experiments", "e1/w2.bin", cache=False)
        ok(False, "conteúdo adulterado aceite")
    except so.StoreError as e:
        ok("SHA-256 diferente" in str(e) and not os.path.exists(os.path.join(T, "out", "x.bin")), "conteúdo adulterado no MinIO → recusado, nada escrito")
    M["tamper"].clear()
    M["drop_get"].add("ai-experiments/e1/w2.bin")
    n0 = mlog()
    d = so.download(cl, os.path.join(T, "out", "w2.bin"), "ai-experiments", "e1/w2.bin", cache=False)
    gets = [x for x in M["log"][n0:] if x["m"] == "GET" and x["agent"]]
    with open(big2, "rb") as a, open(os.path.join(T, "out", "w2.bin"), "rb") as b:
        ok(a.read() == b.read() and len(gets) >= 2, "ligação cortada a meio → retoma com Range (%d pedidos)" % len(gets))

    # permissões (as de quem criou a tarefa)
    ro = so.Client(run_id="r-ro")
    try:
        so.upload(ro, other, "ai-derived", "x/outro.bin")
        ok(False, "escrita sem permissão aceite")
    except so.StoreError as e:
        ok("sem permissão de escrita" in str(e), "tarefa de quem só tem leitura → escrita recusada")
    try:
        so.download(ro, os.path.join(T, "out", "q"), "ai-models", "yolo/1/w.bin")
        ok(False, "leitura sem permissão aceite")
    except so.StoreError as e:
        ok("sem permissão de leitura" in str(e), "bucket sem acesso → leitura recusada")

    # tarefas: entradas (manifesto + prefixo) e resultados
    wd = os.path.join(T, "job")
    os.makedirs(os.path.join(wd, "outputs", "res", "sub"))
    for n, data in (("outputs/res/t1.png", b"thumb-1"), ("outputs/res/sub/t2.png", b"thumb-2")):
        with open(os.path.join(wd, n), "wb") as f:
            f.write(data)
    ins = so.stage_refs([{"kind": "s3", "ref": "ai-datasets/vinhas/1/manifest.jsonl", "name": "ds"}, {"kind": "s3", "ref": "ai-models/yolo/", "name": "m"}], "inputs")
    outs = so.stage_refs([{"kind": "s3", "ref": "ai-derived/thumbs/{run_id}/", "name": "res"}], "outputs")
    job = {"id": "j1", "workdir": wd, "stage": {"in": ins, "out": outs, "run_id": "r-rw", "uuid": "u1"}}
    notes, progs = [], []
    levels_rw = os.path.join(st_dir, "pk.json")
    with open(levels_rw) as f:
        conf = json.load(f)
    conf["levels"]["r-rw"] = conf["levels"][""]
    with open(levels_rw, "w") as f:
        json.dump(conf, f)
    so.stage_in(job, notes.append, lambda p, m: progs.append(m), lambda: False)
    with open(os.path.join(wd, "inputs", "ds", "files", "sub", "b.jpg"), "rb") as f:
        ok(f.read() == b"B" * 7000 and os.path.exists(os.path.join(wd, "inputs", "ds", "files", "c-copia.jpg")) and os.path.exists(os.path.join(wd, "inputs", "ds", "manifest.jsonl")),
           "entrada manifesto: o manifesto e os originais (do ai-raw, pelo SHA-256) nos caminhos do dataset")
    with open(os.path.join(wd, "inputs", "m", "1", "w.bin"), "rb") as f:
        ok(f.read() == bigdata, "entrada prefixo: ai-models/yolo/ → inputs/m/1/w.bin (da cache)")
    ok(any("da cache local" in n for n in notes), "notas do monitor: %s" % notes[-1][:100])
    res = so.stage_out(job, notes.append, lambda p, m: None, lambda: False)
    ok(sorted(r["ref"] for r in res) == ["ai-derived/thumbs/r-rw/sub/t2.png", "ai-derived/thumbs/r-rw/t1.png"] and all(r["status"] == "stored" for r in res),
       "resultados enviados para ai-derived/thumbs/<run_id>/ com SHA-256: %s" % [r["ref"] for r in res])
    ok(M["buckets"]["ai-derived"]["thumbs/r-rw/sub/t2.png"]["data"] == b"thumb-2", "conteúdo dos resultados no MinIO")
    idx = json.load(open(os.path.join(st_dir, "index.json")))
    ok(idx["ai-derived/thumbs/r-rw/t1.png"]["run_id"] == "r-rw" and idx["ai-derived/thumbs/r-rw/t1.png"]["sha256"] == hashlib.sha256(b"thumb-1").hexdigest(), "índice do PK: SHA-256 e execução de origem")
    ci = json.load(open(os.path.join(boot.DATA_DIR, "cache", "index.json")))["keys"]
    ok("s3:ai-models/yolo/1/w.bin" in ci, "afinidade do escalonador: objectos lidos registados em cache/index.json")
    st = so.cache_stats()
    ok(st["files"] >= 4, "cache local: %d ficheiros, %d bytes" % (st["files"], st["bytes"]))
    pr = so.cache_prune(10 << 20)
    ok(pr["bytes"] <= 10 << 20 and pr["removed"] >= 1, "limpeza da cache até ao limite (sai o usado há mais tempo)")
    full_job(T, so)
    ok(not [x for x in M["log"] if x["m"] == "DELETE"], "nenhum pedido DELETE chegou ao MinIO")


PLUGIN = """import json, os
def copy(params, ctx):
    src = ctx.inputs[0]["path"]
    n = sum(len(f) for _, _, f in os.walk(src))
    with open(os.path.join(ctx.outputs[0]["path"], "summary.json"), "w") as f:
        json.dump({"files": n, "input": ctx.inputs[0]["ref"]}, f)
    return {"files": n}
"""


def full_job(T, so):
    """Uma tarefa completa pelo executor real: o monitor transfere as entradas, o plugin lê ctx.inputs e escreve
    ctx.outputs, o monitor envia os resultados; e uma tarefa cujo resultado é recusado (sem permissão) falha com "stage"."""
    import pkagent_packages
    import pkagent_plugins
    import pkagent_storage
    import pkagent_tasks as tasks
    pkagent_storage.ensure_dirs()
    d = pkagent_packages.pdir("stagetest", "1.0.0")
    os.makedirs(d)
    with open(os.path.join(d, "stagetest.py"), "w") as f:
        f.write(PLUGIN)
    with open(os.path.join(d, "manifest.json"), "w") as f:
        json.dump({"name": "stagetest", "version": "1.0.0", "plugins": {"copy": {"module": "stagetest", "function": "copy"}}}, f)
    os.symlink("1.0.0", pkagent_packages.pdir("stagetest", "current"))
    with pkagent_packages.index_tx() as idx:
        idx["stagetest"] = {"version": "1.0.0", "active": True}

    def launch(run_id, uuid, outs):
        dj = {"uuid": uuid, "run_id": run_id, "inputs": [{"kind": "s3", "ref": "ai-datasets/vinhas/1/manifest.jsonl", "name": "ds"}], "outputs": outs}
        return pkagent_plugins.run("stagetest.copy", {}, meta={"uuid": uuid, "djob": dj})

    def final(jid, secs=60):
        end = time.time() + secs
        while time.time() < end:
            j = tasks.load(jid)
            if tasks.effective(j) not in tasks.ACTIVE:
                return j
            time.sleep(0.3)
        return tasks.load(jid)
    jid = launch("r-rw", "uuid-full", [{"kind": "s3", "ref": "ai-experiments/{uuid}/", "name": "res"}])
    j = final(jid)
    out = M["buckets"]["ai-experiments"].get("uuid-full/summary.json")
    ok(j.get("status") == "done" and out and json.loads(out["data"])["files"] == 4,
       "tarefa completa: entradas transferidas pelo monitor, plugin lê ctx.inputs (manifesto + 3 originais) e escreve ctx.outputs → ai-experiments/uuid-full/ (%s %s)"
       % (j.get("status"), j.get("stage_error") or ""))
    try:
        with open(tasks.jpath(jid, "result.json")) as f:
            res = json.load(f)
    except (OSError, ValueError):
        res = {}
    ok(res.get("files") == 4 and [o["ref"] for o in res.get("outputs", [])] == ["ai-experiments/uuid-full/summary.json"]
       and res["outputs"][0]["sha256"] == hashlib.sha256(out["data"]).hexdigest(), "result.json: resultado do plugin + objectos enviados com SHA-256")
    jid = launch("r-ro", "uuid-ro", [{"kind": "s3", "ref": "ai-derived/x/{uuid}/", "name": "res"}])
    j = final(jid)
    ok(j.get("status") == "failed" and j.get("stop_reason") == "stage" and "sem permissão de escrita" in (j.get("stage_error") or "")
       and "x/uuid-ro/summary.json" not in M["buckets"]["ai-derived"],
       "resultado sem permissão → tarefa falhada com o motivo da transferência (%s: %s)" % (j.get("stop_reason"), (j.get("stage_error") or "")[:80]))


def run_folders(T, s3p):
    """Um só bucket existente (a access key não pode criar nem ver outros): os 5 buckets lógicos são pastas lab/pk/<nome>/."""
    print("\n-- um só bucket com pastas (lab/pk/ai-raw/…) --")
    import pkagent_objstore as so  # noqa: E402  (já carregado por run())
    M["buckets"]["lab"] = {"doc/x.txt": {"data": b"do utilizador", "meta": {}, "etag": hashlib.md5(b"do utilizador").hexdigest()}}
    M["only"] = "lab"
    st_dir = os.path.join(T, "pk2")
    os.makedirs(st_dir)
    levels = {"": {"ai-raw": "write", "ai-datasets": "write", "ai-derived": "write", "ai-models": "write", "ai-experiments": "write"}}
    with open(os.path.join(st_dir, "pk.json"), "w") as f:
        json.dump({"cfg": {"endpoint": "http://127.0.0.1:%d" % s3p, "access_key": AK, "region": REGION, "part_mb": 8, "url_ttl": 600,
                           "cache_gb": 1, "path_style": 1, "bucket": "lab", "prefix": "/pk/"}, "secret": SK, "levels": levels}, f)
    pkp = free_port()
    php = subprocess.Popen(["php", "-S", "127.0.0.1:%d" % pkp, os.path.join(ROOT, "tests", "aiimage", "store_router.php")],
                           env=dict(os.environ, ST_DIR=st_dir), stdout=subprocess.DEVNULL, stderr=open(os.path.join(T, "php2.log"), "w"))
    try:
        for _ in range(50):
            try:
                socket.create_connection(("127.0.0.1", pkp), 0.2).close()
                break
            except OSError:
                time.sleep(0.1)
        pk = "http://127.0.0.1:%d/api" % pkp

        def admin(action):
            with urllib.request.urlopen(urllib.request.Request(pk + "?action=" + action, data=b"{}", method="POST"), timeout=60) as r:
                return json.loads(r.read())
        n_buckets = len(M["buckets"])
        t = admin("admin_test")
        st = {x["id"]: x for x in t["steps"]}
        ok(t["ok"] and t["layout"] == "folders" and st["auth"]["ok"] and "lab/pk/ai-raw/" in st["buckets"]["msg"] and st["write"]["ok"] and t.get("cond_put") is True,
           "teste: sem ListBuckets nem outros buckets (403), a ligação passa pela pasta lab/pk/ (%s)" % "; ".join(x["msg"] for x in t["steps"] if not x["ok"]))
        ok("pk/ai-experiments/_pk/probe" in M["buckets"]["lab"], "a sonda de escrita fica em lab/pk/ai-experiments/_pk/")
        bk = admin("admin_buckets")
        ok(list(bk) == ["lab"] and bk["lab"]["ok"] and len(M["buckets"]) == n_buckets and M["versioning"].get("lab")
           and "<Prefix>pk/</Prefix>" in M["lifecycle"].get("lab", ""), "preparar: não cria buckets; versões no lab; ciclo de vida só na pasta pk/ (%s)" % bk)
        M["lifecycle"]["lab"] = "<LifecycleConfiguration><Rule><ID>do-utilizador</ID></Rule></LifecycleConfiguration>"
        bk = admin("admin_buckets")
        ok("não alteradas" in bk["lab"]["msg"] and "do-utilizador" in M["lifecycle"]["lab"], "regras de ciclo de vida já existentes no bucket não são substituídas")

        cl = so.Client(cfg={"api_url": pk, "token": "pka_test"})
        src = os.path.join(T, "fotos2")
        os.makedirs(src)
        for n, data in (("p.jpg", b"P" * 3000), ("q.jpg", b"Q" * 4000)):
            with open(os.path.join(src, n), "wb") as f:
                f.write(data)
        r = so.ingest(cl, [src], "pastas", "1")
        sp = hashlib.sha256(b"P" * 3000).hexdigest()
        lab = M["buckets"]["lab"]
        ok(r["stats"]["stored"] == 2 and "pk/ai-raw/sha256/%s/%s/%s" % (sp[:2], sp[2:4], sp) in lab and "pk/ai-datasets/pastas/1/manifest.jsonl" in lab,
           "ingest: originais em lab/pk/ai-raw/sha256/… e manifesto em lab/pk/ai-datasets/…")
        ok(lab["doc/x.txt"]["data"] == b"do utilizador", "os ficheiros do utilizador no mesmo bucket ficam intactos")
        lst = so.list_objects(cl, "ai-raw", "sha256/")
        ok(sorted(o["key"] for o in lst) == sorted("sha256/%s/%s/%s" % (h[:2], h[2:4], h) for h in (sp, hashlib.sha256(b"Q" * 4000).hexdigest())),
           "listagem devolve chaves lógicas (sem lab/pk/ai-raw/)")
        d = so.upload(cl, os.path.join(src, "p.jpg"), "ai-derived", "c/p.jpg")
        ok(d["status"] == "copied" and lab.get("pk/ai-derived/c/p.jpg", {}).get("data") == b"P" * 3000, "cópia no servidor entre pastas (CopyObject com origem traduzida)")
        big = os.path.join(T, "w3.bin")
        with open(big, "wb") as f:
            f.write(os.urandom(18 << 20))
        d = so.upload(cl, big, "ai-models", "m/w3.bin")
        with open(big, "rb") as f:
            ok(d["status"] == "stored" and lab.get("pk/ai-models/m/w3.bin", {}).get("data") == f.read(), "multipart (3 partes) na pasta lab/pk/ai-models/")
        out = os.path.join(T, "dl3.bin")
        d = so.download(cl, out, "ai-models", "m/w3.bin", cache=False)
        with open(out, "rb") as f, open(big, "rb") as g:
            ok(f.read() == g.read() and d["key"] == "m/w3.bin", "leitura por URL assinado na pasta, verificada pelo SHA-256")
        g = cl.call("stat", sha256=sp)
        ok(g["bucket"] == "ai-raw" and g["size"] == 3000, "stat pelo SHA-256 no ai-raw")
        try:
            so.upload(cl, os.path.join(src, "q.jpg"), "ai-derived", "c/p.jpg")
            ok(False, "substituição devia ser recusada")
        except so.StoreError as e:
            ok("não se substituem" in str(e) and lab["pk/ai-derived/c/p.jpg"]["data"] == b"P" * 3000, "também nas pastas: chave existente com outro conteúdo → recusado")
        u = admin("admin_usage")
        ok(u["buckets"]["ai-raw"]["objects"] == 2 and u["buckets"]["ai-raw"]["bytes"] == 7000 and u["buckets"]["ai-models"]["bytes"] == 18 << 20 and u["disks"] is None,
           "uso por pasta pela listagem (sem API de administração)")
    finally:
        php.terminate()
        M["only"] = None


if __name__ == "__main__":
    main()
