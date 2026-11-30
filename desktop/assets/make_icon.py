"""Regenerate assets/icon.png (256 px) and assets/icon.ico (16-256 px).

    python assets/make_icon.py
"""

from __future__ import annotations

import os
import sys
from pathlib import Path

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")
sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from PySide6.QtGui import QGuiApplication  # noqa: E402

from akdatahub_agent.ui.icon import build_ico, paint_icon  # noqa: E402


def main() -> int:
    app = QGuiApplication.instance() or QGuiApplication(sys.argv)
    out = Path(__file__).resolve().parent
    paint_icon(256).save(str(out / "icon.png"), "PNG")
    (out / "icon.ico").write_bytes(build_ico())
    print(f"Wrote {out / 'icon.png'} and {out / 'icon.ico'}")
    del app
    return 0


if __name__ == "__main__":
    sys.exit(main())
