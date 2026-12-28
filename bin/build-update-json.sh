#!/usr/bin/env bash
# Writes the file that tells every store about the latest version. Fails if this release must not be offered.
# Usage: bin/build-update-json.sh <version> <ZIP file> <current update file, or empty to skip the comparison> <output file>
set -euo pipefail

version=$1
zip=$2
current=$3
output=$4
repository=https://github.com/LencoTech/lencopay-woocommerce-plugin

fail() {
	echo "Error: $1" >&2
	exit 1
}

bash "$(dirname "${BASH_SOURCE[0]}")/check-zip.sh" "$version" "$zip"

if [[ -n $current ]]; then
	current_version=$(sed -nE 's/^.*"version": *"([0-9.]+)".*$/\1/p' "$current")
	[[ -n $current_version ]] || fail "the current update file names no version."
	highest=$(printf '%s\n%s\n' "$version" "$current_version" | sort -V | tail -n 1)
	[[ $version != "$current_version" && $highest == "$version" ]] || fail "$version is not higher than $current_version, which stores are offered now."
fi

header() {
	local value
	value=$(unzip -p "$zip" lencopay-woocommerce-plugin-main/woocommerce-lenco-payment.php | tr -d '\r' | sed -n "s/^$1: *//p")
	[[ $value =~ ^[0-9]+(\.[0-9]+){1,2}$ ]] || fail "the plugin has no usable '$1' header."
	echo "$value"
}
tested=$(header 'Tested up to')
requires_php=$(header 'Requires PHP')

cat > "$output" <<JSON
{
  "version": "$version",
  "package": "$repository/releases/download/v$version/lencopay-woocommerce-plugin.zip",
  "url": "$repository/releases/tag/v$version",
  "tested": "$tested",
  "requires_php": "$requires_php"
}
JSON
