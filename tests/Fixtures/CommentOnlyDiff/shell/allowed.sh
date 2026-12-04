#!/usr/bin/env bash
# Publishes the build artifacts to the install directory.
#
# It requires a built tree, and deletes whatever the destination holds.
set -euo pipefail

TARGET="/opt/tabularr"   # where the package lands
rsync -a --delete build/ "$TARGET/"
