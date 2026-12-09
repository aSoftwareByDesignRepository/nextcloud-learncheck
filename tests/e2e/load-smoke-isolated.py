#!/usr/bin/env python3
"""
Isolated production-like LearnCheck exam-submit load harness.

Creates a throwaway MariaDB + Nextcloud compose project, exposes Apache only on
an ephemeral localhost port, runs the real HTTP exam-submit load smoke against
it, samples container/host resource usage, and destroys the project, network,
and volumes in finally. The harness refuses shared-instance identities.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import secrets
import shutil
import socket
import subprocess
import sys
import threading
import time
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Callable

APP_ROOT = Path(__file__).resolve().parents[2]
COMPOSE_FILE = APP_ROOT / "tests" / "fixtures" / "uninstall-stack" / "mariadb.yml"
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


def parse_mib(mem_usage: str) -> float | None:
    match = re.match(r"\s*([0-9.]+)\s*([KMGT]iB)", mem_usage or "")
    if not match:
        return None
    value = float(match.group(1))
    unit = match.group(2)
    factor = {"KiB": 1 / 1024, "MiB": 1, "GiB": 1024, "TiB": 1024 * 1024}[unit]
    return value * factor


class Harness:
    def __init__(self, artifact_dir: Path, users: int, server_image: str, keep_work: bool, setup_concurrency: int, provision_parallelism: int, run_prefix: str) -> None:
        self.artifact_dir = artifact_dir.resolve()
        self.users = users
        self.server_image = server_image
        self.keep_work = keep_work
        self.setup_concurrency = setup_concurrency
        self.provision_parallelism = provision_parallelism
        prefix = "".join(ch for ch in run_prefix.lower() if ("a" <= ch <= "z") or ("0" <= ch <= "9")) or "lrcld"
        self.run_id = prefix + datetime.now(timezone.utc).strftime("%H%M%S") + secrets.token_hex(3)
        self.project = self.run_id
        self.network = self.run_id + "net"
        self.db_volume = self.run_id + "db"
        self.app_volume = self.run_id + "app"
        self.host_port = free_localhost_port()
        self.work = self.artifact_dir / "work"
        self.custom_apps = self.work / "custom_apps"
        self.pristine = self.work / "pristine" / APP_ID
        self.env_file = self.work / "compose.env"
        self.ports_file = self.work / "localhost-port.yml"
        self.log_file = self.artifact_dir / "load-smoke-isolated.log"
        self.node_stdout_file = self.artifact_dir / "load-smoke-node.stdout.log"
        self.node_stderr_file = self.artifact_dir / "load-smoke-node.stderr.log"
        self.stats_file = self.artifact_dir / "resource-samples.jsonl"
        self.result_file = self.artifact_dir / "load-smoke-isolated-result.json"
        self.db_password = secret()
        self.db_root_password = secret()
        self.admin_password = secret()
        self.compose_ready = False
        self.stats_stop = threading.Event()
        self.stats_thread: threading.Thread | None = None
        self.result: dict[str, Any] = {
            "app": APP_ID,
            "kind": "isolated_exam_submit_release_load",
            "status": "running",
            "started_at": utc_ts(),
            "scale": {"users": users, "submit_concurrency": users, "release_contract_users": 500},
            "compose": {
                "project": self.project,
                "network": self.network,
                "db_volume": self.db_volume,
                "app_volume": self.app_volume,
                "server_image": self.server_image,
                "database_image": "mariadb:10.11",
                "host_bind": f"127.0.0.1:{self.host_port}",
                "shared_service_names_never_used": sorted(SHARED_EXACT_NAMES),
            },
            "steps": [],
        }

    def log(self, message: str) -> None:
        self.artifact_dir.mkdir(parents=True, exist_ok=True)
        with self.log_file.open("a", encoding="utf-8") as fh:
            fh.write(f"[{utc_ts()}] {message}\n")

    def sanitize(self, text: str) -> str:
        for value in (self.db_password, self.db_root_password, self.admin_password):
            if value:
                text = text.replace(value, "<redacted>")
        return text

    def cmd(self, args: list[str], *, cwd: Path | None = None, timeout: int = 120, check: bool = True, input_text: str | None = None, env: dict[str, str] | None = None) -> subprocess.CompletedProcess[str]:
        rendered = " ".join(str(a) for a in args)
        self.log("$ " + self.sanitize(rendered))
        proc = subprocess.run(args, cwd=str(cwd) if cwd else None, input=input_text, text=True, capture_output=True, timeout=timeout, env=env)
        out = self.sanitize(proc.stdout or "")
        err = self.sanitize(proc.stderr or "")
        self.log(f"rc={proc.returncode}\nstdout:\n{out[-4000:]}\nstderr:\n{err[-4000:]}")
        if check and proc.returncode != 0:
            raise RuntimeError(f"command failed rc={proc.returncode}: {rendered}\n{err[-1200:]}")
        return proc

    def compose(self, args: list[str], *, timeout: int = 120, check: bool = True) -> subprocess.CompletedProcess[str]:
        compose_args = ["docker", "compose", "--project-name", self.project, "--env-file", str(self.env_file), "-f", str(COMPOSE_FILE), "-f", str(self.ports_file), *args]
        return self.cmd(compose_args, timeout=timeout, check=check)

    def occ(self, args: list[str], *, timeout: int = 120, check: bool = True) -> str:
        proc = self.compose(["exec", "-T", "-u", "www-data", "app", "php", "occ", *args], timeout=timeout, check=check)
        return proc.stdout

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

    def prepare(self) -> dict[str, Any]:
        if self.run_id in SHARED_EXACT_NAMES or self.network in SHARED_EXACT_NAMES or self.run_id.startswith("nextcloud"):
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
            "DB_ROOT_PASSWORD": self.db_root_password,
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
        self.ports_file.write_text("services:\n  app:\n    ports:\n      - \"127.0.0.1:${HOST_PORT}:80\"\n", encoding="utf-8")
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
        if status.get("installed") is not True:
            raise RuntimeError(f"isolated Nextcloud did not report installed:true: {status}")
        enable = self.occ(["app:enable", APP_ID], timeout=180)
        upgrade = self.occ(["upgrade"], timeout=300)
        mpm = self.compose(["exec", "-T", "app", "sh", "-lc", "apache2ctl -V 2>/dev/null | grep 'Server MPM' || true; grep -R '^MaxRequestWorkers' /etc/apache2/mods-enabled/mpm_prefork.conf 2>/dev/null || true"], check=False).stdout.strip()
        uname = self.cmd(["uname", "-a"], check=False).stdout.strip()
        meminfo = Path("/proc/meminfo").read_text(encoding="utf-8")
        memrow = {key: int(value) for key, value in re.findall(r"^(MemTotal|MemAvailable):\s+(\d+) kB", meminfo, re.M)}
        return {
            "status": status,
            "enable_tail": enable[-300:],
            "upgrade_tail": upgrade[-300:], "apache_mpm": mpm,
            "environment": {
                "server": self.image_evidence(self.server_image),
                "database": self.image_evidence("mariadb:10.11"),
                "host_uname": uname,
                "host_cpus": os.cpu_count(),
                "host_meminfo_kib": memrow,
            },
        }

    def sample_stats(self) -> None:
        while not self.stats_stop.is_set():
            sample: dict[str, Any] = {"ts": utc_ts(), "monotonic": time.monotonic()}
            try:
                ids = self.compose(["ps", "-q"], timeout=20, check=False).stdout.split()
                if ids:
                    stats = subprocess.run(["docker", "stats", "--no-stream", "--format", "{{json .}}", *ids], text=True, capture_output=True, timeout=20)
                    sample["containers"] = [json.loads(line) for line in stats.stdout.splitlines() if line.strip()]
                with open("/proc/loadavg", "r", encoding="utf-8") as fh:
                    sample["loadavg"] = fh.read().strip()
                with open("/proc/meminfo", "r", encoding="utf-8") as fh:
                    mem = fh.read()
                sample["meminfo"] = {key: int(value) for key, value in re.findall(r"^(MemTotal|MemAvailable|MemFree|Buffers|Cached):\s+(\d+) kB", mem, re.M)}
            except Exception as exc:  # sampling is evidence, never the measurement's failure driver
                sample["error"] = str(exc)
            with self.stats_file.open("a", encoding="utf-8") as fh:
                fh.write(json.dumps(sample, sort_keys=True) + "\n")
            self.stats_stop.wait(2.0)

    def summarize_stats(self) -> dict[str, Any]:
        summary: dict[str, Any] = {"samples": 0, "containers": {}, "host_max_load1": None, "host_min_mem_available_kib": None}
        if not self.stats_file.exists():
            return summary
        for line in self.stats_file.read_text(encoding="utf-8").splitlines():
            try:
                sample = json.loads(line)
            except json.JSONDecodeError:
                continue
            summary["samples"] += 1
            try:
                load1 = float(str(sample.get("loadavg", "")).split()[0])
                summary["host_max_load1"] = load1 if summary["host_max_load1"] is None else max(summary["host_max_load1"], load1)
            except Exception:
                pass
            available = sample.get("meminfo", {}).get("MemAvailable")
            if isinstance(available, int):
                summary["host_min_mem_available_kib"] = available if summary["host_min_mem_available_kib"] is None else min(summary["host_min_mem_available_kib"], available)
            for container in sample.get("containers", []):
                name = container.get("Name", "unknown")
                row = summary["containers"].setdefault(name, {"max_cpu_percent": 0.0, "max_memory_mib": 0.0, "max_pids": 0})
                try:
                    row["max_cpu_percent"] = max(row["max_cpu_percent"], float(str(container.get("CPUPerc", "0")).rstrip("%")))
                except ValueError:
                    pass
                mib = parse_mib(str(container.get("MemUsage", "")))
                if mib is not None:
                    row["max_memory_mib"] = max(row["max_memory_mib"], round(mib, 3))
                try:
                    row["max_pids"] = max(row["max_pids"], int(container.get("PIDs", 0)))
                except (TypeError, ValueError):
                    pass
        return summary

    def execute_load(self) -> dict[str, Any]:
        env = os.environ.copy()
        env.update({
            "E2E_BASE": f"http://127.0.0.1:{self.host_port}",
            "E2E_USER": "admin",
            "E2E_PASS": self.admin_password,
            "LRC_LOAD_USERS": str(self.users),
            "LRC_LOAD_CONCURRENCY": str(self.users),
            "LRC_LOAD_SETUP_CONCURRENCY": str(self.setup_concurrency),
            "LRC_LOAD_PROVISION_PARALLELISM": str(self.provision_parallelism),
            "LRC_LOAD_COMPOSE_PROJECT": self.project,
            "LRC_LOAD_COMPOSE_SERVICE": "app",
            "LRC_LOAD_COMPOSE_ENV_FILE": str(self.env_file),
            "LRC_LOAD_COMPOSE_FILES": f"{COMPOSE_FILE},{self.ports_file}",
            "LRC_LOAD_SKIP_INSTANCE_LOCK": "1",
            "LRC_LOAD_SKIP_FIXTURE_CLEANUP": "1",
            "LRC_LOAD_MARK_PREFIX": "lrciso",
        })
        command = ["node", str(APP_ROOT / "tests" / "e2e" / "load-smoke-exam-submit.mjs")]
        self.log("$ " + " ".join(command) + " (env secrets redacted)")
        self.stats_file.touch()
        self.stats_stop.clear()
        self.stats_thread = threading.Thread(target=self.sample_stats, name="load-resource-sampler", daemon=True)
        self.stats_thread.start()
        started = time.monotonic()
        try:
            with self.node_stdout_file.open("w", encoding="utf-8") as out, self.node_stderr_file.open("w", encoding="utf-8") as err:
                proc = subprocess.run(command, cwd=APP_ROOT, env=env, stdout=out, stderr=err, text=True, timeout=90 * 60)
        finally:
            self.stats_stop.set()
            if self.stats_thread:
                self.stats_thread.join(timeout=10)
        duration = time.monotonic() - started
        stdout_text = self.node_stdout_file.read_text(encoding="utf-8", errors="replace") if self.node_stdout_file.exists() else ""
        stderr_text = self.node_stderr_file.read_text(encoding="utf-8", errors="replace") if self.node_stderr_file.exists() else ""
        parsed = None
        try:
            parsed = json.loads(stdout_text)
        except json.JSONDecodeError:
            pass
        return {
            "rc": proc.returncode,
            "duration_ms": round(duration * 1000, 3),
            "parsed": parsed,
            "stdout_tail": self.sanitize(stdout_text[-3000:]),
            "stderr_tail": self.sanitize(stderr_text[-3000:]),
            "resource_summary": self.summarize_stats(),
            "isolation": {
                "instance_lock_skipped_because_stack_is_ephemeral": True,
                "per_user_cleanup_skipped_because_compose_volumes_are_destroyed": True,
                "host_bind_localhost_only": True,
            },
        }

    def capture_compose_failure_logs(self) -> None:
        if not self.compose_ready:
            return
        path = self.artifact_dir / "compose-service-logs-failure.log"
        logs = self.compose(["logs", "--no-color", "--tail=300", "db", "app"], timeout=60, check=False)
        path.write_text(self.sanitize((logs.stdout or "") + "\n--- stderr ---\n" + (logs.stderr or "")), encoding="utf-8")
        self.log(f"captured compose service failure logs to {path.name}")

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
        evidence["passed"] = down.returncode == 0 and evidence[f"network_{self.network}_absent"] and evidence[f"volume_{self.db_volume}_absent"] and evidence[f"volume_{self.app_volume}_absent"] and evidence["project_container_residue"] == []
        return evidence

    def run(self) -> int:
        load: dict[str, Any] | None = None
        try:
            self.step("prepare_unique_isolated_source_and_compose_identity", self.prepare)
            self.step("provision_isolated_nextcloud35_mariadb_stack", self.provision)
            load = self.step("execute_exam_submit_load_measurement", self.execute_load)
            self.result["load"] = load
            parsed = load.get("parsed") or {}
            if load.get("rc") == 0 and parsed.get("pass") is True:
                self.result["status"] = "passed"
            else:
                self.result["status"] = "failed"
                self.result["error"] = "load measurement did not pass its contract; inspect load.parsed/statuses/latencies"
        except Exception as exc:
            self.result["status"] = "failed"
            self.result["error"] = str(exc)
        finally:
            if self.result["status"] == "failed":
                try:
                    self.capture_compose_failure_logs()
                except Exception as log_exc:
                    self.log(f"compose failure log capture failed: {log_exc}")
            teardown = self.teardown()
            self.result["teardown"] = teardown
            if self.result["status"] == "passed" and not teardown.get("passed"):
                self.result["status"] = "failed"
                self.result["error"] = "isolated stack teardown/residue verification failed"
            self.result["finished_at"] = utc_ts()
            artifacts: dict[str, Any] = {}
            for key, path in (("log", self.log_file), ("node_stdout", self.node_stdout_file), ("node_stderr", self.node_stderr_file), ("resource_samples", self.stats_file), ("compose_failure_logs", self.artifact_dir / "compose-service-logs-failure.log")):
                if path.exists():
                    artifacts[key] = {"path": path.name, "sha256": sha256_file(path)}
            if (self.artifact_dir / "compose-environment.redacted.json").exists():
                artifacts["compose_environment_redacted"] = {"path": "compose-environment.redacted.json", "sha256": sha256_file(self.artifact_dir / "compose-environment.redacted.json")}
            self.result["artifacts"] = artifacts
            json_dump(self.result_file, self.result)
            if not self.keep_work and self.work.exists():
                shutil.rmtree(self.work)
        print(json.dumps({"status": self.result["status"], "result": str(self.result_file), "log": str(self.log_file), "compose": self.result["compose"], "teardown_passed": self.result.get("teardown", {}).get("passed"), "load_pass": (load or {}).get("parsed", {}).get("pass") if load else None}, indent=2, sort_keys=True))
        return 0 if self.result["status"] == "passed" else 1


def main() -> int:
    parser = argparse.ArgumentParser(description="Run the isolated LearnCheck exam-submit load measurement.")
    parser.add_argument("--artifact-dir", required=True, type=Path)
    parser.add_argument("--users", type=int, default=500)
    parser.add_argument("--server-image", default="nextcloud:35")
    parser.add_argument("--setup-concurrency", type=int, default=40)
    parser.add_argument("--provision-parallelism", type=int, default=24)
    parser.add_argument("--keep-work", action="store_true")
    parser.add_argument("--run-prefix", default="lrcld")
    args = parser.parse_args()
    if args.users < 1:
        raise SystemExit("--users must be positive")
    return Harness(args.artifact_dir, args.users, args.server_image, args.keep_work, args.setup_concurrency, args.provision_parallelism, args.run_prefix).run()


if __name__ == "__main__":
    sys.exit(main())
