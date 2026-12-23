"""Offline checks against the actual built distributions."""
import runpy
import sys
import tempfile
from pathlib import Path
from unittest.mock import patch
from urllib.error import HTTPError
from io import BytesIO

gate = runpy.run_path(str(Path(__file__).with_name("release-gate.py")))
kind, directory, sha = sys.argv[1:]
folder = Path(directory)
approved = gate["digest"](folder / "inventory.json")
verify = gate["verify"]
rows = verify(folder, kind, sha, approved)


def reject(fn, *args):
    try:
        fn(*args)
    except (AssertionError, ValueError, HTTPError):
        return
    raise AssertionError("Invalid input accepted")


reject(verify, folder, kind, sha, "0" * 64)
reject(verify, folder, kind, "f" * 40, approved)
with tempfile.TemporaryDirectory() as tmp:
    for name, row in rows.items():
        output = Path(tmp) / name.split("/")[-1]
        with patch.object(sys, "argv", ["gate", kind, directory, sha, approved, name, str(output)]):
            gate["main"]()
        if kind == "packagist":
            assert (output / "composer.json").is_file()
        else:
            assert gate["digest"](output / row["file"]) == row["sha256"]
    with patch.object(sys, "argv", ["gate", kind, directory, sha, approved, "unlisted", tmp]):
        reject(gate["main"])
    # Damage a disposable copy only.
    import shutil
    copy = Path(tmp) / "corrupt"
    shutil.copytree(folder, copy)
    with (copy / row["file"]).open("ab") as f:
        f.write(b"tamper")
    reject(verify, copy, kind, sha, approved)

registry = gate["registry"]
with patch.dict(registry.__globals__, {"urlopen": lambda *a, **kw: BytesIO(b'{"versions":["0.1.0-preview.1"]}')}):
    assert registry("nuget", "IdempotencyKit.Core", "0.1.0-preview.2") == "existing"
    reject(registry, "nuget", "IdempotencyKit.Core", "0.1.0-preview.1")
    reject(registry, "packagist", "idempotencykit/core", "0.1.0-beta.1")
for code in (404, 403, 429, 500):
    def failed(*args, **kwargs):
        raise HTTPError("mock", code, "mock", {}, None)
    with patch.dict(registry.__globals__, {"urlopen": failed}):
        if code == 404:
            assert registry(kind, name, "candidate") == "absent"
        else:
            reject(registry, kind, name, "candidate")
print("Offline release gate checks passed", kind, len(rows), "inventory SHA-256", approved)
