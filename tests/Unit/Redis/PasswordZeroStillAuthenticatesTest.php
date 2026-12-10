<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Redis;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Command\CommandInterface;
use Predis\Connection\AbstractConnection;
use Semitexa\Core\Redis\RedisConnectionFactory;

/**
 * Predis 3 tests the password with empty(), which is true for "0", so a server
 * whose password is "0" got no AUTH at all. Nothing here connects: the factory
 * only queues the commands a connection sends when it opens.
 */
final class PasswordZeroStillAuthenticatesTest extends TestCase
{
    /**
     * @param array<string, mixed> $parameters
     * @return list<array{string, list<mixed>}>
     */
    private function connectCommands(array $parameters): array
    {
        $connection = (new RedisConnectionFactory())->create(
            ['scheme' => 'tcp', 'host' => 'redis.invalid', 'port' => 6379] + $parameters,
        );

        self::assertInstanceOf(AbstractConnection::class, $connection);

        $commands = [];
        foreach ($connection->getInitCommands() as $command) {
            self::assertInstanceOf(CommandInterface::class, $command);
            $commands[] = [$command->getId(), array_values($command->getArguments())];
        }

        return $commands;
    }

    /**
     * @param list<array{string, list<mixed>}> $commands
     * @return list<list<mixed>>
     */
    private function authenticatingHellos(array $commands): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c[1],
            array_filter($commands, static fn (array $c): bool => $c[0] === 'HELLO' && in_array('AUTH', $c[1], true)),
        ));
    }

    #[Test]
    public function the_password_zero_is_sent_first(): void
    {
        $commands = $this->connectCommands(['password' => '0']);

        self::assertSame('HELLO', $commands[0][0]);
        self::assertSame([2, 'AUTH', 'default', '0'], $commands[0][1]);
    }

    #[Test]
    public function the_password_zero_keeps_its_username(): void
    {
        $commands = $this->connectCommands(['password' => '0', 'username' => 'app']);

        self::assertSame([2, 'AUTH', 'app', '0'], $commands[0][1]);
    }

    #[Test]
    public function an_ordinary_password_is_sent_once_as_predis_sends_it(): void
    {
        $hellos = $this->authenticatingHellos($this->connectCommands(['password' => 'secret']));

        self::assertSame([[2, 'AUTH', 'default', 'secret', 'SETNAME', 'predis']], $hellos);
    }

    #[Test]
    public function no_password_sends_no_auth(): void
    {
        $commands = $this->connectCommands([]);

        // Predis's own HELLO is still queued: an empty list would pass the check below.
        self::assertSame(['HELLO', [2, 'SETNAME', 'predis']], $commands[0] ?? null);
        self::assertSame([], $this->authenticatingHellos($commands));
    }
}
