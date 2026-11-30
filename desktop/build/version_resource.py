"""Windows VERSIONINFO resource for the PyInstaller specs."""

from __future__ import annotations

import sys


def make_version_info(version: str, internal_name: str, description: str):
    """Return a VSVersionInfo on Windows, None elsewhere (resource is Windows-only)."""
    if sys.platform != "win32":
        return None
    from PyInstaller.utils.win32.versioninfo import (
        FixedFileInfo,
        StringFileInfo,
        StringStruct,
        StringTable,
        VarFileInfo,
        VarStruct,
        VSVersionInfo,
    )

    nums = [int(p) for p in version.split(".")[:3] if p.isdigit()]
    while len(nums) < 4:
        nums.append(0)
    vt = tuple(nums[:4])
    return VSVersionInfo(
        ffi=FixedFileInfo(filevers=vt, prodvers=vt, mask=0x3F, flags=0x0, OS=0x40004, fileType=0x1, subtype=0x0, date=(0, 0)),
        kids=[
            StringFileInfo(
                [
                    StringTable(
                        "040904B0",
                        [
                            StringStruct("CompanyName", "AKDWK"),
                            StringStruct("FileDescription", description),
                            StringStruct("FileVersion", version),
                            StringStruct("InternalName", internal_name),
                            StringStruct("LegalCopyright", "Copyright (c) AKDWK"),
                            StringStruct("OriginalFilename", f"{internal_name}.exe"),
                            StringStruct("ProductName", "AK DataHub Desktop Agent"),
                            StringStruct("ProductVersion", version),
                        ],
                    )
                ]
            ),
            VarFileInfo([VarStruct("Translation", [0x0409, 1200])]),
        ],
    )
