#!/bin/sh
set -eu

# Compose binds secret files with their host permissions. Copy just this
# service's credential into private tmpfs for Apache's www-data workers.
chown root:www-data /run/furnishme
chmod 0750 /run/furnishme
install -m 0440 -o root -g www-data /run/secrets/db_password /run/furnishme/db_password

exec docker-php-entrypoint "$@"
