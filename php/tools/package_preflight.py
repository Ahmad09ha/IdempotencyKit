"""Check seven Composer distributions in temporary directories without publishing."""
import os
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[2]
PACKAGES = ROOT / "php/packages"
EDGES = {
    "core": [], "mysql": ["core"], "postgres": ["core"], "sqlserver": ["core"], "sqlite": ["core"],
    "http": ["core"], "laravel": ["core", "http"],
}
DRIVERS = {"mysql": "mysql", "postgres": "pgsql", "sqlserver": "sqlsrv", "sqlite": "sqlite"}
PREFIX = "idempotencykit/"


def run(directory, *args):
    subprocess.run(args, cwd=directory, check=True)


def composer(directory, *args):
    run(directory, "composer", "--no-plugins", "--no-scripts", "--no-interaction", *args)


def package(directory, name, version):
    source = PACKAGES / name
    composer(source, "validate", "--strict", "--no-check-lock")
    metadata = json.loads((source / "composer.json").read_text())
    assert metadata["name"] == PREFIX + name and metadata["type"] == "library"
    assert metadata["license"] == "MIT"
    assert not {"repositories", "version", "scripts", "minimum-stability"} & metadata.keys()
    required = metadata["require"]
    assert required["php"] == "^8.3"
    internal = {k: v for k, v in required.items() if k.startswith(PREFIX)}
    assert internal == {PREFIX + dep: "^0.1" for dep in EDGES[name]}
    if name in DRIVERS:
        for dep in ["php-64bit", "ext-pdo", "ext-pdo_" + DRIVERS[name]]:
            assert dep in required
        migration = "001_idempotencykit_records.sql"
        assert (source / "migrations" / migration).read_bytes() == (ROOT / "spec/sql" / name / migration).read_bytes()
    if name == "mysql":
        assert required["ext-pdo_mysql"] == "*"
    if name == "laravel":
        assert metadata["extra"]["laravel"]["providers"] == [r"IdempotencyKit\Laravel\IdempotencyServiceProvider"]
        assert (source / "config/idempotencykit.php").is_file()
    assert (source / "LICENSE").read_bytes() == (ROOT / "LICENSE").read_bytes()
    assert (source / "README.md").is_file()
    archive = directory / (name + ".zip")
    tracked = subprocess.check_output(["git", "ls-files", "-z", "."], cwd=source)
    with zipfile.ZipFile(archive, "w", zipfile.ZIP_DEFLATED) as out:
        for entry in tracked.decode().split("\0"):
            if not entry or entry in (".gitignore", ".gitattributes"):
                continue
            path = source / entry
            assert not path.is_symlink() and path.is_file(), entry
            assert entry in ("README.md", "LICENSE", "composer.json") or (
                entry.startswith(("src/", "config/", "migrations/")) and entry.endswith((".php", ".sql"))
            ), entry
            if entry.endswith(".php"):
                run(source, "php", "-l", entry)
            out.write(path, name + "/" + entry)
    # Composer normally infers this from the VCS tag. Never modify source manifests.
    metadata["version"] = version
    metadata["dist"] = {"type": "zip", "url": archive.as_uri(),
                        "shasum": hashlib.sha1(archive.read_bytes()).hexdigest()}
    return metadata


def consumer(directory, packages, name, roots, expected, framework=None):
    dest = directory / name
    dest.mkdir()
    version = packages[0]["version"]
    require = {PREFIX + key: "^0.1" for key in roots}
    repositories = [{"type": "package", "package": packages}, {"packagist.org": False}]
    if framework:
        require["laravel/framework"] = "^" + framework + ".0"
        repositories.append({"type": "composer", "url": "https://repo.packagist.org",
                             "exclude": [PREFIX + "*"]})
    manifest = {"name": "local/consumer", "require": require, "repositories": repositories,
                "minimum-stability": "beta" if "beta" in version else "stable", "prefer-stable": True}
    (dest / "composer.json").write_text(json.dumps(manifest))
    composer(dest, "update", "--prefer-dist", "--no-progress", "--no-audit")
    composer(dest, "check-platform-reqs")
    composer(dest, "dump-autoload", "--optimize", "--strict-psr")
    lock = json.loads((dest / "composer.lock").read_text())["packages"]
    own = {p["name"]: p["version"] for p in lock if p["name"].startswith(PREFIX)}
    assert own == {PREFIX + key: version for key in expected}, own
    for key in expected:
        installed = dest / "vendor" / PREFIX / key
        assert not installed.is_symlink()
        assert (installed / "composer.json").read_bytes() == (PACKAGES / key / "composer.json").read_bytes()
    if framework:
        composer(dest, "audit", "--locked")
        resolved = next(p["version"] for p in lock if p["name"] == "laravel/framework")
        assert resolved.lstrip("v").startswith(framework + ".")
        print("Resolved Laravel", resolved, flush=True)
    else:
        assert len(lock) == len(expected)
    print("Verified", name, version, sorted(own), flush=True)
    return dest


def verify(directory, framework, candidate):
    packages = [package(directory, key, candidate) for key in EDGES]
    for key in ("core", "http", *DRIVERS):
        dest = consumer(directory, packages, key, [key], [key, *EDGES[key]])
        if key in DRIVERS:
            namespace = {"mysql": "MySql", "postgres": "Postgres", "sqlserver": "SqlServer", "sqlite": "Sqlite"}[key]
            run(dest, "php", "-r", r'require "vendor/autoload.php"; if (!class_exists('
                + "IdempotencyKit\\" + namespace + "\\" + namespace + "TransactionalExecutor::class)) exit(1);")
    consumer(directory, packages, "framework-only", ["laravel"], ["core", "http", "laravel"], framework)
    app = consumer(directory, packages, "app", ["laravel", *DRIVERS], EDGES, framework)
    (app / "bootstrap/cache").mkdir(parents=True)
    for fixture in ("app.php", "test.php", "eloquent.php"):
        shutil.copy(ROOT / "php/laravel-tests" / fixture, app)
    # Retain the fixture's relative path to the shared ORM contract.
    contract = directory.parent / "spec/fixtures/orm-transactional-v1.json"
    contract.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy(ROOT / "spec/fixtures" / contract.name, contract)
    run(app, "php", "test.php")
    run(app, "php", "eloquent.php", "sqlite")


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Assertions must be enabled")
    major, version = sys.argv[1:]
    assert major in ("12", "13") and version in ("0.1.0-beta.1", "0.1.0")
    with tempfile.TemporaryDirectory(prefix="ik-consumer-") as work:
        build = Path(work) / "build"
        build.mkdir()
        verify(build, major, version)
        if os.environ.get("IDK_BETA_OUTPUT") and version == "0.1.0-beta.1":
            output = Path(os.environ["IDK_BETA_OUTPUT"])
            output.mkdir()
            for name in EDGES:
                shutil.copyfile(build / (name + ".zip"), output / (name + ".zip"))
