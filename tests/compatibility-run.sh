#!/usr/bin/env sh
set -eu

if [ "$#" -ne 2 ]; then
    echo "Usage: tests/compatibility-run.sh TESTBENCH_CONSTRAINT PHPUNIT_CONSTRAINT" >&2
    exit 64
fi

testbench_constraint=$1
phpunit_constraint=$2
package_directory=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
fixture_directory=$(mktemp -d)
trap 'rm -rf "$fixture_directory"' EXIT INT TERM

printf '%s\n' \
    '{' \
    '  "name": "facum/efficient-queues-compatibility",' \
    '  "type": "project",' \
    "  \"repositories\": [{\"type\": \"path\", \"url\": \"$package_directory\", \"options\": {\"symlink\": true}}]," \
    '  "require-dev": {' \
    '    "facum/laravel-efficient-queues": "dev-main",' \
    "    \"orchestra/testbench\": \"$testbench_constraint\"," \
    "    \"phpunit/phpunit\": \"$phpunit_constraint\"" \
    '  },' \
    '  "autoload-dev": {' \
    "    \"psr-4\": {\"FacuM\\\\\\\\EfficientQueues\\\\\\\\Tests\\\\\\\\Compatibility\\\\\\\\\": \"$package_directory/tests/Compatibility/\"}" \
    '  },' \
    '  "minimum-stability": "dev",' \
    '  "prefer-stable": true,' \
    '  "config": {"allow-plugins": {"php-http/discovery": true, "kylekatarnls/update-helper": false}}' \
    '}' > "$fixture_directory/composer.json"

cd "$fixture_directory"
COMPOSER_ROOT_VERSION=dev-main composer update --prefer-dist --no-interaction --no-progress
vendor/bin/phpunit --colors=always "$package_directory/tests/Compatibility/CompatibilitySmokeTest.php"
