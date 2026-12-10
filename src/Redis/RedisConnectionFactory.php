<?php

declare(strict_types=1);

namespace Semitexa\Core\Redis;

use Predis\Command\RawCommand;
use Predis\Connection\Factory;
use Predis\Connection\NodeConnectionInterface;

/**
 * Predis's own connection factory, except that the password "0" still
 * authenticates.
 *
 * Predis 3 decides whether to authenticate with `!empty($parameters->password)`,
 * and PHP's empty() is true for the string "0": a server whose password is "0"
 * got no AUTH and refused every command, where Predis 2 (isset + strlen) sent
 * it. For that one password this factory puts a `HELLO … AUTH` in front of the
 * commands Predis adds itself. On Redis 6 and later it authenticates, and the
 * plain HELLO after it is a harmless repeat; on Redis below 6 the HELLO fails,
 * and Predis answers a failed HELLO that carries AUTH with a plain
 * `AUTH <password>`, as it does for any other password.
 *
 * Every other password, and no password, go to Predis unchanged.
 */
final class RedisConnectionFactory extends Factory
{
    protected function prepareConnection(NodeConnectionInterface $connection): void
    {
        $parameters = $connection->getParameters();

        if ($parameters->password === '0') {
            // Unset reads as null; (string) makes it the empty string.
            $username = (string) $parameters->username;
            $connection->addConnectCommand(new RawCommand('HELLO', [
                $parameters->protocol ?? 2,
                'AUTH',
                $username !== '' ? $username : 'default',
                '0',
            ]));
        }

        parent::prepareConnection($connection);
    }
}
