# Sourced by scripts/test, scripts/lint, scripts/captainhook and scripts/release: runs PHP on the local PHP when it can
# run the tests (tools/dev-php-check.php), otherwise in the dev container. --docker as the first argument, or
# CHATCMS_DOCKER=1 (or true, yes), forces the container. The caller has already changed to the repository root.
#
# Internal test overrides (DevScriptsTest), not for users: CHATCMS_PHP_BIN (default php), CHATCMS_COMPOSER_BIN
# (default composer) and CHATCMS_DOCKER_BIN (default docker).

# dev_php_select LABEL FORCE [composer]: decides where PHP runs and says so on stderr. Sets dev_php_local to 1 (the local
# PHP) or empty (the dev container), and php, composer and docker to the commands. FORCE non-empty: the container.
# With "composer", the local way also needs a working Composer. Exits 2 when neither way is available.
dev_php_select() {
    label="$1" force="$2" need_composer="${3:-}"
    php="${CHATCMS_PHP_BIN:-php}"
    composer="${CHATCMS_COMPOSER_BIN:-composer}"
    docker="${CHATCMS_DOCKER_BIN:-docker}"
    dev_php_local=

    case "$(printf '%s' "${CHATCMS_DOCKER:-}" | tr '[:upper:]' '[:lower:]')" in
        1 | true | yes) force=1 ;;
    esac

    if [ -n "$force" ]; then
        if ! command -v "$docker" >/dev/null 2>&1; then
            echo "$label: Docker was requested but is not installed" >&2
            exit 2
        fi
        echo "$label: Docker dev container" >&2
        return 0
    fi

    if command -v "$php" >/dev/null 2>&1; then
        # Only the check's last line of output counts: PHP startup warnings (stderr, or stdout with
        # display_startup_errors) stay out of the message.
        if out="$("$php" tools/dev-php-check.php 2>/dev/null)"; then
            version="$(printf '%s\n' "$out" | tail -n 1)"
            if [ -z "$need_composer" ] || "$composer" --version >/dev/null 2>&1; then
                echo "$label: local PHP $version" >&2
                dev_php_local=1
                return 0
            fi
            why="local PHP $version but no local Composer"
        else
            found="$(printf '%s\n' "$out" | tail -n 1)"
            why="local ${found:-PHP cannot run tools/dev-php-check.php}"
        fi
    else
        why="no local PHP"
    fi
    if ! command -v "$docker" >/dev/null 2>&1; then
        needs="PHP 8.3+ with json, mbstring, openssl, curl, gd (JPEG, WebP), fileinfo, zip, dom, xmlwriter and tokenizer"
        [ -z "$need_composer" ] || needs="$needs and Composer"
        echo "$label: needs $needs, or Docker ($why)" >&2
        exit 2
    fi
    echo "$label: $why; using Docker" >&2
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
