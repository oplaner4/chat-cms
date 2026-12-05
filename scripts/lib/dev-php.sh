# Sourced by scripts/test and scripts/lint: runs a PHP tool from app/vendor/bin on the local PHP when it can run the
# tests (tools/dev-php-check.php), otherwise in the dev container. --docker as the first argument, or
# CHATCMS_DOCKER=1 (or true, yes), forces the container. The caller has already changed to the repository root.
#
# Internal test overrides (DevScriptsTest), not for users: CHATCMS_PHP_BIN (default php) and CHATCMS_DOCKER_BIN
# (default docker).

# dev_php_exec LABEL DOCKER_FLAGS TOOL [ARGS...]: LABEL names the script in messages, DOCKER_FLAGS is "" or -T.
dev_php_exec() {
    label="$1" flags="$2" tool="$3"
    shift 3
    php="${CHATCMS_PHP_BIN:-php}"
    docker="${CHATCMS_DOCKER_BIN:-docker}"

    force=
    if [ "${1:-}" = "--docker" ]; then
        force=1
        shift
    fi
    case "$(printf '%s' "${CHATCMS_DOCKER:-}" | tr '[:upper:]' '[:lower:]')" in
        1 | true | yes) force=1 ;;
    esac

    if [ -z "$force" ]; then
        if command -v "$php" >/dev/null 2>&1; then
            # Only the check's last line of output counts: PHP startup warnings (stderr, or stdout with
            # display_startup_errors) stay out of the message.
            if out="$("$php" tools/dev-php-check.php 2>/dev/null)"; then
                echo "$label: local PHP $(printf '%s\n' "$out" | tail -n 1)" >&2
                exec "$php" "$tool" "$@"
            fi
            found="$(printf '%s\n' "$out" | tail -n 1)"
            why="local ${found:-PHP cannot run tools/dev-php-check.php}"
        else
            why="no local PHP"
        fi
        if ! command -v "$docker" >/dev/null 2>&1; then
            echo "$label: needs PHP 8.3+ with json, mbstring, openssl, curl, gd (JPEG, WebP), fileinfo, zip, dom, xmlwriter and tokenizer, or Docker ($why)" >&2
            exit 2
        fi
        echo "$label: $why; using Docker" >&2
    else
        if ! command -v "$docker" >/dev/null 2>&1; then
            echo "$label: Docker was requested but is not installed" >&2
            exit 2
        fi
        echo "$label: Docker dev container" >&2
    fi
    # shellcheck disable=SC2086 # $flags is empty or a single option
    exec "$docker" compose run --rm $flags dev "$tool" "$@"
}
