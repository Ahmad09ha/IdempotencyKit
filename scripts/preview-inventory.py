"""Inventory tested preview archives for review only, outside the publish workflow."""
import hashlib
import json
import re
import sys
import tarfile
from pathlib import Path
from xml.etree import ElementTree
from zipfile import ZipFile

PROVIDERS = ("Postgres", "SqlServer", "Sqlite", "MySql")
EXPECTED = {
    "nuget": {"IdempotencyKit.Core", "IdempotencyKit.AspNetCore.Standard"} | {
        "IdempotencyKit." + adapter + provider
        for adapter in ("", "AspNetCore.", "EntityFrameworkCore.") for provider in PROVIDERS
    },
    "npm": {"@idempotencykit/" + name for name in (
        "core", "nestjs", "postgres", "sqlite", "sqlserver", "mysql",
        "nestjs-postgres", "nestjs-sqlite", "nestjs-sqlserver")},
    "packagist": {"idempotencykit/" + name for name in (
        "core", "http", "laravel", "postgres", "sqlite", "sqlserver", "mysql")},
}
LICENSE = (Path(__file__).resolve().parents[1] / "LICENSE").read_bytes()


def identity(kind, path, version):
    if kind == "npm":
        with tarfile.open(path, "r:gz") as archive:
            assert archive.extractfile("package/LICENSE").read() == LICENSE
            meta = json.load(archive.extractfile("package/package.json"))
            assert meta.get("private", False) is False
            assert meta["publishConfig"] == {
                "access": "public", "tag": "next", "registry": "https://registry.npmjs.org/"}
            assert meta["license"] == "MIT" and meta["version"] == version
            for key in ("dependencies", "peerDependencies", "optionalDependencies"):
                for dep, constraint in meta.get(key, {}).items():
                    if dep.startswith("@idempotencykit/"):
                        assert dep in EXPECTED[kind] and constraint == version, (dep, constraint)
            return meta["name"]
    with ZipFile(path) as archive:
        prefix = path.stem + "/" if kind == "packagist" else ""
        assert archive.read(prefix + "LICENSE") == LICENSE
        if kind == "packagist":
            meta = json.loads(archive.read(prefix + "composer.json"))
            # Composer obtains the version from VCS. This is a simulated tag.
            assert meta["license"] == "MIT" and "version" not in meta
            assert meta["name"] == "idempotencykit/" + path.stem
            return meta["name"]
        spec, = [name for name in archive.namelist() if name.endswith(".nuspec")]
        meta = ElementTree.fromstring(archive.read(spec)).find("{*}metadata")
        assert meta.findtext("{*}version") == version and meta.findtext("{*}license") == "MIT"
        for dep in meta.findall(".//{*}dependency"):
            name = dep.get("id")
            if name.startswith("IdempotencyKit."):
                assert name in EXPECTED[kind] and dep.get("version") in (version, "[" + version + "]"), dep.attrib
        return meta.findtext("{*}id")


def inventory(kind, directory, source, version):
    assert re.fullmatch("[0-9a-f]{40}", source)
    assert version == ("0.1.0-beta.1" if kind == "packagist" else "0.1.0-preview.2")
    suffix = {"npm": ".tgz", "nuget": ".nupkg", "packagist": ".zip"}[kind]
    entries = {}
    for path in sorted(directory.glob("*" + suffix)):
        assert path.is_file() and not path.is_symlink()
        name = identity(kind, path, version)
        assert name in EXPECTED[kind] and name not in entries, name
        entries[name] = {"file": path.name, "sha256": hashlib.sha256(path.read_bytes()).hexdigest()}
    assert entries.keys() == EXPECTED[kind], EXPECTED[kind] ^ entries.keys()
    result = {"purpose": "review-only", "source_sha": source, "registry": kind,
              "version": version, "packages": entries}
    (directory / "inventory.json").write_text(json.dumps(result, indent=2) + "\n", encoding="utf-8")
    (directory / "SHA256SUMS").write_text("".join(
        f"{row['sha256']}  {row['file']}\n" for row in entries.values()), encoding="utf-8")
    print("Verified", kind, version, source, len(entries), "archives")


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Enable Python assertions")
    registry, folder, sha, candidate = sys.argv[1:]
    inventory(registry, Path(folder), sha, candidate)
