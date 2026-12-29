#!/usr/bin/env bash
set -euo pipefail

compose=(docker compose --env-file .env --env-file .env.local -f docker-compose.yml)
passwords=("${CATALOG_RUNTIME_PASSWORD:?}" "${CATALOG_MIGRATOR_PASSWORD:?}" "${CATALOG_WORKER_PASSWORD:?}")
for i in "${!passwords[@]}"; do
    value=${passwords[i]}
    [[ $value != *$'\n'* && $value != *$'\r'* && $value != "${POSTGRES_PASSWORD:?}" ]]
    for previous in "${passwords[@]:0:i}"; do
        [[ $value != "$previous" ]] || { echo 'Use distinct PostgreSQL passwords.' >&2; exit 1; }
    done
done

# Keep password confirmations on stdin. The SQL files are public repository content.
provision() {
    # Command substitution strips trailing newlines, which are part of the verified function body.
    local body
    body=$(tr -d '\r' < app/database/postgresql/catalog-change-body.sql; printf .)
    "${compose[@]}" exec -T postgres bash -ec '
        exec psql -XqwAt -U "$POSTGRES_USER" -d "$POSTGRES_DB" -1 -v ON_ERROR_STOP=1 \
            -v "mode=$1" -v "prepare=$2" -v "catalog_body=$3" -f <(printf "%s\n" "$4")
    ' provision "$1" "$2" "${body%.}" \
        "$(cat docker/release/postgresql/prepare.sql app/database/postgresql/table-access.sql docker/release/postgresql/verify.sql)" >/dev/null
}

for value in "${passwords[@]}"; do printf '%s\n%s\n' "$value" "$value"; done | provision prepare true
DB_PASSWORD="$CATALOG_MIGRATOR_PASSWORD" "${compose[@]}" exec -T -e DB_USERNAME=pizza_migrator -e DB_PASSWORD php php artisan migrate
provision verify false </dev/null
