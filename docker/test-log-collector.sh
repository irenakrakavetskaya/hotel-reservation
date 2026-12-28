#!/bin/sh
set -eu

dir="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"

docker run --rm --pull=never --network none \
    -v "$dir/log-collector.sh:/opt/log-collector.sh:ro" \
    -e COMPOSE_PROJECT_NAME=test \
    --entrypoint sh docker:28.5.2-cli -ec '
        mkdir -p /logs /project /mock
        cat > /mock/docker <<'"'"'EOF'"'"'
#!/bin/sh
if [ "$*" != "compose -p test -f /project/docker-compose.yml logs --follow --timestamps --no-color --tail 0" ]; then
    echo "Unexpected docker compose arguments: $*" >&2
    exit 1
fi
printf "%s\n" "new log entry"
EOF
        chmod +x /mock/docker
        export PATH="/mock:$PATH"
        sh /opt/log-collector.sh
        test "$(cat /logs/compose-test.log)" = "new log entry"
    '
