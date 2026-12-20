#!/usr/bin/env bash
# Installs a throwaway WordPress site for the tests, with no Docker and no MySQL.
#
# Usage: tests/bin/install-wp.sh <wp-version> <dir> [plugin-zip]
#
#   <wp-version>  "latest", "6.9", or any version wp core download accepts
#   <dir>         where to install; emptied first
#   [plugin-zip]  install Publishing Desk from this release zip instead of
#                 symlinking this checkout (used by the release workflow)
#
# Needs php (with pdo_sqlite and gd), wp (WP-CLI), composer, curl and unzip.
# Environment: WP_URL (default http://127.0.0.1:8080).
set -euo pipefail

WP_VERSION=${1:?Usage: install-wp.sh <wp-version> <dir> [plugin-zip]}
WP_DIR=${2:?Usage: install-wp.sh <wp-version> <dir> [plugin-zip]}
PLUGIN_ZIP=${3:-}
WP_URL=${WP_URL:-http://127.0.0.1:8080}
PLUGIN_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

rm -rf "$WP_DIR"
mkdir -p "$WP_DIR"
WP_DIR="$(cd "$WP_DIR" && pwd)"
wp() { command wp --path="$WP_DIR" "$@"; }

echo "== WordPress $WP_VERSION in $WP_DIR"
wp core download --version="$WP_VERSION" --skip-content --force
mkdir -p "$WP_DIR/wp-content/plugins" "$WP_DIR/wp-content/themes" "$WP_DIR/wp-content/mu-plugins"

# The database settings are placeholders: the SQLite drop-in ignores them.
wp config create --dbname=wordpress --dbuser=wordpress --dbpass=wordpress --dbhost=localhost --skip-check --force
# "local" lets Application Passwords and OAuth work over plain http. The OAuth tests start a
# second server with PD_TEST_ENVIRONMENT=production to check that plain http is refused there.
wp config set WP_ENVIRONMENT_TYPE "getenv( 'PD_TEST_ENVIRONMENT' ) ?: 'local'" --raw --type=constant
wp config set WP_DEBUG true --raw --type=constant
wp config set WP_DEBUG_DISPLAY false --raw --type=constant
wp config set WP_DEBUG_LOG "$WP_DIR/wp-content/debug.log" --type=constant

echo "== SQLite Database Integration as the db.php drop-in"
SQLITE_TMP="$(mktemp -d)"
curl -fsSL -o "$SQLITE_TMP/sqlite.zip" https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip
unzip -q "$SQLITE_TMP/sqlite.zip" -d "$SQLITE_TMP"
SQLITE_DIR="$WP_DIR/wp-content/plugins/sqlite-database-integration"
cp -RL "$SQLITE_TMP/sqlite-database-integration" "$SQLITE_DIR"   # -L: resolve any symlinks in the package
rm -rf "$SQLITE_TMP"
test -f "$SQLITE_DIR/load.php" || { echo "sqlite-database-integration/load.php not found: the package layout changed" >&2; exit 1; }
sed -e "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$SQLITE_DIR#g" \
    -e "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#g" \
    "$SQLITE_DIR/db.copy" > "$WP_DIR/wp-content/db.php"
if grep -q '{SQLITE_' "$WP_DIR/wp-content/db.php"; then
	echo "db.php still has unfilled placeholders:" >&2
	grep -n '{SQLITE_' "$WP_DIR/wp-content/db.php" >&2
	exit 1
fi

echo "== Core install"
wp core install --url="$WP_URL" --title="Publishing Desk tests" --admin_user=admin \
	--admin_password="$(php -r 'echo bin2hex(random_bytes(12));')" --admin_email=admin@example.com --skip-email
wp theme install twentytwentyfive --activate

echo "== Plugins"
wp plugin install mcp-adapter --activate
wp plugin install series --activate   # a custom taxonomy for the tests to see

if [ -n "$PLUGIN_ZIP" ]; then
	wp plugin install "$PLUGIN_ZIP" --activate
else
	if [ ! -f "$PLUGIN_DIR/vendor/autoload.php" ]; then
		composer install --working-dir="$PLUGIN_DIR" --no-interaction --no-progress
	fi
	ln -s "$PLUGIN_DIR" "$WP_DIR/wp-content/plugins/publishing-desk"
	wp plugin activate publishing-desk
fi

cp "$PLUGIN_DIR/tests/support/fake-image-provider.php" "$PLUGIN_DIR/tests/support/oauth-loopback-metadata.php" "$PLUGIN_DIR/tests/support/early-current-user.php" "$WP_DIR/wp-content/mu-plugins/"

wp plugin list --status=active --fields=name,version
wp eval 'echo "Image provider: ", \PublishingDesk\Images\Providers::current()?->id() ?? "none", PHP_EOL;'
echo "== WordPress ready at $WP_DIR"
