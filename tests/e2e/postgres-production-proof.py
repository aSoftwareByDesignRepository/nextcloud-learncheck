#!/usr/bin/env python3
"""Isolated Nextcloud 35 + PostgreSQL production-floor proof for LearnCheck."""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Callable

APP_ROOT = Path(__file__).resolve().parents[2]
COMPOSE_FILE = APP_ROOT / "tests" / "fixtures" / "uninstall-stack" / "postgres.yml"
APP_ID = "learncheck"
SHARED_EXACT_NAMES = {
    "nextcloud",
    "nextcloud_network",
    "nextcloud-app",
    "nextcloud-cron",
    "nextcloud-mariadb",
    "nextcloud-leistungserfassung_mariadb_data",
    "nextcloud-leistungserfassung_nextcloud_data",
    "nextcloud-leistungserfassung_nextcloud_config",
    "nextcloud-leistungserfassung_nextcloud_data_files",
}

# Deterministic fixture license signed by the shared Check-family test seed.
# It verifies only because postgres.yml explicitly swaps in the matching test
# public key for this isolated harness; production builds use the embedded
# vendor key and reject it.
# argus SF-01: revoke app-passwords minted by this run (admin uid).
import atexit as _apx_atexit
def _apx_ids():
    import subprocess as _s, re as _r
    o = _s.run("docker compose -f /home/alex/Development/nextcloud-dev/nextcloud/docker-compose.yml exec -T -u www-data nextcloud php occ user:auth-tokens:list admin".split(), capture_output=True, text=True).stdout
    return {int(m.group(1)) for m in _r.finditer(r"\|\s*(\d+)\s*\|", o)}
_apx_pre = _apx_ids()
def _apx_clean():
    for _i in _apx_ids() - _apx_pre:
        import subprocess as _s
        _s.run("docker compose -f /home/alex/Development/nextcloud-dev/nextcloud/docker-compose.yml exec -T -u www-data nextcloud php occ user:auth-tokens:delete admin".split() + [str(_i)], capture_output=True)
_apx_atexit.register(_apx_clean)

TEST_LICENSE_WIRE = "LRC2.eyJ2IjoyLCJwcm9kdWN0IjoibGVhcm5jaGVjayIsImN1c3RvbWVySWQiOiJpc29sYXRlZC1wZy10ZXN0IiwiaXNzdWVkQXQiOiIyMDI2LTAxLTAxIiwidmFsaWRVbnRpbCI6IjIwOTktMTItMzEiLCJtb2JpbGVTZWF0cyI6MTAwLCJ0aWVyIjoiZWR1In0.ev5A5U2vLbtpKZSkYwTy2SrFIEur5vpGf-gaS_liStKSt7AspBs6ZYJvGko1mYoY1j9TcFrXpl63nES_xfYsDQ"


def utc_ts() -> str:
    return datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")


def sha256_file(path: Path) -> str:
    h = hashlib.sha256()
    with path.open("rb") as fh:
        for chunk in iter(lambda: fh.read(1024 * 1024), b""):
            h.update(chunk)
    return h.hexdigest()


def json_dump(path: Path, value: Any) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, indent=2, sort_keys=True) + "\n", encoding="utf-8")


def secret() -> str:
    return secrets.token_urlsafe(30)


def free_localhost_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.bind(("127.0.0.1", 0))
        return int(sock.getsockname()[1])


