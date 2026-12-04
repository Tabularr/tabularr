#!/usr/bin/env bash
# Publishes the build artifacts to the install directory.
#
# It requires a built tree, and deletes whatever the destination holds.
set -euo pipefail

TARGET="/opt/tabularr"   # the install directory
rsync -a --delete build/ "$TARGET/"
