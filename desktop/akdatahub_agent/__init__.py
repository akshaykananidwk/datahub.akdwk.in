"""AK DataHub Desktop Agent.

Kept deliberately light: importing the package must not pull in Qt or
network code, because the separate updater program imports a couple of
small modules from it.
"""

from .version import __version__

__all__ = ["__version__"]
