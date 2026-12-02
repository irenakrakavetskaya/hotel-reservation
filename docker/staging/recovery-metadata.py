#!/usr/bin/env python3
import hashlib
import json
import re
import sys


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError("duplicate metadata key")
        result[key] = value
    return result


def matches(value, pattern):
    return isinstance(value, str) and re.fullmatch(pattern, value) is not None


def validate(data, snapshot):
    required = {
        "format", "project", "recovery_set_id", "secrets_bundle_version",
        "configuration_version", "compose_revision", "release_commit",
        "backend_image", "frontend_image", "worker_image", "proxy_image",
        "schema_sha256",
    }
    if snapshot:
        required |= {"observed", "schema_versions", "redis", "rabbit_node", "backup_script_sha256", "recovery_point"}
    if not isinstance(data, dict) or set(data) != required or data["format"] != 2:
        raise ValueError("invalid format-2 metadata fields")
    if not matches(data["project"], r"hotel-recovery-stage-[a-z0-9]+"):
        raise ValueError("invalid project")
    for name in ("recovery_set_id", "secrets_bundle_version", "configuration_version"):
        if not matches(data[name], r"[A-Za-z0-9_.-]{1,128}"):
            raise ValueError(f"invalid {name}")
    if not matches(data["compose_revision"], r"[a-f0-9]{40}") or not matches(data["release_commit"], r"[a-f0-9]{40}") or not matches(data["schema_sha256"], r"[a-f0-9]{64}"):
        raise ValueError("invalid commit or reviewed schema digest")
    prefix = r"ghcr\.io/irenakrakavetskaya/hotel-reservation/"
    for name, image in (("backend_image", "backend"), ("frontend_image", "frontend"),
                        ("worker_image", "report-worker"), ("proxy_image", "staging-proxy")):
        if not matches(data[name], prefix + image + r"@sha256:[a-f0-9]{64}"):
            raise ValueError(f"invalid {name}")
    if not snapshot:
        return
    if data["rabbit_node"] != "rabbit@staging-rabbit":
        raise ValueError("invalid RabbitMQ node")
    if not matches(data["backup_script_sha256"], r"[a-f0-9]{64}"):
        raise ValueError("invalid backup script digest")
    if not matches(data["recovery_point"], r"\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z"):
        raise ValueError("invalid recovery point")
    versions = data["schema_versions"]
    if not isinstance(versions, list) or not all(matches(version, r"[^\r\n]{1,255}") for version in versions):
        raise ValueError("invalid migration versions")
    migration_bytes = "".join(version + "\n" for version in versions).encode("utf-8")
    if hashlib.sha256(migration_bytes).hexdigest() != data["schema_sha256"]:
        raise ValueError("migration versions do not match the reviewed schema digest")
    redis = data["redis"]
    if not isinstance(redis, dict) or set(redis) != {"mode", "version", "file"}:
        raise ValueError("invalid Redis metadata")
    if redis["mode"] != "rdb" or redis["file"] != "dump.rdb" or not matches(redis["version"], r"[0-9]+(?:\.[0-9]+){1,2}"):
        raise ValueError("unsupported Redis persistence")
    services = {"backend", "frontend", "scheduler", "reports-results", "report-worker", "proxy",
                "postgres", "redis", "rabbitmq", "centrifugo"}
    observed = data["observed"]
    if not isinstance(observed, dict) or set(observed) != services:
        raise ValueError("invalid runtime image metadata")
    for image in observed.values():
        if not isinstance(image, dict) or set(image) != {"configured_image", "image_id", "registry_digest", "config_hash"}:
            raise ValueError("invalid observed image")
        if not matches(image["configured_image"], r"[A-Za-z0-9._:/@-]{1,512}"):
            raise ValueError("invalid configured image")
        if not matches(image["image_id"], r"sha256:[a-f0-9]{64}"):
            raise ValueError("invalid local image ID")
        if not matches(image["config_hash"], r"[a-f0-9]{64}"):
            raise ValueError("invalid Compose configuration hash")
        if image["registry_digest"] is not None and not matches(image["registry_digest"], r"[A-Za-z0-9._:/-]+@sha256:[a-f0-9]{64}"):
            raise ValueError("invalid registry digest")
    for service, key in (("backend", "backend_image"), ("scheduler", "backend_image"),
                         ("reports-results", "backend_image"), ("frontend", "frontend_image"),
                         ("report-worker", "worker_image"), ("proxy", "proxy_image")):
        if observed[service]["configured_image"] != data[key]:
            raise ValueError("runtime image does not match the selected release")
    if not (observed["backend"]["image_id"] == observed["scheduler"]["image_id"]
            == observed["reports-results"]["image_id"]):
        raise ValueError("backend-derived services use different image IDs")


def main():
    if len(sys.argv) != 3 or sys.argv[1] not in {"input", "snapshot", "json"}:
        raise ValueError("usage: recovery-metadata.py input|snapshot|json FILE")
    with open(sys.argv[2], encoding="utf-8") as file:
        data = json.load(file, object_pairs_hook=unique_object)
    if sys.argv[1] != "json":
        validate(data, sys.argv[1] == "snapshot")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, TypeError, json.JSONDecodeError) as error:
        sys.exit(f"Recovery metadata validation failed: {error}")
