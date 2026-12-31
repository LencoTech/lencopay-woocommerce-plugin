#!/usr/bin/env bash
# Fails unless the ZIP is a complete copy of the plugin at this version that WordPress would install over the old one.
# Usage: bin/check-zip.sh <version> <ZIP file>
set -euo pipefail

version=$1
zip=$2
folder=lencopay-woocommerce-plugin-main
main_file=$folder/woocommerce-lenco-payment.php

fail() {
	echo "Error: $1" >&2
	exit 1
}

[[ $version =~ ^[0-9]+(\.[0-9]+){1,3}$ ]] || fail "'$version' is not a version like 2.0.0."

files=$(unzip -Z1 "$zip") || fail "$zip can't be read."
top_folders=$(cut -d/ -f1 <<< "$files" | sort -u)
[[ $top_folders == "$folder" ]] || fail "the ZIP must hold only the folder $folder, but holds: $top_folders"
grep -qxF "$main_file" <<< "$files" || fail "the ZIP has no $main_file."
for private in tests docs .github bin composer.json; do
	if grep -qE "^$folder/${private//./\\.}(/|$)" <<< "$files"; then
		fail "the ZIP must not contain $private."
	fi
done

header=$(unzip -p "$zip" "$main_file" | tr -d '\r' | sed -n 's/^Version: *//p')
[[ $header == "$version" ]] || fail "the version is $version, but the plugin's Version header says $header."
