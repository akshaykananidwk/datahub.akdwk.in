"""Premium blue/white Qt style sheet."""

PRIMARY = "#1E5EFF"
PRIMARY_DARK = "#0B3D91"
PRIMARY_LIGHT = "#E8EFFF"
BACKGROUND = "#F4F7FC"
CARD = "#FFFFFF"
BORDER = "#DCE4F2"
TEXT = "#0F1B33"
MUTED = "#5B6B8C"
SUCCESS = "#14A44D"
WARNING = "#E8A317"
DANGER = "#DC3545"

STATE_COLORS = {
    "Connected": SUCCESS,
    "Connecting": WARNING,
    "Reconnecting": WARNING,
    "Re-pair required": DANGER,
    "Not paired": MUTED,
    "Stopped": MUTED,
    "idle": PRIMARY,
    "busy": SUCCESS,
    "paused": WARNING,
    "error": DANGER,
    "stopped": MUTED,
}

QSS = f"""
* {{
    font-family: "Segoe UI", "Inter", "Helvetica Neue", Arial, sans-serif;
    font-size: 10pt;
    color: {TEXT};
}}
QMainWindow, QDialog {{
    background: {BACKGROUND};
}}
#Header {{
    background: qlineargradient(x1:0, y1:0, x2:1, y2:0, stop:0 {PRIMARY_DARK}, stop:1 {PRIMARY});
    border-radius: 14px;
}}
#Header QLabel {{ color: white; background: transparent; }}
#AppTitle {{ font-size: 15pt; font-weight: 600; }}
#AppSubtitle {{ font-size: 9pt; color: rgba(255,255,255,0.80); }}
#Card {{
    background: {CARD};
    border: 1px solid {BORDER};
    border-radius: 12px;
}}
#CardTitle {{
    color: {MUTED};
    font-size: 8.5pt;
    font-weight: 600;
}}
#CardValue {{ font-size: 12pt; font-weight: 600; }}
#CardHint {{ color: {MUTED}; font-size: 9pt; }}
#Pill {{
    border-radius: 9px;
    padding: 2px 10px;
    color: white;
    font-weight: 600;
    font-size: 9pt;
}}
QPushButton {{
    background: {CARD};
    border: 1px solid {BORDER};
    border-radius: 8px;
    padding: 7px 16px;
    font-weight: 600;
    color: {PRIMARY_DARK};
}}
QPushButton:hover {{ background: {PRIMARY_LIGHT}; border-color: {PRIMARY}; }}
QPushButton:pressed {{ background: #D3E0FF; }}
QPushButton:disabled {{ color: #A0AEC8; background: #F0F3F9; }}
QPushButton#Primary {{
    background: {PRIMARY};
    border: 1px solid {PRIMARY};
    color: white;
}}
QPushButton#Primary:hover {{ background: {PRIMARY_DARK}; }}
QPushButton#Danger {{ color: {DANGER}; }}
QProgressBar {{
    background: {PRIMARY_LIGHT};
    border: none;
    border-radius: 6px;
    height: 12px;
    text-align: center;
    font-size: 8pt;
    color: {PRIMARY_DARK};
}}
QProgressBar::chunk {{
    border-radius: 6px;
    background: qlineargradient(x1:0, y1:0, x2:1, y2:0, stop:0 {PRIMARY}, stop:1 #4C8DFF);
}}
QListWidget {{
    background: {CARD};
    border: 1px solid {BORDER};
    border-radius: 8px;
    padding: 4px;
}}
QListWidget::item {{ padding: 5px 4px; border-bottom: 1px solid #EEF2F9; }}
QLineEdit {{
    background: white;
    border: 1px solid {BORDER};
    border-radius: 8px;
    padding: 7px 10px;
    selection-background-color: {PRIMARY};
}}
QLineEdit:focus {{ border: 1px solid {PRIMARY}; }}
QLineEdit:read-only {{ background: #F0F3F9; color: {MUTED}; }}
QCheckBox {{ spacing: 8px; }}
#ErrorText {{ color: {DANGER}; }}
#FormLabel {{ color: {MUTED}; font-weight: 600; }}
QStatusBar {{ color: {MUTED}; }}
"""
