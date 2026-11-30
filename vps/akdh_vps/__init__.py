"""AK DataHub VPS Browser Worker.

Runs allowlisted browser workflows (open_url, google_maps_search, page_check)
for the AK DataHub website, following docs/VPS_PROTOCOL.md.
"""

__version__ = "1.0.0"

#: Exit code used by ``restart_worker``: systemd / supervisor restart the process.
EXIT_RESTART = 75
#: Exit code when the worker refuses to run (e.g. as root).
EXIT_REFUSED = 2
