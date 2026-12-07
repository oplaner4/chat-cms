# The node service of compose.yaml (scripts/js): Node and the pnpm of "packageManager" in package.json, installed
# once here. After changing packageManager, rebuild: docker compose build node
FROM node:26.14.0-bookworm-slim
COPY package.json /tmp/package.json
RUN set -eu; \
    version="$(node -p "const v = /^pnpm@(\\d[^+]*)/.exec(require('/tmp/package.json').packageManager || ''); v ? v[1] : ''")"; \
    [ -n "$version" ] || { echo 'package.json needs "packageManager": "pnpm@<version>"' >&2; exit 1; }; \
    npm install -g "pnpm@$version"; \
    npm cache clean --force; \
    rm /tmp/package.json
