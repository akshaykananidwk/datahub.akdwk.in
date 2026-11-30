"""Offscreen smoke test: the main window and dialogs construct and render."""

import os

import pytest

os.environ.setdefault("QT_QPA_PLATFORM", "offscreen")

pytest.importorskip("PySide6.QtWidgets")


@pytest.fixture(scope="module")
def qapp():
    from akdatahub_agent.ui.app import create_app

    return create_app([])


def test_main_window_constructs_and_refreshes(qapp, runtime):
    from akdatahub_agent.ui.dialogs import PairingDialog, SettingsDialog
    from akdatahub_agent.ui.main_window import MainWindow

    runtime.status.add_error("Example notification")
    runtime.status.update(job_id=3, job_name="Hotels in Dwarka", job_state="running", job_processed=25, job_total=100)
    window = MainWindow(runtime, enable_tray=False)
    window.show()
    qapp.processEvents()
    window.refresh()
    assert window.windowTitle() == "AK DataHub Desktop Agent"
    assert window.version_card.value.text() == "1.0.0"
    assert window.connection_card.value.text() == "Not paired"
    assert window.job_name.text() == "Hotels in Dwarka"
    assert window.job_bar.value() == 250
    assert window.error_list.count() == 1
    assert window.pair_btn.text() == "Pair device"
    PairingDialog(runtime, window)
    SettingsDialog(runtime, window)
    window._quitting = True
    window.close()


def test_pairing_dialog_validates_code(qapp, runtime):
    from akdatahub_agent.ui.dialogs import PairingDialog

    dialog = PairingDialog(runtime)
    dialog.code_edit.setText("bad")
    dialog._submit()
    assert "8 characters" in dialog.error_label.text()


def test_icon_generation(qapp):
    from akdatahub_agent.ui.icon import build_ico, paint_icon

    assert paint_icon(64).width() == 64
    ico = build_ico((16, 32))
    assert ico[:4] == b"\x00\x00\x01\x00" and ico[4] == 2


def test_cards_are_not_clipped_at_minimum_window_size(qapp, runtime, tmp_path):
    """Regression: on Windows the status cards were compressed below their content."""
    from akdatahub_agent.ui.main_window import MainWindow

    runtime.status.update(job_id=3, job_name="Hotels in Dwarka", job_state="running", job_processed=25, job_total=100)
    window = MainWindow(runtime, enable_tray=False)
    window.resize(window.minimumSize())
    window.show()
    qapp.processEvents()
    window.refresh()
    qapp.processEvents()
    for card in (window.connection_card, window.device_card, window.version_card, window.worker_card, window.heartbeat_card, window.resources_card):
        assert card.height() >= card.minimumSizeHint().height(), f"{card} clipped: {card.height()} < {card.minimumSizeHint().height()}"
    out = os.environ.get("AKDH_UI_SNAPSHOT")
    if out:
        window.grab().save(out)
    window._quitting = True
    window.close()
