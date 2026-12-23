"""Run only the pre-credential shell checks on synthetic inputs."""
import hashlib
import os
from pathlib import Path
import subprocess
import tempfile

workflows = Path(__file__).resolve().parents[1] / ".github/workflows"
for kind, phrase in (("npm", "STAGE 0.1.0-preview.2"), ("nuget", "PUBLISH 0.1.0-preview.2"),
                     ("packagist", "PUSH SPLIT 0.1.0-beta.1")):
    text = (workflows / ("publish-" + kind + ".yml")).read_text()
    assert "default: verify-only" in text
    # Limit execution to the check step. Never run delivery commands.
    section = text.split("      - name: Recheck confirmation,", 1)[1].split("\n      - ", 1)[0]
    check = section.split("        run: |\n", 1)[1]
    with tempfile.TemporaryDirectory() as tmp:
        folder = Path(tmp) / "selected"
        folder.mkdir()
        archive = folder / "file"
        archive.write_bytes(b"original")
        row = hashlib.sha256(archive.read_bytes()).hexdigest() + "  ./file\n"
        env = dict(PATH=os.environ["PATH"], ENABLED_SHA="a"*40, GITHUB_SHA="a"*40,
                   EXPECTED=hashlib.sha256(row.encode()).hexdigest(), PACKAGE="test", CONFIRM=phrase + " test")
        for change in ({}, {"ENABLED_SHA": ""}, {"GITHUB_SHA": "b"*40}, {"CONFIRM": "no"},
                       {"PACKAGE": "other"}, {"EXPECTED": "0"*64}, {"corrupt": "1"}):
            if "corrupt" in change:
                archive.write_bytes(b"changed")
            result = subprocess.run(["bash", "-c", check], cwd=tmp, env={**env, **change}, capture_output=True)
            if (result.returncode == 0) != (not change):
                raise SystemExit(f"Unexpected approval outcome for {kind} {change}")
        print(kind, "passed 7 approval scenarios")
