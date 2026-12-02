#!/usr/bin/env python3
import subprocess
import sys
import tarfile
from pathlib import PurePosixPath


def validate(path: str, required_file: str | None = None) -> None:
    subprocess.run(["gzip", "-t", path], check=True)
    subprocess.run(["tar", "-tzf", path], check=True, stdout=subprocess.DEVNULL)
    found = False
    with tarfile.open(path, "r:gz") as archive:
        for member in archive:
            parts = PurePosixPath(member.name).parts
            if member.name.startswith("/") or ".." in parts:
                raise ValueError("archive contains an unsafe path")
            if not (member.isfile() or member.isdir()):
                raise ValueError("archive contains a link or special file")
            if required_file and member.isfile() and parts == (required_file,):
                found = True
    if required_file and not found:
        raise ValueError("archive lacks the required persistence file")


if __name__ == "__main__":
    if len(sys.argv) not in (2, 3):
        sys.exit("Usage: python3 validate-archive.py ARCHIVE [REQUIRED_FILE]")
    try:
        validate(sys.argv[1], sys.argv[2] if len(sys.argv) == 3 else None)
    except (OSError, ValueError, tarfile.TarError, subprocess.CalledProcessError) as error:
        sys.exit(f"Archive validation failed: {error}")
