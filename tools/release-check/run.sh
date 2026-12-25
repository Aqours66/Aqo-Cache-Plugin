#!/usr/bin/env bash
# Release checks. Run from anywhere: tools/release-check/run.sh
# Needs: php (mysqli, curl), node, npm, composer deps, a wp-cli phar and an EMPTY THROWAWAY MySQL/MariaDB database.
#   WP_SRC=/path/to/wordpress WP_CLI_PHAR=/path/to/wp-cli.phar DB_NAME=slc DB_USER=slc DB_PASS=slc [DB_HOST=127.0.0.1] run.sh
# WARNING: the database is wiped.
set -uo pipefail
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
: "${WP_SRC:?}" "${WP_CLI_PHAR:?}" "${DB_NAME:?}" "${DB_USER:?}" "${DB_PASS:?}"
DB_HOST=${DB_HOST:-127.0.0.1}
PHPUNIT=${PHPUNIT:-$root/vendor/bin/phpunit}
PORT=${PORT:-8899}
tmp=$(mktemp -d)
server=
trap '[ -n "$server" ] && kill "$server" 2>/dev/null; rm -rf "$tmp"' EXIT

failed=()
step() { local name=$1; shift; echo; echo "=== $name"; "$@" || failed+=("$name"); }

syntax() {
	local bad=0 f
	while IFS= read -r -d '' f; do
		php -l "$f" >/dev/null || bad=1
	done < <(find "$root" -name '*.php' -not -path '*/vendor/*' -not -path '*/node_modules/*' -print0)
	for f in "$root"/assets/*.js; do node --check "$f" || bad=1; done
	return $bad
}
minifier() {
	(cd "$here" && { [ -d node_modules/acorn ] || npm install --silent --no-audit --no-fund; }) || return 1
	mkdir "$tmp/min" && php "$here/minifier.php" "$WP_SRC" "$tmp/min" && NODE_PATH="$here/node_modules" node "$here/compare-ast.js" "$tmp/min"
}

wp() { php "$WP_CLI_PHAR" --path="$tmp/site" --allow-root "$@"; }
site() {
	set -e
	cp -r "$WP_SRC" "$tmp/site"
	rm -rf "$tmp/site/.git" "$tmp/site/wp-config.php"
	wp config create --dbname="$DB_NAME" --dbuser="$DB_USER" --dbpass="$DB_PASS" --dbhost="$DB_HOST" --quiet
	wp db reset --yes --quiet
	wp core install --url="http://127.0.0.1:$PORT" --title=rc --admin_user=admin --admin_password=pw --admin_email=a@example.com --skip-email --quiet
	wp user create subscriber s@example.com --role=subscriber --user_pass=pw --quiet
	wp user create editor e@example.com --role=editor --user_pass=pw --quiet
	# Ship what the release ships.
	rsync -a --exclude-from="$root/.distignore" --exclude=node_modules "$root/" "$tmp/site/wp-content/plugins/speedlane-cache/"
	wp plugin activate speedlane-cache --quiet
	mkdir -p "$tmp/site/wp-content/mu-plugins"
	cat > "$tmp/site/wp-content/mu-plugins/rc.php" <<'PHP'
<?php // Test sites only: hands a logged-in user a nonce.
add_action( 'wp_ajax_slc_rc_nonce', function () { echo wp_create_nonce( wp_unslash( $_POST['for'] ) ); wp_die(); } );
PHP
}
permissions() {
	php -S "127.0.0.1:$PORT" -t "$tmp/site" >"$tmp/server.log" 2>&1 &
	server=$!
	sleep 1
	local post
	post=$(wp post create --post_title=rc --post_status=publish --porcelain) &&
		php "$here/permissions.php" "http://127.0.0.1:$PORT" "$tmp/site/wp-content/plugins/speedlane-cache" "$post"
}
no_cron_left() {
	local hooks
	hooks=$(wp cron event list --field=hook) || return 1
	if grep '^slc_' <<<"$hooks"; then
		echo 'FAIL: cron events left after deactivation'
		return 1
	fi
}
uninstall() {
	local post
	post=$(wp post create --post_title=rc2 --post_status=publish --porcelain) &&
		php "$here/find-keys.php" "$root" >"$tmp/keys.json" &&
		wp eval-file "$here/uninstall-seed.php" "$tmp/keys.json" "$post" &&
		wp plugin deactivate speedlane-cache &&
		no_cron_left &&
		wp plugin uninstall speedlane-cache &&
		wp eval-file "$here/uninstall-verify.php"
}

step "syntax" syntax
step "admin styles" php "$root/tools/check-admin-styles.php"
step "unit tests" "$PHPUNIT" -c "$root/phpunit.xml.dist"
step "minifier vs WordPress core JS" minifier
( site ); ok=$?
if [ $ok -eq 0 ]; then
	step "AJAX permissions" permissions
	step "uninstall leftovers" uninstall
else
	failed+=("test site setup")
fi

echo
if [ ${#failed[@]} -gt 0 ]; then
	printf 'FAILED: %s\n' "${failed[@]}"
	exit 1
fi
echo "All release checks passed."
