import hashlib
import json
import os
import subprocess
import tempfile
import unittest
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path


ROOT = Path(__file__).parent
PROJECT = "hotel-recovery-stage-test"
SERVICES = ("proxy", "frontend", "backend", "scheduler", "reports-results", "report-worker",
            "rabbitmq", "postgres", "redis", "centrifugo")
PREFIX = "ghcr.io/irenakrakavetskaya/hotel-reservation/"
NGINX = "nginx:1.27-alpine@sha256:65645c7bb6a0661892a8b03b89d0743208a18dd2f3f17a54ef4b76fb8e2f2a10"

DOCKER = r'''#!/usr/bin/env python3
import hashlib, io, json, os, sys, tarfile
a = sys.argv[1:]
state_file = os.environ["STATE"]
with open(state_file) as f: state = json.load(f)
with open(os.environ["RECORD"]) as f: record = json.load(f)
project = record["project"]
services = state["services"]
ids = {s: hashlib.sha256(s.encode()).hexdigest() for s in services}
image_key = {"backend":"backend_image","scheduler":"backend_image","reports-results":"backend_image",
             "frontend":"frontend_image","report-worker":"worker_image","proxy":"proxy_image"}
def save():
    with open(state_file, "w") as f: json.dump(state, f)
def failed(stage):
    if os.environ.get("FAIL") == stage and not state["failed"]:
        state["failed"] = True
        save()
        sys.exit(1)
def image(service):
    return record[image_key[service]] if service in image_key else service + ":test"
def image_id(ref):
    return "sha256:" + hashlib.sha256(ref.encode()).hexdigest()
def service_for(identifier):
    return next(s for s, i in ids.items() if i == identifier)
if a[0] == "compose":
    pos = next(i for i, x in enumerate(a) if x in ("ps", "exec", "stop", "config"))
    cmd, b = a[pos], a[pos + 1:]
    if cmd == "ps":
        if "--services" in b:
            target = b[-1] if b[-1] in services else None
            print("\n".join(s for s in services if state["running"][s] and (target is None or s == target)))
        else:
            service = b[-1]
            if "--all" in b or state["running"][service]: print(ids[service])
    elif cmd == "config":
        print(b[-1], "a" * 64)
    elif cmd == "stop":
        targets = [x for x in b if x in services]
        for s in targets: state["running"][s] = False
        save()
        if "backend" in targets: failed("stop_apps")
        if "centrifugo" in targets: failed("stop_centrifugo")
        if "rabbitmq" in targets: failed("stop_broker")
        if "redis" in targets: failed("stop_redis")
    elif cmd == "exec":
        text = " ".join(b)
        if "redis-cli" in b:
            if "CONFIG" in b:
                key = b[-1]
                print(key + "\n" + {"dir":"/data","dbfilename":"dump.rdb","appendonly":"no","save":"3600 1"}[key])
            elif "SAVE" in b:
                failed("redis_save")
                print("OK")
            elif "server" in b: print("redis_version:7.4.12")
            else:
                if os.environ.get("FAIL") == "redis_status":
                    state["failed"] = True; save()
                    print("rdb_last_bgsave_status:err")
                else: print("rdb_last_bgsave_status:ok\nrdb_bgsave_in_progress:0\nrdb_changes_since_last_save:0")
        elif "rabbitmqctl" in b:
            pass
        elif "pg_restore" in b:
            pass
        elif "pg_dumpall" in text: print("globals")
        elif "pg_dump " in text:
            failed("dump")
            print("database")
        elif "doctrine_migration_versions" in text: print("Version1")
        else: print("0")
elif a[0] == "create":
    state["lock"] = True; save(); print("f" * 64)
elif a[0] == "rm":
    state["lock"] = False; save()
elif a[0] == "start":
    service = service_for(a[1])
    if service == "proxy" and os.environ.get("FAIL") == "restart": sys.exit(1)
    state["running"][service] = True; save()
elif a[0] == "ps":
    if any(x.startswith("volume=") for x in a): pass
    else: print("\n".join(ids[s] for s in services if state["running"][s]))
elif a[0] == "inspect":
    service = service_for(a[1])
    if "--format" not in a:
        if service == "redis":
            print(json.dumps([{"Mounts":[{"Type":"volume","Name":project+"_redis_data","Destination":"/data","RW":True}]}]))
        else:
            print(json.dumps([{"NetworkSettings":{"Networks":{project+"_internal":{}}},"HostConfig":{"PortBindings":{}}}]))
    else:
        fmt = a[-1]
        if ".Config.Image" in fmt: print(image(service))
        elif "config-hash" in fmt: print("a" * 64)
        elif ".Image" in fmt: print(image_id(image(service)))
        elif ".NetworkSettings" in fmt: print(json.dumps({project+"_internal":{}} if state["network"] else {}))
        else: print("running:healthy")
elif a[:2] == ["image", "inspect"]:
    if ".RepoDigests" in a[-1]: print("[]")
    else: print(image_id(a[2]))
elif a[:2] == ["volume", "inspect"]: print(project)
elif a[:2] == ["network", "inspect"]:
    print("\n".join(ids[s] for s in services if state["running"][s] and state["network"]))
elif a[:2] == ["network", "disconnect"]:
    state["network"] = False; save(); failed("disconnect")
elif a[:2] == ["network", "connect"]:
    state["network"] = True; save()
elif a[0] == "exec": pass
elif a[0] == "run":
    mount = next(x for x in a if x.startswith("type=volume,source="))
    volume = next(x for x in ("reports_data", "rabbitmq_data", "redis_data") if x in mount)
    failed("archive_" + volume)
    if os.environ.get("FAIL") == "tar" and volume == "reports_data":
        import gzip
        sys.stdout.buffer.write(gzip.compress(b"not tar"))
    else:
        out = io.BytesIO()
        with tarfile.open(fileobj=out, mode="w:gz") as archive:
            info = tarfile.TarInfo("dump.rdb" if volume == "redis_data" else "data")
            info.size = 4
            archive.addfile(info, io.BytesIO(b"data"))
        sys.stdout.buffer.write(out.getvalue())
else:
    raise SystemExit("unexpected fake docker command: " + repr(a))
'''


