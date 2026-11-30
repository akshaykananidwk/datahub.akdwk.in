"""App icon: a blue rounded square with "AK". Painted with Qt so the build
can regenerate assets/icon.png and assets/icon.ico without extra tools."""

from __future__ import annotations

import struct

from PySide6.QtCore import QBuffer, QByteArray, QIODevice, QRectF, Qt
from PySide6.QtGui import QColor, QFont, QIcon, QImage, QLinearGradient, QPainter, QPainterPath, QPixmap

from .. import paths

ICO_SIZES = (16, 24, 32, 48, 64, 128, 256)


def paint_icon(size: int) -> QImage:
    img = QImage(size, size, QImage.Format.Format_ARGB32)
    img.fill(Qt.GlobalColor.transparent)
    p = QPainter(img)
    p.setRenderHint(QPainter.RenderHint.Antialiasing, True)
    p.setRenderHint(QPainter.RenderHint.TextAntialiasing, True)
    margin = size * 0.04
    rect = QRectF(margin, margin, size - 2 * margin, size - 2 * margin)
    path = QPainterPath()
    radius = size * 0.22
    path.addRoundedRect(rect, radius, radius)
    grad = QLinearGradient(rect.topLeft(), rect.bottomRight())
    grad.setColorAt(0.0, QColor("#2F6BFF"))
    grad.setColorAt(1.0, QColor("#0B3D91"))
    p.fillPath(path, grad)
    font = QFont("Segoe UI")
    font.setBold(True)
    font.setPixelSize(max(6, int(size * 0.46)))
    p.setFont(font)
    p.setPen(QColor("white"))
    p.drawText(rect, int(Qt.AlignmentFlag.AlignCenter), "AK")
    p.end()
    return img


def png_bytes(img: QImage) -> bytes:
    data = QByteArray()
    buf = QBuffer(data)
    buf.open(QIODevice.OpenModeFlag.WriteOnly)
    img.save(buf, "PNG")
    buf.close()
    return bytes(data.data())


def build_ico(sizes: tuple[int, ...] = ICO_SIZES) -> bytes:
    """Multi-resolution .ico with PNG-compressed frames (Vista+ format)."""
    frames = [(s, png_bytes(paint_icon(s))) for s in sizes]
    header = struct.pack("<HHH", 0, 1, len(frames))
    offset = 6 + 16 * len(frames)
    entries = b""
    blobs = b""
    for size, blob in frames:
        dim = 0 if size >= 256 else size
        entries += struct.pack("<BBBBHHII", dim, dim, 0, 0, 1, 32, len(blob), offset)
        offset += len(blob)
        blobs += blob
    return header + entries + blobs


def app_icon() -> QIcon:
    path = paths.resource_path("assets", "icon.png")
    if path.exists():
        icon = QIcon(str(path))
        if not icon.isNull():
            return icon
    icon = QIcon()
    for size in (16, 32, 48, 64, 128, 256):
        icon.addPixmap(QPixmap.fromImage(paint_icon(size)))
    return icon
