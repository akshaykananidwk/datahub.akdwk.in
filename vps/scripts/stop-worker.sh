#!/usr/bin/env bash
# Stop the AK DataHub VPS worker service. A running job is persisted and resumed on start.
set -Eeuo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"
require_root
worker_ctl stop
info "worker: $(worker_ctl status || true)"
