#!/bin/sh
# Dev entrypoint for pkpofficial/ojs 3.3, 3.4 and 3.5: points config.inc.php
# at the compose services (MariaDB, Mailpit), installs OJS on the first
# start, and registers the ARN plugin (its tables) on every start.
# Installer locales come from OJS_LOCALE / OJS_LOCALE_EXTRA
# (3.3: en_US / id_ID, the default; 3.4+: en / id).
set -e
C=/var/www/html/config.inc.php
LOCALE=${OJS_LOCALE:-en_US}
LOCALE_EXTRA=${OJS_LOCALE_EXTRA:-id_ID}

if command -v apache2-foreground >/dev/null; then
	# 3.5: Debian php:apache image (apache2, www-data, no OJS crontab)
	WEB_USER=www-data
	INSTALL_URL=http://localhost/index.php/index/$LOCALE/install/install  # 3.5 puts the locale in URLs
	pkp-pre-start  # the image's own step: Apache server name and TLS certificate
	httpd_start() { apache2ctl start; }
	httpd_stop() { apache2ctl stop; }
else
	# 3.3, 3.4: Alpine image (httpd, apache, crond)
	WEB_USER=apache
	INSTALL_URL=http://localhost/index.php/index/install/install
	ojs-pre-start
	httpd_start() { /usr/sbin/httpd -f /etc/apache2/httpd.conf; }
	httpd_stop() { /usr/sbin/httpd -f /etc/apache2/httpd.conf -k stop; }
fi

set_var() { # section-blind: the keys below are unique in config.inc.php
	sed -i -e "s|^;\{0,1\} *$1 = .*|$1 = $2|" "$C"
}
set_var base_url "\"$OJS_BASE_URL\""
set_var host "$OJS_DB_HOST"
set_var username "$OJS_DB_USER"
set_var password "$OJS_DB_PASSWORD"
set_var name "$OJS_DB_NAME"
set_var files_dir /var/www/files
set_var restful_urls On
set_var smtp On
set_var smtp_server mailpit
set_var smtp_port 1025
set_var api_key_secret "\"arn-dev-only\""
# 3.4+ pick the mailer from [email] default (3.3 has no such key there)
sed -i -e '/^\[email\]/,/^\[/ s|^default = .*|default = smtp|' "$C"

installed() {
	php -r '$m = new mysqli(getenv("OJS_DB_HOST"), getenv("OJS_DB_USER"), getenv("OJS_DB_PASSWORD"), getenv("OJS_DB_NAME"));
		$r = $m->query("SHOW TABLES LIKE \"versions\""); exit($r && $r->num_rows ? 0 : 1);'
}

mkdir -p /var/www/files && chown -R $WEB_USER:$WEB_USER /var/www/files /var/www/html/cache "$C"

if installed; then
	set_var installed On
else
	set_var installed Off
	httpd_start
	sleep 2
	echo "[arn-dev] Installing OJS ($LOCALE + $LOCALE_EXTRA) ..."
	curl -s -o /dev/null -w "[arn-dev] installer answered %{http_code}\n" \
		--data "installing=0&adminUsername=admin&adminPassword=admin&adminPassword2=admin&adminEmail=admin%40example.org&locale=${LOCALE}&additionalLocales%5B%5D=${LOCALE}&additionalLocales%5B%5D=${LOCALE_EXTRA}&timeZone=UTC&clientCharset=utf-8&connectionCharset=utf8&databaseCharset=utf8&filesDir=%2Fvar%2Fwww%2Ffiles&databaseDriver=mysqli&databaseHost=${OJS_DB_HOST}&databaseUsername=${OJS_DB_USER}&databasePassword=${OJS_DB_PASSWORD}&databaseName=${OJS_DB_NAME}&oaiRepositoryId=arn.dev&enableBeacon=0" \
		"$INSTALL_URL"
	httpd_stop
	sleep 2
	installed || { echo "[arn-dev] OJS install failed: no versions table" >&2; exit 1; }
	set_var installed On
	set_var base_url "\"$OJS_BASE_URL\""  # the installer wrote its own
fi

# Register the plugin version and create its tables (idempotent)
php lib/pkp/tools/installPluginVersion.php plugins/generic/arn/version.xml || true
chown -R $WEB_USER:$WEB_USER /var/www/html/cache

if [ $WEB_USER = www-data ]; then
	# 3.5: scheduled tasks run on web requests ([schedule] task_runner = On)
	exec apache2-foreground
fi
/usr/sbin/crond -f &
exec /usr/sbin/httpd -f /etc/apache2/httpd.conf -DFOREGROUND
