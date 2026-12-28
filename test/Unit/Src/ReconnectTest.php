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

namespace Horde\Imap\Client\Test\Unit\Src;

use Exception;
use Horde\Imap\Client\ConnectionConfig;
use Horde\Imap\Client\Exception\ConnectionException;
use Horde\Imap\Client\ImapClient;
use Horde\Imap\Client\Pop3Client;
use Horde\Imap\Client\Pop3FetchQuery;
use Horde\Imap\Client\Pop3IdSet;
use Horde\Imap\Client\SecureMode;
use Horde\Sasl\Credentials\PasswordCredentials;
use Horde\Sasl\Credentials\PlainSecret;
use Horde\Socket\Client\Client as SocketClient;
use Horde\Socket\Client\ConnectionConfig as SocketConnectionConfig;
use Horde\Socket\Client\Exception\StreamException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for clients that log in more than once. The format of the scripts for
 * the connections is described in fixtures/scripted_server.php.
 */
#[CoversClass(ImapClient::class)]
#[CoversClass(Pop3Client::class)]
class ReconnectTest extends TestCase
{
    private const IMAP_LOGIN = [
        '* OK [CAPABILITY IMAP4rev1] Ready.',
        ['LOGIN', 'A1 OK Logged in.'],
        ['CAPABILITY', "* CAPABILITY IMAP4rev1 LANGUAGE\r\nA2 OK Completed."],
        ['LANGUAGE', "* LANGUAGE (de)\r\nA3 OK Completed."],
    ];

    private const POP3_LOGIN = [
        '+OK Ready.',
        ['CAPA', '-ERR Unknown command.'],
        ['USER', '+OK'],
        ['PASS', '+OK Logged in.'],
    ];

    private const SESSION = [
        ImapClient::class => [...self::IMAP_LOGIN, ['NOOP', 'A4 OK Completed.']],
        Pop3Client::class => [...self::POP3_LOGIN, ['NOOP', '+OK']],
    ];

    /** @var resource */
    private $server;

    public function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    #[DataProvider('logoutProvider')]
    public function testLoginAfterLogout(string $class, array $first): void
    {
        $client = $this->client($class, [$first, self::SESSION[$class]]);

        $client->login();
        $client->logout();
        $this->assertFails($client->noop(...));

        $client->login();
        $client->noop();
    }

    public static function logoutProvider(): array
    {
        return [
            'IMAP' => [
                ImapClient::class,
                [...self::IMAP_LOGIN, ['LOGOUT', "* BYE\r\nA4 OK Completed."]],
            ],
            'POP3' => [
                Pop3Client::class,
                [...self::POP3_LOGIN, ['QUIT', '+OK Bye.']],
            ],
            'POP3, only the first greeting supports APOP' => [
                Pop3Client::class,
                [
                    '+OK Ready. <1@example.org>',
                    ['CAPA', '-ERR Unknown command.'],
                    ['APOP', '+OK Logged in.'],
                    ['QUIT', '+OK Bye.'],
                ],
            ],
        ];
    }

    #[DataProvider('lostConnectionProvider')]
    public function testLoginAfterLostConnection(string $class, array $first): void
    {
        $client = $this->client($class, [$first, self::SESSION[$class]]);

        $client->login();
        $this->assertFails($client->noop(...));

        $client->login();
        $client->noop();
    }

    public static function lostConnectionProvider(): array
    {
        return [
            'IMAP' => [ImapClient::class, self::IMAP_LOGIN],
            'POP3' => [Pop3Client::class, self::POP3_LOGIN],
        ];
    }

    public function testImapLogoutAfterLostConnection(): void
    {
        $client = $this->client(ImapClient::class, [self::IMAP_LOGIN, self::SESSION[ImapClient::class]]);
        $client->login();
        $this->assertFails($client->noop(...));

        $client->logout();

        $client->login();
        $client->noop();
    }

    #[DataProvider('lostConnectionProvider')]
    public function testCommandAfterRefusedReconnect(string $class, array $first): void
    {
        $client = $this->client($class, [$first]);
        $client->login();
        $this->assertFails($client->noop(...));
        // Waits until the server is gone.
        proc_close($this->server);
        $this->assertFails($client->login(...));

        // The command must not try to connect, because it would run without a login.
        $this->expectException(StreamException::class);
        $this->expectExceptionMessage('Not connected');
        $client->noop();
    }

