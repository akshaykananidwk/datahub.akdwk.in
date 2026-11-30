"""PyInstaller entry point for the agent (absolute imports only)."""

import sys

from akdatahub_agent.main import main

if __name__ == "__main__":
    sys.exit(main())
