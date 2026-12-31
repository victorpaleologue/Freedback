#!/bin/sh
# Builds dist/freedback-php-server-<version>.zip: everything a PHP host needs,
# including the validator as a static Linux x86_64 binary.
# Needs: Rust (rustup), PHP, Composer, zip.
set -eu

here=$(cd "$(dirname "$0")/.." && pwd)
repo=$(cd "$here/../.." && pwd)
target=x86_64-unknown-linux-musl
version=$(php -r 'echo json_decode(file_get_contents($argv[1]))->version;' "$here/composer.json")
zip="$here/dist/freedback-php-server-$version.zip"

rustup target add "$target"
(cd "$repo" && cargo build --release --target "$target" -p freedback-protocol --features jsonld --example shacl_sidecar)

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
out="$work/freedback"
mkdir -p "$out/bin" "$here/dist"
cd "$here"
cp -R .htaccess README.md composer.json config.example.php public schema src "$out/"
cp bin/smoke-test.php "$out/bin/"
cp "$repo/target/$target/release/examples/shacl_sidecar" "$out/bin/freedback-sidecar"
chmod 755 "$out/bin/freedback-sidecar"
cp "$repo/LICENSE" "$out/"

composer install --working-dir="$out" --no-dev --classmap-authoritative --no-interaction --quiet
rm -f "$out/composer.lock"

rm -f "$zip"
(cd "$work" && zip -qr "$zip" freedback)
echo "$zip"
