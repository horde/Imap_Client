<?php

declare(strict_types=1);

/**
 * Copyright 2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @copyright  2026 The Horde Project
 * @license    http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Imap\Client\Test\Unit;

use Horde_Imap_Client_Exception;
use Horde_Imap_Client_Socket;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for clients that connect more than once.
 */
#[CoversNothing]
class SocketReconnectTest extends TestCase
{
    /** @var resource */
    private $server;

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    #[DataProvider('lostConnectionProvider')]
    public function testLoginAfterLostConnection(string $lastCommand, ?array $lang = null): void
    {
        $socket = new Horde_Imap_Client_Socket([
            'hostspec' => '127.0.0.1',
            'lang' => $lang,
            'password' => 'pass',
            'port' => $this->startServer($lastCommand),
            'username' => 'user',
        ]);
        try {
            $socket->login();
            $this->fail('The server must close the first connection.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(Horde_Imap_Client_Exception::DISCONNECT, $e->getCode());
        }

        $socket->login();

        /* The server doesn't offer IDLE in its greeting. */
        $this->assertTrue($socket->capability->query('IDLE'));
    }

    public static function lostConnectionProvider(): array
    {
        return [
            'lost during the login' => ['LOGIN'],
            'lost after the login' => ['CAPABILITY'],
            'lost after the login, language refused' => ['CAPABILITY', ['de']],
        ];
    }

    public function testPreauthenticatedConnection(): void
    {
        $socket = new Horde_Imap_Client_Socket([
            'hostspec' => '127.0.0.1',
            'password' => 'pass',
            'port' => $this->startServer('LOGIN', 'PREAUTH'),
            'username' => 'user',
        ]);

        $socket->login();
        $this->assertTrue($socket->capability->query('IDLE'));

        $socket->logout();
        $socket->login();
        $this->assertTrue($socket->capability->query('IDLE'));
    }

    /**
     * @return int  The port of the server.
     */
    private function startServer(string $lastCommand, string $greeting = 'OK'): int
    {
        if (PHP_SAPI !== 'cli') {
            $this->markTestSkipped('Runs a script with the PHP CLI.');
        }

        $this->server = proc_open(
            [
                PHP_BINARY,
                '-d',
                'display_errors=stderr',
                __DIR__ . '/../fixtures/login_server.php',
                $lastCommand,
                $greeting,
            ],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($this->server);

        return (int) explode(':', fgets($pipes[1]))[1];
    }
}
