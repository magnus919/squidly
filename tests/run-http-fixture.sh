#!/bin/sh
set -eu
cd /var/www/FreshRSS
# This script runs only in the disposable --network none container.
export SQUIDLY_PUBLIC_BASE_URL=https://rss.example.test
export SQUIDLY_EVENT_CALLBACK_HOSTS=receiver.example.test
# Use the data seeded by run-freshrss-integration.sh; the web server runs as its normal unprivileged user.
chown -R www-data:www-data data/
chmod -R a+rX extensions/xExtension-Squidly
chmod 755 extensions/xExtension-Squidly
runuser -u www-data -- php extensions/xExtension-Squidly/bin/setup.php --base-url=https://rss.example.test --data-dir=/var/www/FreshRSS/data/squidly --persist-settings --event-callback-hosts=receiver.example.test
unset SQUIDLY_PUBLIC_BASE_URL SQUIDLY_EVENT_CALLBACK_HOSTS
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=rss.example.test -addext 'subjectAltName=DNS:rss.example.test' -addext 'basicConstraints=critical,CA:FALSE' -keyout /tmp/squidly-fixture.key -out /tmp/squidly-fixture.crt >/dev/null 2>&1
php -r '$p="data/config.php";$c=require $p;$c["pubsubhubbub_enabled"]=true;file_put_contents($p,"<?php return ".var_export($c,true).";");'
a2enmod ssl >/dev/null
cat > /etc/apache2/conf-enabled/squidly-fixture.conf <<'APACHE'
Listen 443
Listen 127.0.0.1:8088
<VirtualHost 127.0.0.1:8088>
  DocumentRoot /tmp/squidly-poll-feeds
  <Directory /tmp/squidly-poll-feeds>
    Require all granted
  </Directory>
</VirtualHost>
<VirtualHost 127.0.0.1:443>
  ServerName rss.example.test
  DocumentRoot /var/www/FreshRSS/p/
  SSLEngine on
  SSLCertificateFile /tmp/squidly-fixture.crt
  SSLCertificateKeyFile /tmp/squidly-fixture.key
</VirtualHost>
APACHE
install -d -m 0755 -o www-data -g www-data /tmp/squidly-poll-feeds
apache2ctl start
trap 'apache2ctl stop >/dev/null 2>&1 || true' EXIT
sleep 1
php /work/tests/http-flow.php chatgpt
php /work/tests/http-flow.php codex
runuser -u www-data -- php /work/tests/websub-flow.php
