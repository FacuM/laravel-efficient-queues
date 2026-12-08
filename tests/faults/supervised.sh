#!/bin/sh
set -eu

printf '%s\n' "$$" > /fault-results/cow-supervised.pid
exec php artisan queue:cow-work redis --name=cow-supervised --queue=faults \
    --workers=3 --memory=1024 --sleep=1 --timeout=45 --tries=3 --json --no-interaction \
    >> /fault-results/cow-supervised.log 2>&1
