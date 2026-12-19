"""Verify exact first-preview NuGet archives; read-only, no registry credentials."""
import argparse
import hashlib
import json
from pathlib import Path
from xml.etree import ElementTree as ET
from zipfile import ZipFile

VERSION = "0.1.0-preview.1"
PROVIDERS = ("Postgres", "SqlServer", "Sqlite")
ORDER = ["IdempotencyKit.Core", "IdempotencyKit.AspNetCore.Standard"]
ORDER += ["IdempotencyKit." + p for p in PROVIDERS]
ORDER += ["IdempotencyKit.EntityFrameworkCore." + p for p in PROVIDERS]
ORDER += ["IdempotencyKit.AspNetCore." + p for p in PROVIDERS]

def require(condition, message):
    if not condition:
        raise SystemExit(message)

def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def verify(root, source, expected_manifest=None):
    manifest_path = root / "release-manifest.json"
    manifest_hash = digest(manifest_path)
    if expected_manifest:
        require(manifest_hash == expected_manifest, "Manifest SHA-256 mismatch")
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    require(manifest["source_sha"] == source, "Unexpected source SHA")
    require(manifest["version"] == VERSION, "Unexpected release version")
    require(manifest["purpose"] == "release-candidate-no-publish", "Not a release candidate")
    rows = manifest["packages"]
    nuget = [p for p in rows if p["registry"] == "nuget"]
    npm = [p for p in rows if p["registry"] == "npm"]
    require(len(rows) == 19 and len(nuget) == 11 and len(npm) == 8, "Expected exact package counts")
    require(len({p["id"] for p in nuget}) == 11 and {p["id"] for p in nuget} == set(ORDER), "Unexpected NuGet IDs")
    require(all(p["version"] == VERSION and p["license"] == "MIT" for p in rows), "Unexpected version or license")
    records = {p["id"]: p for p in nuget}
    expected_files = {f"{name}.{VERSION}.nupkg" for name in ORDER}
    require({p.name for p in (root / "nuget").iterdir()} == expected_files, "Unexpected NuGet files")
    lines = []
    for name in ORDER:
        rel = f"nuget/{name}.{VERSION}.nupkg"
        row = records[name]
        path = root / rel
        require(row["file"] == rel, "Unexpected manifest path: " + name)
        require(path.is_file() and not path.is_symlink(), "Not a regular archive: " + name)
        require(row["bytes"] == path.stat().st_size, "Size mismatch: " + name)
        checksum = digest(path)
        require(row["sha256"] == checksum, "SHA-256 mismatch: " + name)
        with ZipFile(path) as archive:
            specs = [n for n in archive.namelist() if n.endswith(".nuspec")]
            require(len(specs) == 1, "Unexpected nuspec: " + name)
            meta = ET.fromstring(archive.read(specs[0])).find("{*}metadata")
            require(meta is not None and meta.findtext("{*}id") == name and meta.findtext("{*}version") == VERSION, "Nuspec mismatch: " + name)
        lines.append(f"{checksum}  {rel}\n")
    output = root / "NUGET-SHA256SUMS"
    output.write_text("".join(lines), encoding="utf-8")
    print("Verified eleven NuGet archives in dependency order; no publishing.")
    print("MANIFEST_SHA256=" + manifest_hash)
    print("NUGET_SUMS_SHA256=" + digest(output))
    return digest(output)

if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("root", type=Path)
    parser.add_argument("--source", required=True)
    parser.add_argument("--manifest-sha256")
    args = parser.parse_args()
    verify(args.root, args.source, args.manifest_sha256)
