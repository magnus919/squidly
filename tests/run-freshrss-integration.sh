#!/bin/sh
# Disposable container only. No real accounts or production data.
set -eu
export SQUIDLY_PUBLIC_BASE_URL=https://rss.example.test
export SQUIDLY_EVENT_CALLBACK_HOSTS=receiver.example.test
cd /var/www/FreshRSS
php cli/prepare.php
php cli/do-install.php --default-user=alice --db-type=sqlite --api-enabled --base-url=https://rss.example.test
php cli/create-user.php --user=alice --password=synthetic-alice-password --api-password=synthetic-alice-api --no-default-feeds
php cli/create-user.php --user=bob --password=synthetic-bob-password --api-password=synthetic-bob-api --no-default-feeds
cp -R "${SQUIDLY_TEST_EXTENSION_DIR:-/work/xExtension-Squidly}" extensions/
php -r '$p="data/config.php";$c=require $p;$c["extensions_enabled"]["Squidly"]=true;file_put_contents($p,"<?php return ".var_export($c,true).";");'
if [ "${1:-}" != --install-only ]; then
    php /work/tests/freshrss-integration.php
    SQUIDLY_BATCH_EVENTS=1 php extensions/xExtension-Squidly/bin/batch-worker.php /var/www/FreshRSS --once
fi
