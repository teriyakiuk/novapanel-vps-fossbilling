#!/usr/bin/env python3
"""Build the release zips into dist/: python build.py

- novapanel-vps-fossbilling-<version>.zip: everything, for installing by hand.
- novapanel-vps-module-<version>.zip: the module alone, its files (manifest.json
  included) at the zip's root, for FOSSBilling's extension directory.

The version is read from the module's manifest.json.
"""
import json
import pathlib
import time
import zipfile

ROOT = pathlib.Path(__file__).resolve().parent
MODULE = ROOT / "modules" / "Novapanelvps"
TOP = ["LICENSE", "README.md", "CHANGELOG.md", "NovapanelVps.php"]
TEXT = {".php", ".twig", ".json", ".svg", ".md", ""}


def add(z, name, path):
    raw = path.read_bytes()
    if path.suffix in TEXT:
        # Ship LF line endings whatever the checkout did to them.
        raw = raw.replace(b"\r\n", b"\n")
    info = zipfile.ZipInfo(name, time.localtime(path.stat().st_mtime)[:6])
    info.compress_type = zipfile.ZIP_DEFLATED
    info.external_attr = 0o100644 << 16  # a regular file, rw-r--r--
    z.writestr(info, raw)


def module_files():
    return sorted(p for p in MODULE.rglob("*") if p.is_file())


def main():
    manifest = json.loads((MODULE / "manifest.json").read_text(encoding="utf-8"))
    version = manifest["version"]
    out = ROOT / "dist"
    out.mkdir(exist_ok=True)
    full = out / f"novapanel-vps-fossbilling-{version}.zip"
    mod = out / f"novapanel-vps-module-{version}.zip"
    with zipfile.ZipFile(full, "w") as z:
        for name in TOP:
            add(z, name, ROOT / name)
        for p in module_files():
            add(z, p.relative_to(ROOT).as_posix(), p)
    with zipfile.ZipFile(mod, "w") as z:
        for p in module_files():
            add(z, p.relative_to(MODULE).as_posix(), p)
    for p in (full, mod):
        print(f"dist/{p.name}  {p.stat().st_size} bytes")


if __name__ == "__main__":
    main()
