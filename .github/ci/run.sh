#!/usr/bin/env bash
#
# Runs a command in the container the pull request checks use, on this checkout.
#
# Usage: bash .github/ci/run.sh php-base|javascript|php COMMAND...
#
# It needs Docker and a clone. A Git worktree keeps its repository outside the folder, where the
# container does not see it. The first build of `php` takes a few minutes.
set -euo pipefail

if [ "$#" -lt 2 ]; then
    echo "usage: bash .github/ci/run.sh php-base|javascript|php COMMAND..." >&2
    exit 2
fi
stage="$1"
shift
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
checkout="$(cd "$here/../.." && pwd)"
image="tabularr-checks:$stage"

# The Dockerfile comes on standard input, so the build gets no file of the checkout.
docker build --quiet --target "$stage" --tag "$image" \
    --build-arg RUN_UID="$(id -u)" --build-arg RUN_GID="$(id -g)" - <"$here/Dockerfile" >/dev/null
# The tests commit to thousands of small databases, and a disk makes each of them wait. The merge
# gate's own tests expect a machine with at least eight processors.
exec docker run --rm --init --tmpfs /tmp:exec,mode=1777 --env NUMBER_OF_PROCESSORS=8 \
    --volume "$checkout:/checkout" "$image" "$@"
