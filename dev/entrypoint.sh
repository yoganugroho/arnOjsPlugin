#!/bin/sh
# Dev entrypoint for pkpofficial/ojs 3.3: points config.inc.php at the
# compose services (MariaDB, Mailpit), installs OJS on the first start,
# and registers the ARN plugin (its tables) on every start.
set -e
C=/var/www/html/config.inc.php

ojs-pre-start  # the image's own step: Apache server name and TLS certificate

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

installed() {
	php -r '$m = new mysqli(getenv("OJS_DB_HOST"), getenv("OJS_DB_USER"), getenv("OJS_DB_PASSWORD"), getenv("OJS_DB_NAME"));
		$r = $m->query("SHOW TABLES LIKE \"versions\""); exit($r && $r->num_rows ? 0 : 1);'
}

mkdir -p /var/www/files && chown -R apache:apache /var/www/files /var/www/html/cache "$C"

if installed; then
	set_var installed On
else
	set_var installed Off
	/usr/sbin/httpd -f /etc/apache2/httpd.conf
	sleep 2
	echo "[arn-dev] Installing OJS 3.3 ..."
	curl -s -o /dev/null -w "[arn-dev] installer answered %{http_code}\n" \
		--data "installing=0&adminUsername=admin&adminPassword=admin&adminPassword2=admin&adminEmail=admin%40example.org&locale=en_US&additionalLocales%5B%5D=en_US&additionalLocales%5B%5D=id_ID&clientCharset=utf-8&connectionCharset=utf8&databaseCharset=utf8&filesDir=%2Fvar%2Fwww%2Ffiles&databaseDriver=mysqli&databaseHost=${OJS_DB_HOST}&databaseUsername=${OJS_DB_USER}&databasePassword=${OJS_DB_PASSWORD}&databaseName=${OJS_DB_NAME}&oaiRepositoryId=arn.dev&enableBeacon=0" \
		http://localhost/index.php/index/install/install
	/usr/sbin/httpd -f /etc/apache2/httpd.conf -k stop
	sleep 2
	set_var installed On
	set_var base_url "\"$OJS_BASE_URL\""  # the installer wrote its own
fi

# Register the plugin version and create its tables (idempotent)
php lib/pkp/tools/installPluginVersion.php plugins/generic/arn/version.xml || true
chown -R apache:apache /var/www/html/cache

/usr/sbin/crond -f &
exec /usr/sbin/httpd -f /etc/apache2/httpd.conf -DFOREGROUND