class BackupFailureTest(unittest.TestCase):
    def test_interruption_restores_services_and_keeps_incomplete(self):
        scenarios = (
            "success",
            "stop_apps",
            "stop_centrifugo",
            "redis_save",
            "redis_status",
            "stop_broker",
            "stop_redis",
            "disconnect",
            "dump",
            "archive_reports_data",
            "archive_rabbitmq_data",
            "archive_redis_data",
            "tar",
            "checksum",
            "restart",
        )
        failures = []
        with ThreadPoolExecutor(max_workers=2) as executor:
            futures = {executor.submit(self.run_scenario, scenario): scenario for scenario in scenarios}
            for future in as_completed(futures):
                scenario = futures[future]
                try:
                    future.result()
                except Exception as error:
                    failures.append(f"{scenario}: {error}")

        self.assertFalse(failures, "\n".join(failures))

    def run_scenario(self, failure):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            binaries = root / "bin"
            binaries.mkdir()
            backups = root / "backups"
            backups.mkdir(mode=0o700)
            env_file = root / "staging.env"
            env_file.write_text("")
            record = {
                "format": 2, "project": PROJECT, "recovery_set_id": "test",
                "secrets_bundle_version": "test", "configuration_version": "test",
                "compose_revision": "a" * 40, "release_commit": "a" * 40,
                "backend_image": PREFIX + "backend@sha256:" + "b" * 64,
                "frontend_image": PREFIX + "frontend@sha256:" + "c" * 64,
                "worker_image": PREFIX + "report-worker@sha256:" + "d" * 64,
                "proxy_image": PREFIX + "staging-proxy@sha256:" + "e" * 64,
                "schema_sha256": hashlib.sha256(b"Version1\n").hexdigest(),
            }
            record_file = root / "record.json"
            record_file.write_text(json.dumps(record))
            proxy = {
                "format": 1, "source_commit": "a" * 40, "context_commit": "a" * 40,
                "backend_image": record["backend_image"], "proxy_image": record["proxy_image"],
                "nginx_image": NGINX, "platform": "linux/amd64",
                "build_args": {"BACKEND_IMAGE": record["backend_image"], "NGINX_IMAGE": NGINX},
                "sha256": {name: "f" * 64 for name in ("dockerfile", "dockerignore", "nginx_config", "routes")},
            }
            proxy_file = root / "proxy.json"
            proxy_file.write_text(json.dumps(proxy))
            state_file = root / "state.json"
            state_file.write_text(json.dumps({
                "services": SERVICES, "running": {s: True for s in SERVICES},
                "network": True, "lock": False, "failed": False,
            }))
            self.executable(binaries / "docker", DOCKER)
            self.executable(binaries / "git", '#!/bin/sh\ncase "$*" in *--show-toplevel*) echo /test ;; *"rev-parse HEAD"*) printf "%040d\\n" 0 | tr 0 a ;; esac\n')
            self.executable(binaries / "gh", '#!/bin/sh\njq -n --slurpfile p "$PROXY" \'[{verificationResult:{statement:{predicate:$p[0]}}}]\'\n')
            self.executable(binaries / "sha256sum", '#!/bin/sh\ncase "$*" in *database.dump*) if [ "$FAIL" = checksum ]; then : > "$STATE.checksum"; exit 1; fi ;; esac\nexec /usr/bin/sha256sum "$@"\n')
            env = os.environ | {
                "PATH": str(binaries) + os.pathsep + os.environ["PATH"], "STATE": str(state_file),
                "RECORD": str(record_file), "PROXY": str(proxy_file), "FAIL": failure,
            }
            result = subprocess.run(
                ["bash", str(ROOT / "backup.sh"), PROJECT, str(env_file), str(backups),
                 str(record_file), str(proxy_file)],
                cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
            )
            state = json.loads(state_file.read_text())
            if failure == "success":
                self.assertEqual(0, result.returncode, result.stderr.decode())
                snapshots = list(backups.glob("*/COMPLETE"))
                self.assertEqual(1, len(snapshots))
                verified = subprocess.run(
                    ["bash", str(ROOT / "verify-backup.sh"), str(snapshots[0].parent)],
                    cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
                )
                self.assertEqual(0, verified.returncode, verified.stderr.decode())
                self.assertFalse(state["lock"])
                self.assertTrue(state["network"])
                self.assertTrue(all(state["running"].values()))
                return

            self.assertNotEqual(0, result.returncode, result.stderr.decode())
            if failure not in ("tar", "checksum", "restart"):
                self.assertTrue(state["failed"], result.stderr.decode())
            if failure == "tar":
                self.assertIn(b"archive validation failed", result.stderr.lower())
            if failure == "checksum":
                self.assertTrue(Path(str(state_file) + ".checksum").exists(), result.stderr.decode())
            if failure == "restart":
                self.assertIn(b"operator intervention required", result.stderr)
            self.assertFalse(state["lock"])
            self.assertTrue(state["network"])
            for service, running in state["running"].items():
                self.assertEqual(service != "proxy" or failure != "restart", running, service)
            self.assertFalse(list(backups.glob("*/COMPLETE")))

    def executable(self, path, content):
        path.write_text(content)
        path.chmod(0o700)


if __name__ == "__main__":
    unittest.main()
