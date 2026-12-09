#!/usr/bin/env python3
"""
LearnCheck isolated uninstall/reinstall round-trip harness.

Runs a throwaway MariaDB + Nextcloud compose project, installs the committed
learncheck app into writable custom_apps, and proves:
  disable preserves schema/data -> re-enable keeps it -> explicit app removal
  drops every lrc_* table/migration/appconfig/backup snapshot -> reinstall
  recreates schema -> a real post-reinstall seed write succeeds.

The harness intentionally refuses shared-instance names and tears down only the
unique compose project, network, and volumes it created.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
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


class Harness:
    def __init__(self, artifact_dir: Path, keep_work: bool, server_image: str) -> None:
        self.artifact_dir = artifact_dir.resolve()
        self.keep_work = keep_work
        self.server_image = server_image
        self.run_id = "lrcur" + datetime.now(timezone.utc).strftime("%H%M%S") + secrets.token_hex(3)
        self.project = self.run_id
        self.network = self.run_id + "net"
        self.db_volume = self.run_id + "db"
        self.app_volume = self.run_id + "app"
        self.work = self.artifact_dir / "work"
        self.custom_apps = self.work / "custom_apps"
        self.pristine = self.work / "pristine" / APP_ID
        self.env_file = self.work / "compose.env"
        self.log_file = self.artifact_dir / "uninstall-reinstall-isolated.log"
        self.result_file = self.artifact_dir / "uninstall-reinstall-isolated-result.json"
        self.db_password = secret()
        self.db_root_password = secret()
        self.admin_password = secret()
        self.compose_ready = False
        self.result: dict[str, Any] = {
            "app": APP_ID,
            "kind": "isolated_uninstall_reinstall_round_trip",
            "status": "running",
            "started_at": utc_ts(),
            "compose": {
                "project": self.project,
                "network": self.network,
                "db_volume": self.db_volume,
                "app_volume": self.app_volume,
                "server_image": self.server_image,
                "database_image": "mariadb:10.11",
                "shared_service_names_never_used": sorted(SHARED_EXACT_NAMES),
            },
            "steps": [],
            "censuses": {},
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

    def cmd(
        self,
        args: list[str],
        *,
        cwd: Path | None = None,
        timeout: int = 120,
        check: bool = True,
        input_text: str | None = None,
    ) -> subprocess.CompletedProcess[str]:
        rendered = " ".join(str(a) for a in args)
        self.log("$ " + self.sanitize(rendered))
        proc = subprocess.run(
            args,
            cwd=str(cwd) if cwd else None,
            input=input_text,
            text=True,
            capture_output=True,
            timeout=timeout,
        )
        out = self.sanitize(proc.stdout or "")
        err = self.sanitize(proc.stderr or "")
        self.log(f"rc={proc.returncode}\nstdout:\n{out}\nstderr:\n{err}")
        if check and proc.returncode != 0:
            raise RuntimeError(f"command failed rc={proc.returncode}: {rendered}\n{err[-1200:]}")
        return proc

    def compose(self, args: list[str], *, timeout: int = 120, check: bool = True) -> subprocess.CompletedProcess[str]:
        return self.cmd(
            [
                "docker",
                "compose",
                "--project-name",
                self.project,
                "--env-file",
                str(self.env_file),
                "-f",
                str(COMPOSE_FILE),
                *args,
            ],
            timeout=timeout,
            check=check,
        )

    def occ(self, args: list[str], *, timeout: int = 120, check: bool = True) -> str:
        proc = self.compose(
            ["exec", "-T", "-u", "www-data", "app", "php", "occ", *args],
            timeout=timeout,
            check=check,
        )
        return proc.stdout

    def app_shell(self, script: str, *, check: bool = True) -> str:
        proc = self.compose(["exec", "-T", "-u", "www-data", "app", "sh", "-lc", script], check=check)
        return proc.stdout.strip()

    def db_sql(self, sql: str, *, check: bool = True) -> str:
        proc = self.compose(
            [
                "exec",
                "-T",
                "-e",
                f"MYSQL_PWD={self.db_password}",
                "db",
                "mariadb",
                "--batch",
                "--raw",
                "--skip-column-names",
                "-u",
                "nextcloud",
                "nextcloud",
                "-e",
                sql,
            ],
            check=check,
        )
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
        if self.run_id in SHARED_EXACT_NAMES or self.network in SHARED_EXACT_NAMES:
            raise RuntimeError("generated harness identity collides with shared-instance names")
        if self.run_id.startswith("nextcloud") or "leistungserfassung" in self.run_id:
            raise RuntimeError("generated harness identity is not sufficiently isolated from shared names")
        for kind, name in (("network", self.network), ("volume", self.db_volume), ("volume", self.app_volume)):
            inspect = self.cmd(["docker", kind, "inspect", name], check=False)
            if inspect.returncode == 0:
                raise RuntimeError(f"refusing to reuse existing {kind} {name}")
        containers = self.cmd(["docker", "ps", "-a", "--format", "{{.Names}}"], check=True).stdout.splitlines()
        collisions = [name for name in containers if name.startswith(self.project + "-")]
        if collisions:
            raise RuntimeError(f"refusing to reuse compose project containers: {collisions}")

        self.artifact_dir.mkdir(parents=True, exist_ok=True)
        if self.work.exists():
            shutil.rmtree(self.work)
        (self.work / "package").mkdir(parents=True)
        self.custom_apps.mkdir(parents=True)
        self.pristine.parent.mkdir(parents=True)

        ignore = shutil.ignore_patterns(
            ".git",
            ".phpunit.result.cache",
            "node_modules",
            "playwright-report",
            "test-results",
            "vendor",
        )
        shutil.copytree(APP_ROOT, self.pristine, ignore=ignore, symlinks=True)
        git_head = self.cmd(["git", "-C", str(APP_ROOT), "rev-parse", "HEAD"], check=True).stdout.strip()
        git_porcelain = self.cmd(["git", "-C", str(APP_ROOT), "status", "--porcelain=v1"], check=True).stdout
        composer = self.cmd(
            ["composer", "install", "--no-dev", "--no-interaction", "--no-plugins", "--no-scripts", "--prefer-dist"],
            cwd=self.pristine,
            timeout=240,
        )
        self.copy_app_to_custom_apps()
        env = {
            "DB_PASSWORD": self.db_password,
            "DB_ROOT_PASSWORD": self.db_root_password,
            "ADMIN_PASSWORD": self.admin_password,
            "SERVER_IMAGE": self.server_image,
            "CUSTOM_APPS_DIR": str(self.custom_apps),
            "NETWORK_NAME": self.network,
            "DB_VOLUME_NAME": self.db_volume,
            "APP_VOLUME_NAME": self.app_volume,
        }
        self.env_file.write_text("".join(f"{key}={value}\n" for key, value in env.items()), encoding="utf-8")
        self.env_file.chmod(0o600)
        redacted = {key: ("<redacted>" if "PASSWORD" in key else value) for key, value in env.items()}
        json_dump(self.artifact_dir / "compose-environment.redacted.json", redacted)
        self.compose_ready = True
        return {
            "run_id": self.run_id,
            "composer_tail": composer.stdout[-500:],
            "git_head": git_head,
            "git_porcelain": git_porcelain,
            "source_copy": "working tree without .git/vendor/node_modules/test outputs + composer install --no-dev",
        }

    def copy_app_to_custom_apps(self) -> None:
        target = self.custom_apps / APP_ID
        if target.exists():
            shutil.rmtree(target)
        shutil.copytree(self.pristine, target, symlinks=True)
        for root, dirs, files in os.walk(target):
            for dirname in dirs:
                os.chmod(Path(root) / dirname, 0o777)
            for filename in files:
                os.chmod(Path(root) / filename, 0o666)
        os.chmod(target, 0o777)
        os.chmod(self.custom_apps, 0o777)

    def provision(self) -> dict[str, Any]:
        self.compose(["up", "-d", "--wait"], timeout=600)
        status_raw = self.occ(["status", "--output=json"], timeout=60)
        status = json.loads(status_raw)
        if status.get("installed") is not True:
            raise RuntimeError(f"isolated Nextcloud did not report installed:true: {status}")
        ps = self.compose(["ps", "--format", "json"], check=True).stdout
        return {"status": status, "ps_json": ps[-2000:]}

    def install_initial(self) -> dict[str, str]:
        enable = self.occ(["app:enable", APP_ID], timeout=180)
        upgrade = self.occ(["upgrade"], timeout=300)
        seed = self.occ([f"{APP_ID}:seed-demo", "admin"], timeout=180)
        backup = self.occ([f"{APP_ID}:upgrade-backup", "create", "--reason=isolated-uninstall-roundtrip"], timeout=240)
        return {
            "enable_tail": enable[-400:],
            "upgrade_tail": upgrade[-400:],
            "seed_tail": seed[-400:],
            "backup_tail": backup[-400:],
        }

    def census(self, phase: str) -> dict[str, Any]:
        expected = self.expected_logical_tables()
        physical_expected = sorted("oc_" + table for table in expected)
        all_tables = [line.strip() for line in self.db_sql(
            "SELECT table_name FROM information_schema.tables WHERE table_schema='nextcloud' ORDER BY table_name"
        ).splitlines() if line.strip()]
        lrc_tables = sorted(table for table in all_tables if table.startswith("oc_lrc_"))
        expected_set = set(physical_expected)
        present_expected = sorted(table for table in lrc_tables if table in expected_set)
        missing = sorted(table for table in physical_expected if table not in lrc_tables)
        unexpected = sorted(table for table in lrc_tables if table not in expected_set)
        row_counts: dict[str, int] = {}
        for physical in present_expected:
            if not re.fullmatch(r"oc_lrc_[a-z0-9_]+", physical):
                raise RuntimeError(f"unsafe table name in census: {physical}")
            raw = self.db_sql(f"SELECT COUNT(*) FROM `{physical}`").strip()
            row_counts[physical] = int(raw or "0")
        def scalar(sql: str) -> int:
            raw = self.db_sql(sql).strip()
            return int(raw or "0")
        backup_probe = self.app_shell(
            "for d in /var/www/html/data/appdata_*/learncheck/upgrade-backups; do "
            "if [ -d \"$d\" ]; then echo yes; exit 0; fi; done; echo no",
            check=False,
        )
        files_probe = self.app_shell(
            "if [ -f /var/www/html/custom_apps/learncheck/appinfo/info.xml ]; then echo yes; else echo no; fi",
            check=False,
        )
        census = {
            "phase": phase,
            "captured_at": utc_ts(),
            "database": {
                "expected_physical_table_count": len(physical_expected),
                "lrc_table_count": len(lrc_tables),
                "lrc_tables": lrc_tables,
                "missing_expected": missing,
                "unexpected_lrc_tables": unexpected,
                "row_counts": row_counts,
                "demo_course_rows": row_counts.get("oc_lrc_course", 0),
                "migration_rows": scalar("SELECT COUNT(*) FROM oc_migrations WHERE app='learncheck'"),
                "appconfig_rows": scalar("SELECT COUNT(*) FROM oc_appconfig WHERE appid='learncheck'"),
                "core_tables_present": {
                    "oc_users": "oc_users" in all_tables,
                    "oc_migrations": "oc_migrations" in all_tables,
                    "oc_appconfig": "oc_appconfig" in all_tables,
                },
                "all_table_count": len(all_tables),
            },
            "filesystem": {
                "app_info_xml_present": files_probe == "yes",
                "upgrade_backup_root_present": backup_probe == "yes",
            },
        }
        census["sha256"] = hashlib.sha256(
            json.dumps(census, sort_keys=True, separators=(",", ":")).encode("utf-8")
        ).hexdigest()
        path = self.artifact_dir / f"census-{phase}.json"
        json_dump(path, census)
        self.result["censuses"][phase] = {"path": path.name, "sha256": sha256_file(path)}
        return census

    @staticmethod
    def assert_initial_census(census: dict[str, Any], phase: str) -> None:
        db = census["database"]
        if db["missing_expected"]:
            raise RuntimeError(f"{phase}: missing expected lrc tables: {db['missing_expected']}")
        if db["unexpected_lrc_tables"]:
            raise RuntimeError(f"{phase}: unexpected lrc tables: {db['unexpected_lrc_tables']}")
        if db["migration_rows"] < 1:
            raise RuntimeError(f"{phase}: no learncheck migration rows")
        if db["demo_course_rows"] < 1:
            raise RuntimeError(f"{phase}: demo fixture rows absent")
        if not census["filesystem"]["upgrade_backup_root_present"]:
            raise RuntimeError(f"{phase}: manual upgrade backup snapshot root absent")
        if not census["filesystem"]["app_info_xml_present"]:
            raise RuntimeError(f"{phase}: app source missing")

    def assert_disable_preserved(self, before: dict[str, Any], after: dict[str, Any]) -> None:
        self.assert_initial_census(after, "post_disable")
        if after["database"]["row_counts"] != before["database"]["row_counts"]:
            raise RuntimeError("disable changed lrc row counts; data preservation contract failed")
        if after["database"]["migration_rows"] != before["database"]["migration_rows"]:
            raise RuntimeError("disable changed learncheck migration rows")

    def assert_remove_dropped(self, census: dict[str, Any]) -> None:
        db = census["database"]
        if db["lrc_tables"]:
            raise RuntimeError(f"post_remove: lrc tables survived removal: {db['lrc_tables']}")
        if db["migration_rows"] != 0:
            raise RuntimeError("post_remove: learncheck migration rows survived")
        if db["appconfig_rows"] != 0:
            raise RuntimeError("post_remove: learncheck appconfig rows survived")
        if census["filesystem"]["upgrade_backup_root_present"]:
            raise RuntimeError("post_remove: upgrade backup root survived")
        if census["filesystem"]["app_info_xml_present"]:
            raise RuntimeError("post_remove: app files were not deleted from writable custom_apps")
        if not all(db["core_tables_present"].values()):
            raise RuntimeError("post_remove: core Nextcloud tables were damaged")

    def assert_reinstalled(self, census: dict[str, Any], *, expect_empty: bool = True) -> None:
        db = census["database"]
        if db["missing_expected"]:
            raise RuntimeError(f"post_reinstall: schema incomplete: {db['missing_expected']}")
        if db["unexpected_lrc_tables"]:
            raise RuntimeError(f"post_reinstall: unexpected lrc tables: {db['unexpected_lrc_tables']}")
        if db["migration_rows"] < 1:
            raise RuntimeError("post_reinstall: migrations did not rerun")
        if expect_empty and db["demo_course_rows"] != 0:
            raise RuntimeError("post_reinstall: removed data unexpectedly resurrected")
        if not census["filesystem"]["app_info_xml_present"]:
            raise RuntimeError("post_reinstall: app source missing after recopy")

    def execute_round_trip(self) -> dict[str, Any]:
        pre_disable = self.step("census_pre_disable", lambda: self.census("pre-disable"))
        self.step("assert_pre_disable_fixture", lambda: self.assert_initial_census(pre_disable, "pre_disable"))

        disable_out = self.step("occ_app_disable", lambda: self.occ(["app:disable", APP_ID], timeout=180))
        post_disable = self.step("census_post_disable", lambda: self.census("post-disable"))
        self.step("assert_disable_preserves_data", lambda: self.assert_disable_preserved(pre_disable, post_disable))

        enable_out = self.step("occ_app_reenable", lambda: self.occ(["app:enable", APP_ID], timeout=180))
        post_reenable = self.step("census_post_reenable", lambda: self.census("post-reenable"))
        self.step(
            "assert_reenable_keeps_data",
            lambda: self.assert_disable_preserved(post_disable, post_reenable),
        )

        remove_out = self.step("occ_app_remove", lambda: self.occ(["app:remove", APP_ID], timeout=240))
        post_remove = self.step("census_post_remove", lambda: self.census("post-remove"))
        self.step("assert_remove_drops_app_data_only", lambda: self.assert_remove_dropped(post_remove))

        self.step("recopy_committed_app_source", self.copy_app_to_custom_apps)
        reinstall_enable = self.step("occ_app_reinstall_enable", lambda: self.occ(["app:enable", APP_ID], timeout=180))
        reinstall_upgrade = self.step("occ_reinstall_upgrade", lambda: self.occ(["upgrade"], timeout=300))
        post_reinstall = self.step("census_post_reinstall", lambda: self.census("post-reinstall"))
        self.step("assert_reinstall_recreates_schema", lambda: self.assert_reinstalled(post_reinstall))

        smoke_seed = self.step("post_reinstall_seed_write_smoke", lambda: self.occ([f"{APP_ID}:seed-demo", "admin"], timeout=180))
        post_smoke = self.step("census_post_reinstall_smoke", lambda: self.census("post-reinstall-smoke"))
        def assert_smoke() -> None:
            self.assert_reinstalled(post_smoke, expect_empty=False)
            if post_smoke["database"]["demo_course_rows"] < 1:
                raise RuntimeError("post-reinstall seed write did not persist demo course rows")
        self.step("assert_post_reinstall_write_persisted", assert_smoke)
        return {
            "disable_tail": disable_out[-300:],
            "reenable_tail": enable_out[-300:],
            "remove_tail": remove_out[-500:],
            "reinstall_enable_tail": reinstall_enable[-300:],
            "reinstall_upgrade_tail": reinstall_upgrade[-300:],
            "smoke_seed_tail": smoke_seed[-300:],
        }

    def teardown(self) -> dict[str, Any]:
        evidence: dict[str, Any] = {"attempted": False, "compose_down_rc": None}
        if not self.compose_ready:
            evidence["skipped"] = "compose project was never provisioned"
            return evidence
        evidence["attempted"] = True
        down = self.compose(["down", "-v", "--remove-orphans"], timeout=240, check=False)
        evidence["compose_down_rc"] = down.returncode
        evidence["compose_down_tail"] = self.sanitize((down.stdout + "\n" + down.stderr)[-1200:])
        for kind, name in (("network", self.network), ("volume", self.db_volume), ("volume", self.app_volume)):
            inspect = self.cmd(["docker", kind, "inspect", name], check=False)
            evidence[f"{kind}_{name}_absent"] = inspect.returncode != 0
        containers = self.cmd(["docker", "ps", "-a", "--format", "{{.Names}}"], check=False).stdout.splitlines()
        evidence["project_container_residue"] = [name for name in containers if name.startswith(self.project + "-")]
        evidence["passed"] = (
            down.returncode == 0
            and evidence[f"network_{self.network}_absent"]
            and evidence[f"volume_{self.db_volume}_absent"]
            and evidence[f"volume_{self.app_volume}_absent"]
            and evidence["project_container_residue"] == []
        )
        return evidence

    def run(self) -> int:
        try:
            self.step("prepare_unique_isolated_source_and_compose_identity", self.prepare)
            self.step("provision_isolated_stack", self.provision)
            self.step("install_seed_and_backup_initial_app", self.install_initial)
            proof = self.step("execute_disable_remove_reinstall_round_trip", self.execute_round_trip)
            self.result["proof"] = proof
            self.result["status"] = "passed"
        except Exception as exc:
            self.result["status"] = "failed"
            self.result["error"] = str(exc)
        finally:
            teardown = self.teardown()
            self.result["teardown"] = teardown
            if self.result["status"] == "passed" and not teardown.get("passed"):
                self.result["status"] = "failed"
                self.result["error"] = "isolated stack teardown/residue verification failed"
            self.result["finished_at"] = utc_ts()
            if self.log_file.exists():
                self.result["artifacts"] = {
                    "log": {"path": self.log_file.name, "sha256": sha256_file(self.log_file)},
                    "result": {"path": self.result_file.name},
                    "compose_environment_redacted": {
                        "path": "compose-environment.redacted.json",
                        "sha256": sha256_file(self.artifact_dir / "compose-environment.redacted.json")
                        if (self.artifact_dir / "compose-environment.redacted.json").exists() else None,
                    },
                }
            json_dump(self.result_file, self.result)
            if not self.keep_work and self.work.exists():
                shutil.rmtree(self.work)
        print(json.dumps({
            "status": self.result["status"],
            "result": str(self.result_file),
            "log": str(self.log_file),
            "compose": self.result["compose"],
            "teardown_passed": self.result.get("teardown", {}).get("passed"),
        }, indent=2, sort_keys=True))
        return 0 if self.result["status"] == "passed" else 1


def main() -> int:
    parser = argparse.ArgumentParser(description="Run the isolated LearnCheck uninstall/reinstall round trip.")
    parser.add_argument("--artifact-dir", required=True, type=Path, help="Directory for censuses, result JSON, and PASS/FAIL log")
    parser.add_argument("--server-image", default="nextcloud:35", help="Nextcloud image to test (default: nextcloud:35)")
    parser.add_argument("--keep-work", action="store_true", help="Keep copied app/compose work directory for debugging")
    args = parser.parse_args()
    harness = Harness(args.artifact_dir, args.keep_work, args.server_image)
    return harness.run()


if __name__ == "__main__":
    sys.exit(main())
