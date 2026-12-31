#!/bin/sh
# Builds dist/freedback-php-server-<version>.zip: everything a PHP host needs.
# Needs: PHP, Composer, zip.
set -eu

here=$(cd "$(dirname "$0")/.." && pwd)
repo=$(cd "$here/../.." && pwd)
version=$(php -r 'echo json_decode(file_get_contents($argv[1]))->version;' "$here/composer.json")
zip="$here/dist/freedback-php-server-$version.zip"

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
out="$work/freedback"
mkdir -p "$out/bin" "$out/ontology" "$here/dist"
cd "$here"
cp -R .htaccess README.md composer.json composer.lock config.example.php public schema src "$out/"
cp bin/smoke-test.php "$out/bin/"
cp -R "$repo/ontology/shapes.ttl" "$repo/ontology/context.jsonld" "$repo/ontology/vendor" "$out/ontology/"
cp "$repo/LICENSE" "$out/"

composer install --working-dir="$out" --no-dev --classmap-authoritative --no-interaction --quiet
rm -f "$out/composer.lock"

rm -f "$zip"
(cd "$work" && zip -qr "$zip" freedback)
echo "$zip"
