#!/usr/bin/env bash
# Publishes the build **artifacts** — this is the fix for the half-copied
# release of 2026-02-04, which took a day to find.
#
# NEVER run it against a tree that has not been built.
set -euo pipefail

TARGET="/opt/tabularr"   # where the package lands
rsync -a --delete build/ "$TARGET/"
