<?php

declare(strict_types=1);

function composeDsnComponent(string $name): string
{
    $value = getenv($name);
    if (false === $value || '' === $value || 1 !== preg_match('//u', $value)) {
        throw new RuntimeException($name . ' must be a non-empty UTF-8 string.');
    }

    return $value;
}

function composeDsn(string $type): string
{
    if ('database' === $type) {
        if (false !== getenv('DATABASE_URL')) {
            throw new RuntimeException('DATABASE_URL and raw database components cannot both be supplied.');
        }
        $user = rawurlencode(composeDsnComponent('APP_DB_USER'));
        $password = rawurlencode(composeDsnComponent('APP_DB_PASSWORD'));
        $database = rawurlencode(composeDsnComponent('APP_DB_NAME'));
        return "postgresql://{$user}:{$password}@postgres:5432/{$database}?serverVersion=18&charset=utf8";
    }

    if ('amqp' === $type) {
        if (false !== getenv('MESSENGER_REPORT_TRANSPORT_DSN')) {
            throw new RuntimeException('MESSENGER_REPORT_TRANSPORT_DSN and raw AMQP components cannot both be supplied.');
        }
        $user = rawurlencode(composeDsnComponent('APP_AMQP_USER'));
        $password = rawurlencode(composeDsnComponent('APP_AMQP_PASSWORD'));
        $vhost = composeDsnComponent('APP_AMQP_VHOST');
        if ('/' !== $vhost) {
            throw new RuntimeException('APP_AMQP_VHOST must be /.');
        }
        return "amqp://{$user}:{$password}@rabbitmq:5672/%2f";
    }

    throw new RuntimeException('Expected database or amqp.');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        echo composeDsn($argv[1] ?? '');
    } catch (RuntimeException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");
        exit(1);
    }
}
