#!/usr/bin/env bash
# php -l on every file of the package that the running PHP version must be able to parse.
#
# lib/Laravel (where the tree has it) uses PHP 8.1 syntax and is only loaded behind the version guard
# in the service provider, so below PHP 8.1 only the provider and the contracts are linted there.
set -u

files=$(find lib init.php $(test -d config && echo config) -name '*.php' | sort)
if php -r 'exit(PHP_VERSION_ID < 80100 ? 0 : 1);'; then
    files=$(
        echo "$files" | grep -v '^lib/Laravel/'
        echo "$files" | grep -E '^lib/Laravel/(CronitorServiceProvider\.php|Contracts/)' || true
    )
fi

status=0
for file in $files; do
    php -l "$file" > /dev/null || status=1
done
echo "PHP $(php -r 'echo PHP_VERSION;'): linted $(echo "$files" | wc -l) files"
exit $status
