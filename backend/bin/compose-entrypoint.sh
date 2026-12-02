#!/bin/sh
set -eu

has_any() {
    for name in "$@"; do
        if printenv "$name" > /dev/null; then
            return 0
        fi
    done
    return 1
}

if has_any APP_DB_USER APP_DB_PASSWORD APP_DB_NAME; then
    DATABASE_URL="$(php /usr/local/bin/compose-dsn.php database)"
    export DATABASE_URL
    unset APP_DB_USER APP_DB_PASSWORD APP_DB_NAME
fi

if has_any APP_AMQP_USER APP_AMQP_PASSWORD APP_AMQP_VHOST; then
    MESSENGER_REPORT_TRANSPORT_DSN="$(php /usr/local/bin/compose-dsn.php amqp)"
    export MESSENGER_REPORT_TRANSPORT_DSN
    unset APP_AMQP_USER APP_AMQP_PASSWORD APP_AMQP_VHOST
fi

exec docker-php-entrypoint "$@"
