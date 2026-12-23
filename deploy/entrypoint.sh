#!/bin/sh
# Caches the settings and routes of this container's environment, then runs the command.
set -eu
php artisan config:cache -q
php artisan route:cache -q
exec "$@"
