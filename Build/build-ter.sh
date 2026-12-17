#!/bin/bash
#
# Build a TER-ready extension zip.
# Bundles required PHP libraries into Resources/Private/PHP/vendor so the
# extension also runs on non-composer TYPO3 installations.
#

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
EXTENSION_KEY="agent"

VERSION=$(php -r "
    \$_EXTKEY = '$EXTENSION_KEY';
    include '$PROJECT_DIR/ext_emconf.php';
    echo \$EM_CONF[\$_EXTKEY]['version'];
")

if [ -z "$VERSION" ]; then
    echo "ERROR: Could not determine version from ext_emconf.php" >&2
    exit 1
fi

BUILD_DIR="$PROJECT_DIR/.build"
DIST_DIR="$PROJECT_DIR/dist"
EXTENSION_DIR="$BUILD_DIR/$EXTENSION_KEY"

echo "Building TER package for $EXTENSION_KEY version $VERSION"

rm -rf "$BUILD_DIR"
mkdir -p "$BUILD_DIR" "$DIST_DIR" "$EXTENSION_DIR"

echo "Copying extension files..."
for dir in Classes Configuration Documentation Resources; do
    if [ -d "$PROJECT_DIR/$dir" ]; then
        cp -R "$PROJECT_DIR/$dir" "$EXTENSION_DIR/"
    fi
done

for file in ext_emconf.php ext_localconf.php ext_tables.sql ext_conf_template.txt composer.json README.md LICENSE; do
    if [ -f "$PROJECT_DIR/$file" ]; then
        cp "$PROJECT_DIR/$file" "$EXTENSION_DIR/"
    fi
done

# Strip any dev leftovers before running composer install fresh
rm -rf "$EXTENSION_DIR/Resources/Private/PHP/vendor" 2>/dev/null || true
rm -f  "$EXTENSION_DIR/Resources/Private/PHP/composer.lock" 2>/dev/null || true

echo "Installing bundled libraries..."
cd "$EXTENSION_DIR/Resources/Private/PHP"
composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction

# Packages TYPO3 core already provides
echo "Cleaning up redundant packages..."
rm -rf vendor/psr/log 2>/dev/null || true

# Ballast in vendored libraries
echo "Removing unnecessary vendor files..."
rm -rf vendor/phpoffice/*/tests 2>/dev/null || true
rm -rf vendor/phpoffice/*/docs 2>/dev/null || true
rm -rf vendor/phpoffice/*/samples 2>/dev/null || true
rm -rf vendor/smalot/pdfparser/tests 2>/dev/null || true
rm -rf vendor/smalot/pdfparser/doc 2>/dev/null || true

composer dump-autoload --optimize --classmap-authoritative --no-interaction

cd "$EXTENSION_DIR"

# TYPO3 v14 classic mode reads the extension metadata from composer.json and
# no longer from ext_emconf.php once version and providesPackages are set.
# Without providesPackages the v14 Extension Manager fills it in itself on
# upload and lists every non-core requirement there, hn/typo3-mcp-server
# included, which silently drops the dependency on EXT:mcp_server.
# The vendor path makes TYPO3 v14 include the bundled autoloader early;
# TYPO3 v13 ignores it and relies on the fallback in ext_localconf.php.
echo "Declaring version and bundled packages in composer.json..."
php -r '
    [, $file, $bundleFile, $version] = $argv;
    $json = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $bundle = json_decode(file_get_contents($bundleFile), true, 512, JSON_THROW_ON_ERROR);
    $provides = [];
    foreach (array_keys($bundle["require"]) as $package) {
        if (str_contains($package, "/")) {
            $provides[$package] = "Resources/Private/PHP/vendor";
        }
    }
    $json["extra"]["typo3/cms"]["version"] = $version;
    $json["extra"]["typo3/cms"]["Package"]["providesPackages"] = $provides;
    $encoded = json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($file, $encoded) !== strlen($encoded)) {
        fwrite(STDERR, "Error: could not write $file\n");
        exit(1);
    }
    // A failed write only raises a warning, so read the manifest back before it is zipped.
    $written = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (($written["extra"]["typo3/cms"]["version"] ?? null) !== $version
        || ($written["extra"]["typo3/cms"]["Package"]["providesPackages"] ?? null) !== $provides
        || $provides === []
    ) {
        fwrite(STDERR, "Error: $file lacks the version or providesPackages\n");
        exit(1);
    }
' "$EXTENSION_DIR/composer.json" "$EXTENSION_DIR/Resources/Private/PHP/composer.json" "$VERSION"

ZIP_FILE="$DIST_DIR/${EXTENSION_KEY}_${VERSION}.zip"
rm -f "$ZIP_FILE"
echo "Creating zip file: $ZIP_FILE"
zip -r "$ZIP_FILE" . -x "*.git*" -x "*.DS_Store"

echo ""
echo "TER package created successfully!"
echo "  File: $ZIP_FILE"
echo "  Size: $(du -h "$ZIP_FILE" | cut -f1)"
