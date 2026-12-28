#!/usr/bin/env bash
# Builds the ZIP merchants install from the current commit, leaving out what .gitattributes marks export-ignore.
# Usage: bin/build-zip.sh <version> <output file>
set -euo pipefail

version=$1
output=$2

git archive --format=zip --prefix=lencopay-woocommerce-plugin-main/ -o "$output" HEAD
bash "$(dirname "${BASH_SOURCE[0]}")/check-zip.sh" "$version" "$output" || {
	rm -f "$output"
	exit 1
}
