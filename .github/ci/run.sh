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
#
# Tabularr knows a container by a file the engine puts at its root, and words what it says for one.
# The tests are about a computer, and those about a container say so themselves, so the file goes
# first, which only root may do, and the command then runs as the account that owns the checkout.
exec docker run --rm --init --tmpfs /tmp:exec,mode=1777 --env NUMBER_OF_PROCESSORS=8 \
    --user root --env HOME=/home/tester --volume "$checkout:/checkout" "$image" sh -c \
    'rm -f /.dockerenv /run/.containerenv && exec setpriv --reuid="$(id -u tester)" --regid="$(id -g tester)" --clear-groups "$@"' \
    run "$@"
