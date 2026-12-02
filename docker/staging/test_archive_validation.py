import gzip
import io
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path


HELPER = Path(__file__).with_name("validate-archive.py")


class ArchiveValidationTest(unittest.TestCase):
    def test_valid_and_unsafe_members(self):
        cases = [
            ("./dir/file\nname", tarfile.REGTYPE, True),
            ("../escape", tarfile.REGTYPE, False),
            ("/absolute", tarfile.REGTYPE, False),
            ("dir/../escape\nname", tarfile.REGTYPE, False),
            ("link", tarfile.SYMTYPE, False),
            ("hardlink", tarfile.LNKTYPE, False),
            ("device", tarfile.CHRTYPE, False),
        ]
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "archive.tar.gz"
            for name, kind, expected in cases:
                with self.subTest(name=name):
                    with tarfile.open(path, "w:gz") as archive:
                        member = tarfile.TarInfo(name)
                        member.type = kind
                        member.linkname = "../escape"
                        archive.addfile(member, io.BytesIO())
                    result = subprocess.run(
                        ["python3", str(HELPER), str(path)],
                        stdout=subprocess.PIPE,
                        stderr=subprocess.PIPE,
                        check=False,
                    )
                    self.assertEqual(expected, result.returncode == 0)

    def test_gzip_with_invalid_tar_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "archive.tar.gz"
            with gzip.open(path, "wb") as stream:
                stream.write(b"not a tar archive")
            result = subprocess.run(
                ["python3", str(HELPER), str(path)],
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                check=False,
            )
            self.assertNotEqual(0, result.returncode)


if __name__ == "__main__":
    unittest.main()
