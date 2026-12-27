#!/usr/bin/env bash
set -euo pipefail

check_archive() {
    local files
    files=$(unzip -Z1 "$1" | sed 's|^\./||')
    if grep -E '^(docs|tests?|public|vendor|logs|\.github)(/|$)|^(phpunit\.xml.*|composer\.lock|compos_install\.sh|\.env)$' <<< "$files"; then
        echo "Unexpected development files in $1" >&2
        exit 1
    fi
    for path in composer.json README.md LICENSE config/logmachine.php $(git ls-files src); do
        grep -Fxq "$path" <<< "$files" || { echo "Missing $path in $1" >&2; exit 1; }
    done
}

dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
git archive --format=zip HEAD -o "$dir/git.zip"
check_archive "$dir/git.zip"
composer archive --format=zip --dir="$dir" --file=package
check_archive "$dir/package.zip"