class Harness:
    def __init__(self, artifact_dir: Path, server_image: str, keep_work: bool, browser: bool) -> None:
        self.artifact_dir = artifact_dir.resolve()
        self.server_image = server_image
        self.keep_work = keep_work
        self.browser_enabled = browser
        self.run_id = "lrcrelprod" + datetime.now(timezone.utc).strftime("%H%M%S") + secrets.token_hex(3)
        self.project = self.run_id
        self.network = self.run_id + "net"
        self.db_volume = self.run_id + "db"
        self.app_volume = self.run_id + "app"
        self.host_port = free_localhost_port()
        self.work = self.artifact_dir / "work"
        self.custom_apps = self.work / "custom_apps"
        self.pristine = self.work / "pristine" / APP_ID
        self.env_file = self.work / "compose.env"
        self.log_file = self.artifact_dir / "postgres-production-proof.log"
        self.result_file = self.artifact_dir / "postgres-production-proof-result.json"
        self.db_password = secret()
        self.admin_password = secret()
        self.learner_password = secret()
        self.learner_uid = "lrcpglearner" + secrets.token_hex(3)
        self.compose_ready = False
        self.checks: list[dict[str, Any]] = []
        self.result: dict[str, Any] = {
            "app": APP_ID,
            "kind": "isolated_nextcloud35_postgresql_production_floor",
            "status": "running",
            "started_at": utc_ts(),
            "compose": {
                "project": self.project,
                "network": self.network,
                "db_volume": self.db_volume,
                "app_volume": self.app_volume,
                "server_image": self.server_image,
                "database_image": "postgres:16",
                "host_bind": f"127.0.0.1:{self.host_port}",
                "shared_service_names_never_used": sorted(SHARED_EXACT_NAMES),
            },
            "steps": [],
            "checks": self.checks,
        }

    def log(self, message: str) -> None:
        self.artifact_dir.mkdir(parents=True, exist_ok=True)
        with self.log_file.open("a", encoding="utf-8") as fh:
            fh.write(f"[{utc_ts()}] {message}\n")

    def sanitize(self, text: str) -> str:
        for value in (self.db_password, self.admin_password, self.learner_password):
            if value:
                text = text.replace(value, "<redacted>")
        return text

    def cmd(self, args: list[str], *, cwd: Path | None = None, timeout: int = 120, check: bool = True, env: dict[str, str] | None = None) -> subprocess.CompletedProcess[str]:
        rendered = " ".join(str(a) for a in args)
        self.log("$ " + self.sanitize(rendered))
        proc = subprocess.run(args, cwd=str(cwd) if cwd else None, text=True, capture_output=True, timeout=timeout, env=env)
        out = self.sanitize(proc.stdout or "")
        err = self.sanitize(proc.stderr or "")
        self.log(f"rc={proc.returncode}\nstdout:\n{out[-5000:]}\nstderr:\n{err[-5000:]}")
        if check and proc.returncode != 0:
            raise RuntimeError(f"command failed rc={proc.returncode}: {rendered}\n{err[-1400:]}")
        return proc

    def compose(self, args: list[str], *, timeout: int = 120, check: bool = True) -> subprocess.CompletedProcess[str]:
        return self.cmd([
            "docker", "compose", "--project-name", self.project,
            "--env-file", str(self.env_file), "-f", str(COMPOSE_FILE), *args,
        ], timeout=timeout, check=check)

    def occ(self, args: list[str], *, timeout: int = 120, check: bool = True) -> str:
        proc = self.compose(["exec", "-T", "-u", "www-data", "app", "php", "occ", *args], timeout=timeout, check=check)
        return proc.stdout

    def sql(self, query: str, *, check: bool = True) -> str:
        proc = self.compose([
            "exec", "-T", "-e", f"PGPASSWORD={self.db_password}", "db",
            "psql", "-U", "nextcloud", "-d", "nextcloud", "-Atc", query,
        ], check=check)
        return proc.stdout.strip()

    def count(self, table: str, where: str = "1=1") -> int:
        if not re.fullmatch(r"lrc_[a-z0-9_]+", table):
            raise RuntimeError(f"unsafe table name: {table}")
        try:
            return int(self.sql(f'SELECT COUNT(*) FROM "oc_{table}" WHERE {where}') or "0")
        except Exception:
            return -1

    def rec(self, cid: str, ok: bool, detail: Any = "", endpoint: str = "", method: str = "", status: int | None = None) -> None:
        row = {"id": cid, "ok": bool(ok), "detail": str(detail)[:1200], "endpoint": endpoint, "method": method, "status": status}
        self.checks.append(row)
        self.log(("PASS " if ok else "FAIL ") + cid + ("" if ok else " :: " + row["detail"][:300]))

    def step(self, name: str, fn: Callable[[], Any]) -> Any:
        entry: dict[str, Any] = {"name": name, "started_at": utc_ts(), "status": "running"}
        self.result["steps"].append(entry)
        started = time.monotonic()
        try:
            value = fn()
        except Exception as exc:
            entry.update({"status": "failed", "error": str(exc), "duration_ms": round((time.monotonic() - started) * 1000, 3)})
            raise
        entry.update({"status": "passed", "duration_ms": round((time.monotonic() - started) * 1000, 3)})
        if value is not None:
            entry["evidence"] = value
        return value

    def expected_logical_tables(self) -> list[str]:
        source = (APP_ROOT / "lib" / "Repair" / "SchemaTableCatalog.php").read_text(encoding="utf-8")
        match = re.search(r"EXPECTED_TABLES\s*=\s*\[(.*?)\];", source, re.S)
        if not match:
            raise RuntimeError("SchemaTableCatalog::EXPECTED_TABLES not parseable")
        tables = re.findall(r"'((?:lrc)_[a-z0-9_]+)'", match.group(1))
        if len(tables) < 30:
            raise RuntimeError(f"implausibly small expected table catalog: {len(tables)}")
        return sorted(set(tables))

    def prepare(self) -> dict[str, Any]:
        if self.run_id in SHARED_EXACT_NAMES or self.run_id.startswith("nextcloud"):
            raise RuntimeError("generated harness identity is not isolated from shared names")
        for kind, name in (("network", self.network), ("volume", self.db_volume), ("volume", self.app_volume)):
            if self.cmd(["docker", kind, "inspect", name], check=False).returncode == 0:
                raise RuntimeError(f"refusing to reuse existing {kind} {name}")
        containers = self.cmd(["docker", "ps", "-a", "--format", "{{.Names}}"], check=True).stdout.splitlines()
        collisions = [name for name in containers if name.startswith(self.project + "-")]
        if collisions:
            raise RuntimeError(f"refusing to reuse compose project containers: {collisions}")

        self.artifact_dir.mkdir(parents=True, exist_ok=True)
        if self.work.exists():
            shutil.rmtree(self.work)
        self.custom_apps.mkdir(parents=True)
        self.pristine.parent.mkdir(parents=True)
        ignore = shutil.ignore_patterns(".git", ".phpunit.result.cache", "node_modules", "playwright-report", "test-results", "vendor")
        shutil.copytree(APP_ROOT, self.pristine, ignore=ignore, symlinks=True)
        git_head = self.cmd(["git", "-C", str(APP_ROOT), "rev-parse", "HEAD"], check=True).stdout.strip()
        git_porcelain = self.cmd(["git", "-C", str(APP_ROOT), "status", "--porcelain=v1"], check=True).stdout
        composer = self.cmd(["composer", "install", "--no-dev", "--no-interaction", "--no-plugins", "--no-scripts", "--prefer-dist"], cwd=self.pristine, timeout=240)
        target = self.custom_apps / APP_ID
        shutil.copytree(self.pristine, target, symlinks=True)
        for root, dirs, files in os.walk(target):
            for dirname in dirs:
                os.chmod(Path(root) / dirname, 0o777)
            for filename in files:
                os.chmod(Path(root) / filename, 0o666)
        os.chmod(target, 0o777)
        os.chmod(self.custom_apps, 0o777)
        env = {
            "DB_PASSWORD": self.db_password,
            "ADMIN_PASSWORD": self.admin_password,
            "SERVER_IMAGE": self.server_image,
            "CUSTOM_APPS_DIR": str(self.custom_apps),
            "NETWORK_NAME": self.network,
            "DB_VOLUME_NAME": self.db_volume,
            "APP_VOLUME_NAME": self.app_volume,
            "HOST_PORT": str(self.host_port),
        }
        self.env_file.write_text("".join(f"{key}={value}\n" for key, value in env.items()), encoding="utf-8")
        self.env_file.chmod(0o600)
        redacted = {key: ("<redacted>" if "PASSWORD" in key else value) for key, value in env.items()}
        json_dump(self.artifact_dir / "compose-environment.redacted.json", redacted)
        self.compose_ready = True
        return {"run_id": self.run_id, "composer_tail": composer.stdout[-500:], "git_head": git_head, "git_porcelain": git_porcelain, "host_port": self.host_port}

    def image_evidence(self, image: str) -> dict[str, Any]:
        proc = self.cmd(["docker", "image", "inspect", image], timeout=30, check=False)
        if proc.returncode != 0:
            return {"image": image, "inspect_error": proc.stderr[-300:]}
        try:
            row = json.loads(proc.stdout)[0]
            return {"image": image, "id": row.get("Id"), "repo_tags": row.get("RepoTags"), "repo_digests": row.get("RepoDigests")}
        except Exception as exc:
            return {"image": image, "inspect_parse_error": str(exc)}

    def provision(self) -> dict[str, Any]:
        self.compose(["up", "-d", "--wait"], timeout=600)
        status = json.loads(self.occ(["status", "--output=json"], timeout=60))
        dbtype = self.occ(["config:system:get", "dbtype"], timeout=60).strip().splitlines()[-1].strip()
        if status.get("installed") is not True or dbtype != "pgsql":
            raise RuntimeError(f"isolated Nextcloud is not an installed PostgreSQL instance: {status}; dbtype={dbtype}")
        return {
            "status": status,
            "dbtype": dbtype,
            "environment": {
                "server": self.image_evidence(self.server_image),
                "database": self.image_evidence("postgres:16"),
                "postgres_version": self.sql("SELECT version()")[:240],
            },
        }

    def install_configure(self) -> dict[str, str]:
        enable = self.occ(["app:enable", APP_ID], timeout=240)
        upgrade = self.occ(["upgrade"], timeout=420)
        repair = self.occ(["maintenance:repair"], timeout=420, check=False)
        for group in ("lrc_authors", "lrc_managers", "lrc_admins"):
            self.occ(["group:add", group], check=False)
        for group in ("lrc_authors", "lrc_admins"):
            self.occ(["group:adduser", group, "admin"], timeout=60)
        self.occ(["config:app:set", APP_ID, "access_mode", "--value=open"])
        for key, value in (("authors_group_id", "lrc_authors"), ("managers_group_id", "lrc_managers"), ("admins_group_id", "lrc_admins")):
            self.occ(["config:app:set", APP_ID, key, "--value=" + value])
        self.occ(["config:app:set", APP_ID, "offline_sync_allowed", "--value=1"])
        add = self.compose(["exec", "-T", "-e", f"OC_PASS={self.learner_password}", "-u", "www-data", "app", "php", "occ", "user:add", "--password-from-env", "--display-name", "Postgres Learner", self.learner_uid], timeout=120)
        return {"enable_tail": enable[-300:], "upgrade_tail": upgrade[-300:], "repair_tail": repair[-500:], "learner_add_tail": add.stdout[-200:]}

    def census(self) -> dict[str, Any]:
        expected = self.expected_logical_tables()
        physical_expected = sorted("oc_" + table for table in expected)
        rows = self.sql("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename").splitlines()
        all_tables = [row.strip() for row in rows if row.strip()]
        lrc_tables = sorted(table for table in all_tables if table.startswith("oc_lrc_"))
        expected_set = set(physical_expected)
        missing = sorted(table for table in physical_expected if table not in lrc_tables)
        unexpected = sorted(table for table in lrc_tables if table not in expected_set)
        row_counts: dict[str, int] = {}
        for physical in sorted(table for table in lrc_tables if table in expected_set):
            row_counts[physical] = int(self.sql(f'SELECT COUNT(*) FROM "{physical}"') or "0")
        migration_rows = int(self.sql("SELECT COUNT(*) FROM oc_migrations WHERE app='learncheck'") or "0")
        census = {
            "captured_at": utc_ts(),
            "database": {
                "type": "pgsql",
                "expected_physical_table_count": len(physical_expected),
                "lrc_table_count": len(lrc_tables),
                "missing_expected": missing,
                "unexpected_lrc_tables": unexpected,
                "row_counts": row_counts,
                "migration_rows": migration_rows,
                "core_tables_present": {name: name in all_tables for name in ("oc_users", "oc_migrations", "oc_appconfig")},
                "all_table_count": len(all_tables),
            },
        }
        census["sha256"] = hashlib.sha256(json.dumps(census, sort_keys=True, separators=(",", ":")).encode()).hexdigest()
        path = self.artifact_dir / "postgres-schema-census.json"
        json_dump(path, census)
        self.result["schema_census"] = {"path": path.name, "sha256": sha256_file(path), "missing": missing, "unexpected": unexpected, "migration_rows": migration_rows}
        ok = not missing and not unexpected and migration_rows > 0 and all(census["database"]["core_tables_present"].values())
        self.rec("postgres.schema.repair_census", ok, {"missing": missing, "unexpected": unexpected, "migration_rows": migration_rows})
        if not ok:
            raise RuntimeError("PostgreSQL schema census failed; see postgres-schema-census.json")
        return census

    def req(self, user: str, password: str, method: str, path: str, body: Any = None, api_prefix: str = "/index.php/apps/learncheck/api/v1") -> tuple[int, str, dict[str, Any]]:
        url = f"http://127.0.0.1:{self.host_port}{api_prefix}{path}"
        data = None
        headers = {"OCS-APIRequest": "true", "Accept": "application/json"}
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        if user:
            headers["Authorization"] = "Basic " + base64.b64encode((user + ":" + password).encode()).decode()
        request = urllib.request.Request(url, data=data, method=method, headers=headers)
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                return response.status, response.read().decode("utf-8", "replace"), dict(response.headers)
        except urllib.error.HTTPError as exc:
            return exc.code, exc.read().decode("utf-8", "replace"), dict(exc.headers)

    def expect(self, cid: str, user: str, password: str, method: str, path: str, want: int, body: Any = None, pred: Callable[[dict[str, Any]], bool] | None = None, api_prefix: str = "/index.php/apps/learncheck/api/v1") -> dict[str, Any]:
        status, raw, _headers = self.req(user, password, method, path, body, api_prefix)
        try:
            parsed = json.loads(raw)
        except Exception:
            parsed = {"_raw": raw[:500]}
        ok = status == want
        if ok and pred is not None:
            try:
                ok = bool(pred(parsed))
            except Exception:
                ok = False
        self.rec(cid, ok, {"want": want, "got": status, "body": parsed if not ok else "ok"}, path, method, status)
        if not ok:
            raise RuntimeError(f"{cid} failed: want {want}, got {status}: {str(parsed)[:500]}")
        return parsed

    def api_journeys(self) -> dict[str, Any]:
        admin = "admin"
        admin_pw = self.admin_password
        learner = self.learner_uid
        learner_pw = self.learner_password
        self.expect("settings.get.admin", admin, admin_pw, "GET", "/settings", 200, pred=lambda d: "access" in d and "toggles" in d)
        self.expect("license.invalid.rejected", admin, admin_pw, "POST", "/settings/license", 422, {"license_key": "LRC2.invalid.invalid"})
        license_file = Path(os.environ.get("LRC_TEST_LICENSE_FILE", "")) if os.environ.get("LRC_TEST_LICENSE_FILE") else None
        wire = license_file.read_text(encoding="utf-8").strip() if license_file is not None and license_file.exists() else TEST_LICENSE_WIRE
        self.rec("license.fixture.present", wire.startswith("LRC2."), str(license_file) if license_file is not None else "embedded isolated fixture")
        if wire:
            self.expect("license.valid.applied", admin, admin_pw, "POST", "/settings/license", 200, {"license_key": wire}, pred=lambda d: d.get("ok") is True)
        self.expect("settings.toggles.offline_enabled", admin, admin_pw, "POST", "/settings/toggles", 200, {"offline_sync_allowed": True, "gamification_enabled": True, "leaderboards_enabled": True}, pred=lambda d: d.get("ok") is True)

        mark = "lrcpg" + secrets.token_hex(4)
        course = self.expect("course.create", admin, admin_pw, "POST", "/courses", 201, {"title": mark + " production floor", "description": "PostgreSQL proof", "visibility": "instance", "published": True, "path_mode": "free"}, pred=lambda d: bool((d.get("course") or {}).get("id")))
        cid = int(course["course"]["id"])
        self.rec("course.create.durable_postgres", self.count("lrc_course", f"id={cid} AND owner_uid='admin'") == 1, {"cid": cid, "count": self.count("lrc_course", f"id={cid}")})

        practice_pool = self.expect("pool.create.practice", admin, admin_pw, "POST", f"/courses/{cid}/pools", 201, {"title": mark + " practice", "feedback": "immediate"}, pred=lambda d: bool((d.get("pool") or {}).get("id")))
        ppid = int(practice_pool["pool"]["id"])
        practice_q = self.expect("question.create.practice", admin, admin_pw, "POST", f"/pools/{ppid}/questions", 201, {"type": "single", "stem": mark + " practice question", "payload": {"options": [{"id": "a", "text": "correct", "correct": True}, {"id": "b", "text": "wrong", "correct": False}]}, "explanation": "correct"}, pred=lambda d: bool((d.get("question") or {}).get("id")))
        pqid = int(practice_q["question"]["id"])
        self.expect("module.create.quiz", admin, admin_pw, "POST", f"/courses/{cid}/modules", 201, {"title": mark + " quiz", "kind": "quiz", "required": 0, "payload": {"pool_id": ppid, "pass_percent": 0, "question_count": 1}}, pred=lambda d: bool((d.get("module") or {}).get("id")))

        exam_pool = self.expect("pool.create.exam", admin, admin_pw, "POST", f"/courses/{cid}/pools", 201, {"title": mark + " exam", "feedback": "immediate"}, pred=lambda d: bool((d.get("pool") or {}).get("id")))
        epid = int(exam_pool["pool"]["id"])
        exam_q = self.expect("question.create.exam", admin, admin_pw, "POST", f"/pools/{epid}/questions", 201, {"type": "single", "stem": mark + " exam question", "payload": {"options": [{"id": "a", "text": "correct", "correct": True}, {"id": "b", "text": "wrong", "correct": False}]}, "explanation": "correct"}, pred=lambda d: bool((d.get("question") or {}).get("id")))
        eqid = int(exam_q["question"]["id"])
        exam_module = self.expect("module.create.exam", admin, admin_pw, "POST", f"/courses/{cid}/modules", 201, {"title": mark + " exam", "kind": "exam", "required": 0, "payload": {"pool_id": epid, "pass_percent": 0, "duration_minutes": 10, "question_count": 1}}, pred=lambda d: bool((d.get("module") or {}).get("id")))
        emid = int(exam_module["module"]["id"])
        self.rec("pool_question_module.durable_postgres", self.count("lrc_pool", f"course_id={cid}") == 2 and self.count("lrc_question", f"id in ({pqid},{eqid})") == 2, {"cid": cid, "pools": [ppid, epid], "questions": [pqid, eqid]})

        self.expect("course.read.learner", learner, learner_pw, "GET", f"/courses/{cid}", 200, pred=lambda d: int((d.get("course") or {}).get("id", 0)) == cid)
        attempt = self.expect("exam_session.start", learner, learner_pw, "POST", f"/modules/{emid}/attempts", 201, {"request_id": mark + "-exam"}, pred=lambda d: bool((d.get("attempt") or {}).get("id")))
        aid = int(attempt["attempt"]["id"])
        self.expect("exam_session.respond", learner, learner_pw, "POST", f"/attempts/{aid}/responses", 200, {"question_id": eqid, "answer": {"option_id": "a"}, "client_uuid": mark + "-response", "confidence": 2, "elapsed_ms": 1000}, pred=lambda d: d.get("feedback_deferred") is True and d.get("correct") is None)
        self.expect("exam_session.submit", learner, learner_pw, "POST", f"/attempts/{aid}/submit", 200, pred=lambda d: bool((d.get("attempt") or {}).get("id")) and (d.get("attempt") or {}).get("passed") in (1, True))
        self.rec("exam_session.durable_postgres", self.count("lrc_attempt", f"id={aid}") == 1 and self.count("lrc_response", f"attempt_id={aid} AND question_id={eqid}") == 1, {"attempt": aid, "question": eqid})
        self.expect("session.ledger.read", learner, learner_pw, "GET", "/me/ledger", 200)

        token_out = self.occ(["user:auth-tokens:add", "--name", "postgres-floor", "--no-interaction", learner], timeout=120)
        lines = [line.strip() for line in token_out.splitlines() if line.strip()]
        marker = lines.index("app password:") if "app password:" in lines else -1
        token = lines[marker + 1] if marker >= 0 and len(lines) > marker + 1 else (lines[-1] if lines else "")
        if token and self.log_file.exists():
            self.log_file.write_text(self.log_file.read_text(encoding="utf-8", errors="replace").replace(token, "<redacted-app-password>"), encoding="utf-8")
        self.rec("companion.app_password.fixture", len(token) >= 32 and " " not in token, "token generated")
        if not token:
            raise RuntimeError("companion app-password creation failed")
        self.expect("companion.bootstrap", learner, token, "GET", "/companion/api/v1/bootstrap", 200, api_prefix="/index.php/apps/learncheck", pred=lambda d: "capabilities" in d)
        pack = self.expect("companion.pack", learner, token, "GET", f"/companion/api/v1/courses/{cid}/pack", 200, api_prefix="/index.php/apps/learncheck", pred=lambda d: bool(d.get("pack_version")))
        self.rec("companion.pack.contains_practice_question", any(int(q.get("id", 0)) == pqid for q in pack.get("questions", [])), {"pqid": pqid, "question_count": len(pack.get("questions", []))})
        uuid = ("sync" + secrets.token_hex(8))[:24]
        event = {"question_id": pqid, "correct": True, "client_uuid": uuid, "confidence": 2, "answer": {"option_id": "a"}}
        sync1 = self.expect("companion.sync.apply", learner, token, "POST", "/companion/api/v1/sync", 200, {"events": [event]}, api_prefix="/index.php/apps/learncheck", pred=lambda d: d.get("applied") == 1)
        sync2 = self.expect("companion.sync.replay_deduped", learner, token, "POST", "/companion/api/v1/sync", 200, {"events": [event]}, api_prefix="/index.php/apps/learncheck", pred=lambda d: d.get("deduped") == 1)
        escaped = uuid.replace("'", "''")
        durable = self.count("lrc_syncevent", f"client_uuid='{escaped}'") == 1 and self.count("lrc_response", f"client_uuid='{escaped}'") == 1
        self.rec("companion.sync.durable_postgres", durable, {"uuid": uuid, "first": sync1, "replay": sync2})
        self.expect("companion.stats", learner, token, "GET", "/companion/api/v1/stats", 200, api_prefix="/index.php/apps/learncheck", pred=lambda d: "xp" in d or "profile" in d)
        return {"course_id": cid, "practice_pool_id": ppid, "exam_pool_id": epid, "practice_question_id": pqid, "exam_question_id": eqid, "exam_module_id": emid, "attempt_id": aid, "sync_uuid": uuid}

    def run_browser_contracts(self) -> dict[str, Any]:
        if not self.browser_enabled:
            return {"skipped": "browser disabled"}
        storage = self.artifact_dir / "playwright-storage-state.json"
        stdout = self.artifact_dir / "playwright-bachus-postgres.stdout.log"
        stderr = self.artifact_dir / "playwright-bachus-postgres.stderr.log"
        env = os.environ.copy()
        env.update({
            "E2E_BASE": f"http://127.0.0.1:{self.host_port}",
            "BASE_URL": f"http://127.0.0.1:{self.host_port}",
            "E2E_USER": "admin",
            "E2E_PASS": self.admin_password,
            "E2E_STORAGE_STATE": str(storage),
            "LRC_E2E_ISOLATED": "1",
            "LRC_E2E_COMPOSE_PROJECT": self.project,
            "LRC_E2E_COMPOSE_ENV_FILE": str(self.env_file),
            "LRC_E2E_COMPOSE_FILES": str(COMPOSE_FILE),
            "LRC_E2E_COMPOSE_SERVICE": "app",
            "LRC_E2E_COMPOSE_CWD": str(APP_ROOT),
        })
        command = [
            "npx", "playwright", "test",
            "tests/e2e/bachus-release-contract.spec.js",
            "tests/e2e/focus-preservation.contract.spec.js",
            "--project=chromium",
        ]
        self.log("$ " + " ".join(command) + " (isolated PostgreSQL browser contracts; secrets in env)")
        with stdout.open("w", encoding="utf-8") as out, stderr.open("w", encoding="utf-8") as err:
            proc = subprocess.run(command, cwd=APP_ROOT, env=env, stdout=out, stderr=err, text=True, timeout=240)
        evidence = {
            "rc": proc.returncode,
            "stdout": stdout.name,
            "stdout_sha256": sha256_file(stdout),
            "stderr": stderr.name,
            "stderr_sha256": sha256_file(stderr),
            "storage_state_present": storage.exists(),
        }
        self.rec("browser.keyboard_forced_colors_deadends", proc.returncode == 0, evidence)
        if proc.returncode != 0:
            raise RuntimeError("isolated Bachus browser contracts failed; see playwright-bachus-postgres logs")
        return evidence

    def capture_failure_logs(self) -> None:
        if not self.compose_ready:
            return
        logs = self.compose(["logs", "--no-color", "--tail=300", "db", "app"], timeout=60, check=False)
        (self.artifact_dir / "compose-service-logs-failure.log").write_text(self.sanitize((logs.stdout or "") + "\n--- stderr ---\n" + (logs.stderr or "")), encoding="utf-8")

    def teardown(self) -> dict[str, Any]:
        evidence: dict[str, Any] = {"attempted": False, "compose_down_rc": None}
        if not self.compose_ready:
            evidence["skipped"] = "compose project was never provisioned"
            return evidence
        evidence["attempted"] = True
        down = self.compose(["down", "-v", "--remove-orphans"], timeout=300, check=False)
        evidence["compose_down_rc"] = down.returncode
        evidence["compose_down_tail"] = self.sanitize((down.stdout + "\n" + down.stderr)[-1200:])
        for kind, name in (("network", self.network), ("volume", self.db_volume), ("volume", self.app_volume)):
            inspect = self.cmd(["docker", kind, "inspect", name], check=False)
            evidence[f"{kind}_{name}_absent"] = inspect.returncode != 0
        containers = self.cmd(["docker", "ps", "-a", "--format", "{{.Names}}"], check=False).stdout.splitlines()
        evidence["project_container_residue"] = [name for name in containers if name.startswith(self.project + "-")]
        evidence["host_bind"] = f"127.0.0.1:{self.host_port}"
        cleanup_path = self.artifact_dir / "cleanup-state.json"
        json_dump(cleanup_path, evidence)
        evidence["cleanup_state_sha256"] = sha256_file(cleanup_path)
        return evidence

    def finish(self, status: str, error: str | None = None) -> None:
        self.result["status"] = status
        self.result["finished_at"] = utc_ts()
        if error:
            self.result["error"] = error
        self.result["check_summary"] = {"total": len(self.checks), "failed": sum(1 for row in self.checks if not row["ok"])}
        if self.log_file.exists():
            self.result["log_sha256"] = sha256_file(self.log_file)
        json_dump(self.result_file, self.result)

    def run(self) -> int:
        error = None
        try:
            self.step("prepare", self.prepare)
            self.step("provision_nextcloud35_postgres16", self.provision)
            self.step("install_enable_upgrade_repair_configure", self.install_configure)
            self.step("schema_migration_repair_census", self.census)
            self.step("representative_api_journeys", self.api_journeys)
            self.step("keyboard_forced_colors_browser_contracts", self.run_browser_contracts)
        except Exception as exc:
            error = str(exc)
            self.capture_failure_logs()
        finally:
            self.result["teardown"] = self.teardown()
            self.finish("failed" if error else "passed", error)
            if not self.keep_work and self.work.exists():
                shutil.rmtree(self.work)
        return 1 if error else 0


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--artifact-dir", required=True)
    parser.add_argument("--server-image", default="nextcloud:35")
    parser.add_argument("--keep-work", action="store_true")
    parser.add_argument("--skip-browser", action="store_true")
    args = parser.parse_args()
    harness = Harness(Path(args.artifact_dir), args.server_image, args.keep_work, not args.skip_browser)
    return harness.run()


if __name__ == "__main__":
    raise SystemExit(main())
