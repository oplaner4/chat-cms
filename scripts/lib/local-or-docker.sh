# Sourced by the dev scripts (through dev-php.sh, or directly): decides whether a tool runs on this machine or in a
# container of compose.yaml, the same way for every script. The caller has already changed to the repository root.
#
# Internal test override (DevScriptsTest), not for users: CHATCMS_DOCKER_BIN (default docker).

# local_or_docker LABEL FORCE CONTAINER NEEDS CHECK
#   LABEL      names the script in messages ("test", "js", ...)
#   FORCE      non-empty: the container (the script's --docker option); CHATCMS_DOCKER=1 (or true, yes) does the same
#   CONTAINER  the compose service, for the message ("dev", "node")
#   NEEDS      what the local way needs, for the message when neither way is available
#   CHECK      a function of the caller: prints one line and returns 0 when the local tool qualifies ("local PHP 8.4.1"),
#              otherwise prints why not and returns non-zero ("no local pnpm", "local pnpm 9.1.0, not 10.2.0")
# Says on stderr which way and why, sets use_local to 1 (this machine) or empty (the container) and docker to the docker
# command. Exits 2 when neither way is available.
local_or_docker() {
    lod_label="$1" lod_force="$2" lod_container="$3" lod_needs="$4" lod_check="$5"
    docker="${CHATCMS_DOCKER_BIN:-docker}"
    use_local=

    case "$(printf '%s' "${CHATCMS_DOCKER:-}" | tr '[:upper:]' '[:lower:]')" in
        1 | true | yes) lod_force=1 ;;
    esac

    if [ -n "$lod_force" ]; then
        if ! command -v "$docker" >/dev/null 2>&1; then
            echo "$lod_label: Docker was requested but is not installed" >&2
            exit 2
        fi
        echo "$lod_label: Docker $lod_container container" >&2
        return 0
    fi

    if lod_why="$("$lod_check")"; then
        echo "$lod_label: $lod_why" >&2
        use_local=1
        return 0
    fi
    if ! command -v "$docker" >/dev/null 2>&1; then
        echo "$lod_label: needs $lod_needs, or Docker ($lod_why)" >&2
        exit 2
    fi
    echo "$lod_label: $lod_why; using Docker" >&2
}

# export_docker_user: compose.yaml runs the containers as UID:GID, so the files they write stay the caller's.
export_docker_user() {
    : "${UID:=$(id -u)}"
    GID="$(id -g)"
    export UID GID
}
