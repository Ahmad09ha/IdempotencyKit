"""Read-only selection of one tested distribution. No credentials or registry writes."""
import argparse
import hashlib
import json
import re
import runpy
import shutil
import subprocess
import tempfile
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import quote
from urllib.request import urlopen
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
SPEC = runpy.run_path(str(ROOT / "scripts/preview-inventory.py"))
VERSIONS = {"nuget": "0.1.0-preview.2", "npm": "0.1.0-preview.2", "packagist": "0.1.0-beta.1"}
SUFFIX = {"nuget": ".nupkg", "npm": ".tgz", "packagist": ".zip"}


def require(ok, message):
    if not ok:
        raise ValueError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def verify(folder, kind, sha, approved):
    manifest = folder / "inventory.json"
    require(digest(manifest) == approved, "Review inventory.json and supply its SHA-256")
    with tempfile.TemporaryDirectory() as tmp:
        check = Path(tmp)
        for path in folder.iterdir():
            require(path.is_file() and not path.is_symlink(), "Unexpected directory or link")
            if path.name in ("inventory.json", "SHA256SUMS"):
                continue
            require(path.suffix == SUFFIX[kind] and re.fullmatch(r"[a-zA-Z0-9_.-]+", path.name),
                    "Unexpected archive name")
            shutil.copyfile(path, check / path.name)
        SPEC["inventory"](kind, check, sha, VERSIONS[kind])
        for name in ("inventory.json", "SHA256SUMS"):
            require((check / name).read_bytes() == (folder / name).read_bytes(), "Mismatch in " + name)
    return json.loads(manifest.read_bytes())["packages"]


def php_root(archive, slug, dest):
    source = ROOT / "php/packages" / slug
    tracked = subprocess.check_output(["git", "ls-files", "-z", "."], cwd=source).decode()
    expected = {n for n in tracked.split("\0") if n and n not in (".gitignore", ".gitattributes")}
    with ZipFile(archive) as z:
        require(sorted(z.namelist()) == sorted(slug + "/" + n for n in expected), "Split file set differs")
        for name in sorted(expected):
            data = z.read(slug + "/" + name)
            require(data == (source / name).read_bytes(), "Split differs from source " + name)
            path = dest / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)


def registry(kind, name, version):
    urls = {
        "nuget": "https://api.nuget.org/v3-flatcontainer/" + name.lower() + "/index.json",
        "npm": "https://registry.npmjs.org/" + quote(name, safe="@"),
        "packagist": "https://packagist.org/packages/" + name + ".json",
    }
    try:
        with urlopen(urls[kind], timeout=20) as response:
            body = json.load(response)
    except HTTPError as exc:
        if exc.code != 404:
            raise
        return "absent"
    require(kind != "packagist", "Existing Packagist package requires separate reconciliation")
    versions = body["versions"]
    require(isinstance(versions, list if kind == "nuget" else dict) and versions, "Invalid metadata")
    require(version.lower() not in [v.lower() for v in versions], "Version already exists")
    return "existing"


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("kind", choices=VERSIONS)
    parser.add_argument("folder", type=Path)
    parser.add_argument("source")
    parser.add_argument("approved")
    parser.add_argument("package")
    parser.add_argument("output", type=Path)
    parser.add_argument("--check-registry", action="store_true")
    args = parser.parse_args()
    kind, name = args.kind, args.package
    packages = verify(args.folder, kind, args.source, args.approved)
    require(name in packages, "Package outside reviewed inventory")
    archive = args.folder / packages[name]["file"]
    require(digest(archive) == packages[name]["sha256"], "Archive changed")
    if args.check_registry:
        status = registry(kind, name, VERSIONS[kind])
        print("Public name status", status)
    if kind == "packagist":
        php_root(archive, name.split("/")[1], args.output)
    else:
        args.output.mkdir()
        shutil.copyfile(archive, args.output / archive.name)
    print("Selected", name, VERSIONS[kind], digest(archive))


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Enable Python assertions")
    main()
