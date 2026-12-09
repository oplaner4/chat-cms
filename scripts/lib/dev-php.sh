# Sourced by scripts/test, scripts/lint, scripts/captainhook and scripts/release: runs PHP on the local PHP when it can
# run the tests (tools/dev-php-check.php), otherwise in the dev container (local-or-docker.sh decides). --docker as the
# first argument, or CHATCMS_DOCKER=1 (or true, yes), forces the container. The caller has already changed to the
# repository root.
#
# Internal test overrides (DevScriptsTest), not for users: CHATCMS_PHP_BIN (default php) and CHATCMS_COMPOSER_BIN
# (default composer); CHATCMS_DOCKER_BIN as in local-or-docker.sh.

. scripts/lib/local-or-docker.sh

# The CHECK of local_or_docker for PHP (and Composer when dev_php_need_composer is set).
dev_php_check() {
    if ! command -v "$php" >/dev/null 2>&1; then
        echo "no local PHP"
        return 1
    fi
    # Only the check's last line of output counts: PHP startup warnings (stderr, or stdout with
    # display_startup_errors) stay out of the message.
    if ! out="$("$php" tools/dev-php-check.php 2>/dev/null)"; then
        found="$(printf '%s\n' "$out" | tail -n 1)"
        echo "local ${found:-PHP cannot run tools/dev-php-check.php}"
        return 1
    fi
    version="$(printf '%s\n' "$out" | tail -n 1)"
    if [ -n "$dev_php_need_composer" ] && ! "$composer" --version >/dev/null 2>&1; then
        echo "local PHP $version but no local Composer"
        return 1
    fi
    echo "local PHP $version"
}

# dev_php_select LABEL FORCE [composer]: decides where PHP runs and says so on stderr. Sets dev_php_local to 1 (the local
# PHP) or empty (the dev container), and php, composer and docker to the commands. FORCE non-empty: the container.
# With "composer", the local way also needs a working Composer. Exits 2 when neither way is available.
dev_php_select() {
    php="${CHATCMS_PHP_BIN:-php}"
    composer="${CHATCMS_COMPOSER_BIN:-composer}"
    dev_php_need_composer="${3:-}"
    needs="PHP 8.3+ with json, mbstring, openssl, curl, gd (JPEG, WebP), fileinfo, zip, dom, xmlwriter and tokenizer"
    [ -z "$dev_php_need_composer" ] || needs="$needs and Composer"
    local_or_docker "$1" "$2" dev "$needs" dev_php_check
    dev_php_local="$use_local"
}

# dev_php_exec LABEL DOCKER_FLAGS TOOL [ARGS...]: runs a tool from app/vendor/bin. LABEL names the script in messages,
# DOCKER_FLAGS is "" or -T.
dev_php_exec() {
    label="$1" flags="$2" tool="$3"
    shift 3
    force=
    if [ "${1:-}" = "--docker" ]; then
        force=1
        shift
    fi
    dev_php_select "$label" "$force"
    if [ -n "$dev_php_local" ]; then
        exec "$php" "$tool" "$@"
    fi
    # shellcheck disable=SC2086 # $flags is empty or a single option
    exec "$docker" compose run --rm $flags dev "$tool" "$@"
}
