# -*- mode: python ; coding: utf-8 -*-
# PyInstaller spec for the agent GUI (windowed, one-folder build).
#   pyinstaller --noconfirm --clean build/agent.spec --distpath dist --workpath build/work

import sys
from pathlib import Path

ROOT = Path(SPECPATH).resolve().parent
sys.path.insert(0, str(ROOT))
sys.path.insert(0, str(Path(SPECPATH).resolve()))

from akdatahub_agent.version import __version__  # noqa: E402
from version_resource import make_version_info  # noqa: E402

ICON = str(ROOT / "assets" / "icon.ico")

hiddenimports = [
    "keyring.backends.Windows",
    "win32ctypes.core",
    "win32ctypes.pywin32",
]
try:  # embedded public key written by build.ps1 (optional)
    import akdatahub_agent._embedded_key  # noqa: F401
    hiddenimports.append("akdatahub_agent._embedded_key")
except ImportError:
    pass

excludes = [
    "tkinter", "unittest", "pydoc", "pytest",
    "PySide6.QtWebEngineCore", "PySide6.QtWebEngineWidgets", "PySide6.QtWebEngineQuick", "PySide6.QtWebChannel",
    "PySide6.QtQml", "PySide6.QtQuick", "PySide6.QtQuickWidgets", "PySide6.Qt3DCore", "PySide6.QtMultimedia",
    "PySide6.QtPdf", "PySide6.QtCharts", "PySide6.QtDataVisualization", "PySide6.QtSql", "PySide6.QtTest",
    "PySide6.QtBluetooth", "PySide6.QtPositioning", "PySide6.QtSensors", "PySide6.QtSerialPort",
]

a = Analysis(
    [str(Path(SPECPATH) / "agent_entry.py")],
    pathex=[str(ROOT)],
    binaries=[],
    datas=[
        (str(ROOT / "assets" / "icon.png"), "assets"),
        (ICON, "assets"),
    ],
    hiddenimports=hiddenimports,
    excludes=excludes,
    noarchive=False,
)
pyz = PYZ(a.pure)

exe = EXE(
    pyz,
    a.scripts,
    [],
    exclude_binaries=True,
    name="AKDataHubAgent",
    debug=False,
    strip=False,
    upx=False,
    console=False,
    icon=ICON,
    version=make_version_info(__version__, "AKDataHubAgent", "AK DataHub Desktop Agent"),
)

coll = COLLECT(
    exe,
    a.binaries,
    a.datas,
    strip=False,
    upx=False,
    name="AKDataHubAgent",
)
