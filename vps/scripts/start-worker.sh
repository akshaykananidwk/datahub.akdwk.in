#!/usr/bin/env bash
# Start the AK DataHub VPS worker service (systemd or supervisor fallback).
set -Eeuo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=common.sh
. "$SCRIPT_DIR/common.sh"
require_root
worker_ctl start
info "worker: $(worker_ctl status)"
