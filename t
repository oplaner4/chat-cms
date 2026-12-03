#!/bin/sh
exec docker compose run --rm dev app/vendor/bin/phpunit "$@"
