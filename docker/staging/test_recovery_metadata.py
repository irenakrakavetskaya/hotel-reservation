import hashlib
import io
import json
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path


DIR = Path(__file__).parent
PREFIX = "ghcr.io/irenakrakavetskaya/hotel-reservation/"


def image(name, character):
    return PREFIX + name + "@sha256:" + character * 64


def record():
    return {
        "format": 2, "project": "hotel-recovery-stage-test", "recovery_set_id": "set-1",
        "secrets_bundle_version": "secrets-1", "configuration_version": "config-1",
        "compose_revision": "a" * 40, "release_commit": "a" * 40,
        "backend_image": image("backend", "b"), "frontend_image": image("frontend", "c"),
        "worker_image": image("report-worker", "d"), "proxy_image": image("staging-proxy", "e"),
        "schema_sha256": hashlib.sha256(b"Version1\n").hexdigest(),
    }


def observed(data):
    names = {
        "backend": "backend_image", "scheduler": "backend_image", "reports-results": "backend_image",
        "frontend": "frontend_image", "report-worker": "worker_image", "proxy": "proxy_image",
        "postgres": None, "redis": None, "rabbitmq": None, "centrifugo": None,
    }
    return {
        service: {"configured_image": data[key] if key else service + ":test",
                  "image_id": "sha256:" + (data[key][-1] if key else "a") * 64,
                  "config_hash": "a" * 64,
                  "registry_digest": data[key] if key else None}
        for service, key in names.items()
    }


class RecoveryMetadataTest(unittest.TestCase):
    def run_validator(self, mode, path):
        return subprocess.run(
            ["python3", str(DIR / "recovery-metadata.py"), mode, str(path)],
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
        )

    def test_strict_input_and_duplicate_fields(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "record"
            data = record()
            path.write_text(json.dumps(data))
            self.assertEqual(0, self.run_validator("input", path).returncode)
            data["unknown"] = "value"
            path.write_text(json.dumps(data))
            self.assertNotEqual(0, self.run_validator("input", path).returncode)
            path.write_text('{"format":2,"format":2}')
            self.assertNotEqual(0, self.run_validator("input", path).returncode)

    def test_complete_format_two_and_unsafe_redis(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            data = record()
            data.update({
                "observed": observed(data), "redis": {"mode": "rdb", "version": "7.4.12", "file": "dump.rdb"},
                "rabbit_node": "rabbit@staging-rabbit", "backup_script_sha256": "f" * 64,
                "recovery_point": "2026-01-01T00:00:00Z",
                "schema_versions": ["Version1"],
            })
            (root / "recovery.json").write_text(json.dumps(data))
            (root / "proxy.json").write_text(json.dumps({
                "source_commit": data["release_commit"], "backend_image": data["backend_image"],
                "proxy_image": data["proxy_image"],
            }))
            (root / "metadata").write_text("format=2\nproject=hotel-recovery-stage-test\n"
                                           "recovery_point=2026-01-01T00:00:00Z\n"
                                           "rabbit_node=rabbit@staging-rabbit\n")
            for name in ("database.dump", "globals.sql"):
                (root / name).write_bytes(b"fixture")
            for volume in ("reports_data", "rabbitmq_data", "redis_data"):
                with tarfile.open(root / (volume + ".tar.gz"), "w:gz") as archive:
                    info = tarfile.TarInfo("dump.rdb" if volume == "redis_data" else "data")
                    info.size = 4
                    archive.addfile(info, io.BytesIO(b"data"))
            (root / "COMPLETE").write_text("complete\n")
            self.write_checksums(root)
            self.assertEqual(0, self.verify(root).returncode)
            data["schema_versions"] = ["Version2"]
            (root / "recovery.json").write_text(json.dumps(data))
            self.write_checksums(root)
            self.assertNotEqual(0, self.verify(root).returncode)
            data["schema_versions"] = ["Version1"]
            data["observed"]["frontend"]["configured_image"] = image("frontend", "0")
            (root / "recovery.json").write_text(json.dumps(data))
            self.write_checksums(root)
            self.assertNotEqual(0, self.verify(root).returncode)
            data["observed"] = observed(data)
            (root / "recovery.json").write_text(json.dumps(data))
            with tarfile.open(root / "redis_data.tar.gz", "w:gz") as archive:
                info = tarfile.TarInfo("other")
                info.size = 4
                archive.addfile(info, io.BytesIO(b"data"))
            self.write_checksums(root)
            self.assertNotEqual(0, self.verify(root).returncode)
            (root / "redis_data.tar.gz").write_bytes(b"corrupt")
            self.write_checksums(root)
            self.assertNotEqual(0, self.verify(root).returncode)

    def write_checksums(self, root):
        names = ("database.dump", "globals.sql", "metadata", "proxy.json", "rabbitmq_data.tar.gz",
                 "recovery.json", "redis_data.tar.gz", "reports_data.tar.gz")
        (root / "SHA256SUMS").write_text("".join(
            hashlib.sha256((root / name).read_bytes()).hexdigest() + "  " + name + "\n"
            for name in names
        ))

    def verify(self, path):
        return subprocess.run(
            ["bash", str(DIR / "verify-backup.sh"), str(path)],
            stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
        )


if __name__ == "__main__":
    unittest.main()
