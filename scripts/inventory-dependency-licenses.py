"""Inventory resolved dependency licenses; no registry writes or legal clearance."""
import hashlib
import json
import os
import sys
from collections import Counter
from pathlib import Path
from xml.etree import ElementTree as ET

ROOT = Path(__file__).resolve().parent.parent
mode, output = sys.argv[1:]
rows = []
def evidence(path):
    return {"file": path.name, "sha256": hashlib.sha256(path.read_bytes()).hexdigest()}

if mode == "nuget":
    merged = {}
    projects = sorted((ROOT / "dotnet/src").glob("*/obj/project.assets.json"))
    if len(projects) != 11:
        raise SystemExit(f"Expected 11 restored library projects, got {len(projects)}")
    for project in projects:
        assets = json.loads(project.read_text())
        folders = [Path(p) for p in assets["packageFolders"]]
        for identity, lib in assets["libraries"].items():
            if lib["type"] != "package":
                continue
            name, version = identity.rsplit("/", 1)
            key = (name.lower(), version)
            if key not in merged:
                package = next((p / lib["path"] for p in folders if (p / lib["path"]).is_dir()), None)
                if package is None:
                    raise SystemExit(f"Missing restored package {identity}")
                specs = list(package.glob("*.nuspec"))
                if len(specs) != 1:
                    raise SystemExit(f"Expected one nuspec for {identity}")
                meta = ET.parse(specs[0]).getroot().find("{*}metadata")
                lic = meta.find("{*}license")
                kind = lic.get("type") if lic is not None else None
                value = lic.text if lic is not None else None
                url = meta.findtext("{*}licenseUrl")
                files = [p for p in package.iterdir() if p.is_file() and
                         p.name.lower().startswith(("license", "licence", "notice", "thirdparty", "third-party"))]
                if kind == "file":
                    specified = package / (value or "")
                    if not specified.is_file() or not specified.resolve().is_relative_to(package.resolve()):
                        raise SystemExit(f"Missing/invalid declared license file {identity}")
                    if specified not in files:
                        files.append(specified)
                merged[key] = {"name": name, "version": version,
                    "license_kind": kind or ("legacy-url" if url else "unknown"),
                    "license": value or url or "UNKNOWN",
                    "license_files": [evidence(p) for p in sorted(files)],
                    "projects": []}
            merged[key]["projects"].append(project.parent.parent.name)
    rows = sorted(merged.values(), key=lambda r: (r["name"].lower(), r["version"]))
elif mode == "npm":
    base = ROOT / "typescript"
    lock = json.loads((base / "package-lock.json").read_text())
    for path, meta in sorted(lock["packages"].items()):
        if "node_modules/" not in path or meta.get("link"):
            continue
        package = base / path
        manifest = package / "package.json"
        installed = manifest.is_file()
        license_id = meta.get("license")
        legacy = None
        files = []
        if installed:
            actual = json.loads(manifest.read_text())
            if actual["version"] != meta["version"]:
                raise SystemExit(f"Installed version differs from lock: {path}")
            legacy = actual.get("licenses")
            license_id = actual.get("license") or license_id
            if not license_id and isinstance(legacy, list):
                types = [x.get("type") for x in legacy if isinstance(x, dict)]
                if len(types) == 1 and types[0]:
                    license_id = types[0]
            files = [evidence(p) for p in sorted(package.iterdir()) if p.is_file() and
                     p.name.lower().startswith(("license", "licence", "notice", "thirdparty", "third-party"))]
        elif not meta.get("optional"):
            raise SystemExit(f"Missing non-optional lock entry {path}")
        rows.append({"path": path, "name": path.rsplit("node_modules/", 1)[-1],
                     "version": meta["version"], "scope": "development" if meta.get("dev") else "runtime-or-peer",
                     "installed": installed, "license": license_id or "UNKNOWN",
                     "legacy_licenses": legacy, "license_files": files})
else:
    raise SystemExit("Expected nuget or npm")
if not rows:
    raise SystemExit("Empty inventory")
report = {"source_sha": os.environ.get("GITHUB_SHA"), "ecosystem": mode,
          "note": "Dependency metadata and local license-file hashes; not legal clearance. Optional platform-specific dependencies may be absent. Consumers can resolve newer versions.",
          "dependencies": rows}
out = Path(output)
out.parent.mkdir(parents=True, exist_ok=True)
out.write_text(json.dumps(report, indent=2) + "\n")
for row in rows:
    print("IDK_LICENSE_DEP " + json.dumps({k: v for k, v in row.items() if k not in ("projects", "license_files", "legacy_licenses")}, sort_keys=True))
print("IDK_LICENSE_SUMMARY " + json.dumps({"ecosystem": mode, "count": len(rows),
    "licenses": dict(Counter(r["license"] for r in rows))}, sort_keys=True))
