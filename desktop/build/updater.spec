# -*- mode: python ; coding: utf-8 -*-
# PyInstaller spec for the separate updater (console-less, one-file so the
# agent can stage a copy in a temp directory before running the installer).
#   pyinstaller --noconfirm --clean build/updater.spec --distpath dist --workpath build/work

import sys
from pathlib import Path

ROOT = Path(SPECPATH).resolve().parent
sys.path.insert(0, str(ROOT))
sys.path.insert(0, str(Path(SPECPATH).resolve()))

from akdatahub_agent.version import __version__  # noqa: E402
from version_resource import make_version_info  # noqa: E402

hiddenimports = []
try:
    import akdatahub_agent._embedded_key  # noqa: F401
    hiddenimports.append("akdatahub_agent._embedded_key")
except ImportError:
    pass

a = Analysis(
    [str(ROOT / "updater" / "akdh_updater.py")],
    pathex=[str(ROOT)],
    binaries=[],
    datas=[],
    hiddenimports=hiddenimports,
    excludes=["tkinter", "PySide6", "shiboken6", "requests", "urllib3", "keyring", "pytest", "unittest"],
    noarchive=False,
)
pyz = PYZ(a.pure)

exe = EXE(
    pyz,
    a.scripts,
    a.binaries,
    a.datas,
    [],
    name="akdh_updater",
    debug=False,
    strip=False,
    upx=False,
    runtime_tmpdir=None,
    console=False,
    icon=str(ROOT / "assets" / "icon.ico"),
    version=make_version_info(__version__, "akdh_updater", "AK DataHub Desktop Agent Updater"),
)
