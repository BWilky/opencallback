#!/bin/bash
# Starts the test phone system: database, Asterisk + FreePBX, web server, cron.
set -u
service mariadb start
for i in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
fwconsole start || true
service apache2 start
service cron start
touch /var/log/asterisk/full
exec tail -F /var/log/asterisk/full
