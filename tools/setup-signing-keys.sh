#!/usr/bin/env bash
# AK DataHub — generate PRODUCTION release-signing keys and configure GitHub secrets.
#
# Run this on YOUR OWN trusted computer (Linux, macOS or Windows Git Bash) from the repo root.
# Requirements: php (with sodium), python 3.12+ with `cryptography`, GitHub CLI (`gh auth login` done).
#
#   tools/setup-signing-keys.sh [owner/repo]
#
# What it does:
#   1. creates ~/.akdatahub-keys (mode 700) with two Ed25519 private keys:
#        web-release.key          signs website releases     → secret AKDH_RELEASE_KEY
#        agent-release.pem        signs desktop installers   → secret AGENT_SIGNING_KEY
#   2. uploads both as GitHub Actions secrets (values never printed)
#   3. writes the WEB public key to web/database/seeds/release_signing_public_key.txt
#      (public, safe to commit — the website trusts it on install/migrate)
#   4. prints the two PUBLIC keys
# Back up ~/.akdatahub-keys offline (e.g. encrypted USB). Anyone holding these files can sign updates.
set -euo pipefail
REPO="${1:-akshaykananidwk/datahub.akdwk.in}"
DIR="$HOME/.akdatahub-keys"
umask 077
mkdir -p "$DIR"; chmod 700 "$DIR"
if [ -e "$DIR/web-release.key" ] || [ -e "$DIR/agent-release.pem" ]; then
  echo "Keys already exist in $DIR — refusing to overwrite. Move them away first to rotate." >&2; exit 1
fi
command -v gh >/dev/null || { echo "Install GitHub CLI and run: gh auth login" >&2; exit 1; }

tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
php web/bin/make-release.php --keygen --out="$tmp" > /dev/null
mv "$tmp/release.key" "$DIR/web-release.key"; mv "$tmp/release.pub" "$DIR/web-release.pub"
python desktop/tools/gen_keypair.py --out "$DIR/agent-release.pem" > "$DIR/agent-release.pub"
chmod 600 "$DIR"/*

gh secret set AKDH_RELEASE_KEY --repo "$REPO" < "$DIR/web-release.key"
gh secret set AGENT_SIGNING_KEY --repo "$REPO" < "$DIR/agent-release.pem"

WEB_PUB=$(cat "$DIR/web-release.pub")
AGENT_PUB=$(grep -Eo '[A-Za-z0-9+/]{43}=' "$DIR/agent-release.pub" | head -1)
printf '%s\n' "$WEB_PUB" > web/database/seeds/release_signing_public_key.txt

echo
echo "✔ Secrets AKDH_RELEASE_KEY and AGENT_SIGNING_KEY set on $REPO"
echo "✔ Private keys: $DIR  (back this folder up offline; never commit it)"
echo "Website release public key : $WEB_PUB"
echo "Agent update public key    : $AGENT_PUB  (embedded automatically by the desktop CI build)"
echo
echo "Next: git add web/database/seeds/release_signing_public_key.txt && git commit -m 'Add release signing public key' && git push"
