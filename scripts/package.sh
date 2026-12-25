#!/bin/sh
# Build a source-and-locked-runtime archive; never include local configuration or data.
set -eu
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
out=${1:-"$root/dist"}
mkdir -p "$out"
out=$(CDPATH= cd -- "$out" && pwd)
staging=$(mktemp -d)
trap 'rm -rf "$staging"' EXIT HUP INT TERM
ext="$staging/xExtension-Squidly"
mkdir -p "$ext"
for component in src Controllers bin ui composer.json composer.lock extension.php metadata.json; do
    cp -R "$root/xExtension-Squidly/$component" "$ext/"
done
cp "$root/LICENSE" "$root/SECURITY.md" "$ext/"
composer install --working-dir="$ext" --no-dev --no-interaction --no-plugins --no-scripts --prefer-dist --optimize-autoloader
composer audit --working-dir="$ext" --no-interaction --no-plugins
find "$ext" -type f \( -name '.DS_Store' -o -name '._*' \) -delete
# PHP runtime needs to read the extension code, but must not be able to modify it.
find "$ext" -type d -exec chmod 755 '{}' +
find "$ext" -type f -exec chmod 644 '{}' +
tmp="$out/.squidly.tar.gz.$$"
tar -czf "$tmp" -C "$staging" xExtension-Squidly
mv "$tmp" "$out/squidly.tar.gz"
printf '%s\n' "$out/squidly.tar.gz"
