#!/usr/bin/env bash
# Exercise the real entrypoint without contacting a remote service.
set -euo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
export HOME="$tmp" GIT_CONFIG_NOSYSTEM=1 GIT_ALLOW_PROTOCOL=file
unset PAT GITLAB_TOKEN
export GITHUB_TOKEN=synthetic-split-token
export INPUT_REPOSITORY_HOST=example.invalid INPUT_REPOSITORY_ORGANIZATION=test INPUT_REPOSITORY_NAME=package
export INPUT_PACKAGE_DIRECTORY=package INPUT_BRANCH=main INPUT_TAG=''
export INPUT_USER_NAME=Test INPUT_USER_EMAIL=test@example.invalid
git config --global user.name Test
git config --global user.email "$INPUT_USER_EMAIL"
git init -q -b main "$tmp/source"
cd "$tmp/source"
mkdir package
echo one > package/file
git add package
git commit -qm initial
git clone -q --bare . "$tmp/remote.git"
GITHUB_SHA=$(git rev-parse HEAD)
export GITHUB_SHA
git config --global url."file://$tmp/remote.git".insteadOf https://example.invalid/test/package.git

# Check credential selection at clone time, then hand the clone to local Git.
REAL_GIT=$(command -v git)
export REAL_GIT
cat > "$tmp/git" <<'SH'
#!/bin/sh
set -eu
if [ "$1" = clone ]; then
    test "$3" = "https://example.invalid/test/$INPUT_REPOSITORY_NAME.git"
    fill() {
        printf 'url=%s\n\n' "$1" | GIT_CONFIG_GLOBAL=/dev/null "$REAL_GIT" credential fill
    }
    response=$(fill "$3")
    echo "$response" | grep -qx "username=$EXPECTED_USER"
    echo "$response" | grep -qx "password=$EXPECTED_TOKEN"
    if fill https://example.invalid/test/other.git >/dev/null 2>&1; then exit 1; fi
    touch "$TMPDIR/auth-ok"
fi
exec "$REAL_GIT" "$@"
SH
chmod +x "$tmp/git"
export PATH="$tmp:$PATH" EXPECTED_USER=x-access-token EXPECTED_TOKEN="$GITHUB_TOKEN"

run_split() {
    export TMPDIR="$tmp/$1"
    mkdir "$TMPDIR"
    local code=0
    php "$root/entrypoint.php" >"$TMPDIR/log" 2>&1 || code=$?
    if grep -Frq "$EXPECTED_TOKEN" "$TMPDIR"; then
        echo "Credential leaked into output or checkout" >&2
        exit 1
    fi
    if [[ $2 == success ]]; then
        if [[ $code != 0 || ! -f "$TMPDIR/auth-ok" ]]; then cat "$TMPDIR/log"; exit 1; fi
    else
        test "$code" -ne 0
    fi
}

run_split main success
test "$(git --git-dir="$tmp/remote.git" show main:file)" = one
echo two > package/file
export INPUT_BRANCH=feature/test INPUT_TAG=1.0.0
run_split branch success
test "$(git --git-dir="$tmp/remote.git" show feature/test:file)" = two
test "$(git --git-dir="$tmp/remote.git" show 1.0.0:file)" = two
export INPUT_TAG=1.0.1
run_split unchanged success
if git --git-dir="$tmp/remote.git" show-ref --verify --quiet refs/tags/1.0.1; then exit 1; fi
cat > "$tmp/remote.git/hooks/update" <<'HOOK'
#!/bin/sh
test "$1" != refs/tags/2.0.0
HOOK
chmod +x "$tmp/remote.git/hooks/update"
export INPUT_TAG=2.0.0
run_split rejected-tag failure
grep -q 'Tag push failed' "$TMPDIR/log"
export INPUT_TAG=invalid..ref
run_split bad-tag failure
export INPUT_TAG='' INPUT_REPOSITORY_NAME=missing
run_split missing failure
test -f "$TMPDIR/auth-ok"
unset GITHUB_TOKEN
export GITLAB_TOKEN=synthetic-gitlab-token EXPECTED_USER=oauth2 INPUT_REPOSITORY_NAME=package
export EXPECTED_TOKEN="$GITLAB_TOKEN"
run_split gitlab success
unset GITLAB_TOKEN
run_split no-credential failure
echo "Split checks passed"