    #[DataProvider('lostConnectionProvider')]
    public function testInjectedSocketIsNotReplaced(string $class, array $first): void
    {
        $client = $this->client($class, [$first, self::SESSION[$class]], injected: true);
        $client->login();
        $this->assertFails($client->noop(...));

        $this->expectException(StreamException::class);
        $this->expectExceptionMessage('Not connected');
        $client->login();
    }

    #[DataProvider('failedLoginProvider')]
    public function testLoginAfterFailedLogin(string $class, string $greeting): void
    {
        $client = $this->client($class, [[$greeting], self::SESSION[$class]]);

        $this->assertFails($client->login(...));

        $client->login();
        $client->noop();
    }

    public static function failedLoginProvider(): array
    {
        return [
            'IMAP, refused' => [ImapClient::class, '* BYE Too many connections.'],
            'IMAP, connection lost' => [ImapClient::class, '* OK Ready.'],
            'POP3, refused' => [Pop3Client::class, '-ERR Too many connections.'],
            'POP3, connection lost' => [Pop3Client::class, '+OK Ready.'],
        ];
    }

    #[DataProvider('failedTlsHandshakeProvider')]
    public function testLoginAfterFailedTlsHandshake(string $class, array $connection): void
    {
        $client = $this->client($class, [$connection, $connection], SecureMode::Tls);

        $this->assertFails($client->login(...));

        // The second login must reach the TLS handshake as well.
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Could not open secure connection');
        $client->login();
    }

    public static function failedTlsHandshakeProvider(): array
    {
        return [
            'IMAP' => [
                ImapClient::class,
                ['* OK [CAPABILITY IMAP4rev1 STARTTLS] Ready.', ['STARTTLS', 'A1 OK']],
            ],
            'POP3' => [
                Pop3Client::class,
                ['+OK Ready.', ['CAPA', "+OK\r\nSTLS\r\n."], ['STLS', '+OK']],
            ],
        ];
    }

    #[DataProvider('messageDataProvider')]
    public function testPop3FetchFailsAfterNewLogin(Pop3FetchQuery $query, array $answers): void
    {
        $client = $this->client(Pop3Client::class, [
            [...self::POP3_LOGIN, ...$answers, ['QUIT', '+OK Bye.']],
            self::POP3_LOGIN,
        ]);
        $client->login();
        $messages = $client->fetch('INBOX', new Pop3IdSet([1, 2], true), $query);
        $messages->current();

        $client->logout();
        $client->login();

        $this->expectException(ConnectionException::class);
        $messages->next();
    }

    public static function messageDataProvider(): array
    {
        return [
            'message' => [
                (new Pop3FetchQuery())->fullMsg(),
                [['RETR 1', "+OK\r\nFirst\r\n."]],
            ],
            'header' => [
                (new Pop3FetchQuery())->headerText(),
                [['CAPA', "+OK\r\nTOP\r\n."], ['TOP 1', "+OK\r\nFirst\r\n\r\n."]],
            ],
        ];
    }

    private function assertFails(callable $command): void
    {
        try {
            $command();
        } catch (Exception) {
            return;
        }
        $this->fail('The command must fail.');
    }

    /**
     * @param class-string<ImapClient|Pop3Client> $class
     * @param list<list<string|array{string, string}>> $connections
     */
    private function client(
        string $class,
        array $connections,
        SecureMode $secure = SecureMode::None,
        bool $injected = false,
    ): ImapClient|Pop3Client {
        if (PHP_SAPI !== 'cli') {
            $this->markTestSkipped('Runs a script with the PHP CLI.');
        }

        $this->server = proc_open(
            [
                PHP_BINARY,
                '-d',
                'display_errors=stderr',
                __DIR__ . '/../../fixtures/scripted_server.php',
                json_encode($connections),
            ],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($this->server);

        $port = (int) explode(':', fgets($pipes[1]))[1];

        return new $class(
            new ConnectionConfig(
                hostspec: '127.0.0.1',
                port: $port,
                secure: $secure,
                readTimeout: 5,
                lang: ['de'],
            ),
            new PasswordCredentials('alice', new PlainSecret('hunter2')),
            client: $injected ? new SocketClient(new SocketConnectionConfig('127.0.0.1', $port)) : null,
        );
    }
}
