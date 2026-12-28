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

use Horde\Imap\Client\Test\Stub\Connection;
use Horde\Imap\Client\Test\Stub\Socket;
use Horde_Imap_Client_Exception;
use Horde_Imap_Client_Exception_ServerResponse;
use Horde_Imap_Client_Search_Query;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for server responses that arrive after a read timeout, and for
 * commands that are abandoned after 'read_timeout'.
 */
#[CoversNothing]
class SocketReadTimeoutTest extends TestCase
{
    /* CRAM-MD5 exchange from RFC 2195 [2]. */
    public const CRAM_USERNAME = 'tim';
    public const CRAM_PASSWORD = 'tanstaaftanstaaf';
    public const CRAM_CHALLENGE = 'PDE4OTYuNjk3MTcwOTUyQHBvc3RvZmZpY2UucmVzdG9uLm1jaS5uZXQ+';
    public const CRAM_RESPONSE = 'dGltIGI5MTNhNjAyYzdlZGE3YTQ5NWI0ZTZlNzMzNGQzODkw';

    /**
     * Servers like Dovecot delay their answers after failed logins. A
     * continuation request that arrives after a read timeout must still be
     * answered, or the client sends its next command while the server waits
     * for the continuation data.
     */
    public function testLateResponsesAreProcessed(): void
    {
        $connection = new Connection([
            Connection::READ_TIMEOUT,
            Connection::READ_TIMEOUT,
            '+ ' . self::CRAM_CHALLENGE,
            Connection::READ_TIMEOUT,
            '1 NO [AUTHENTICATIONFAILED] Authentication failed.',
        ]);
        $socket = $this->createSocket($connection, 120);

        try {
            $socket->tryLogin('CRAM-MD5');
            $this->fail('tryLogin() must throw the NO response.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertInstanceOf(Horde_Imap_Client_Exception_ServerResponse::class, $e);
        }

        $this->assertSame(
            ['1 AUTHENTICATE CRAM-MD5', self::CRAM_RESPONSE],
            $connection->written
        );
    }

    public function testContinuationWaitDropsConnectionAfterReadTimeout(): void
    {
        $connection = new Connection([
            Connection::READ_TIMEOUT,
        ]);
        $socket = $this->createSocket($connection, 0);

        $this->assertReadTimeout(function () use ($socket) {
            $socket->tryLogin('CRAM-MD5');
        });

        $this->assertFalse($socket->hasConnection());
    }

    public function testTaggedResponseWaitDropsConnectionAfterReadTimeout(): void
    {
        $connection = new Connection([
            '+ ' . self::CRAM_CHALLENGE,
            Connection::READ_TIMEOUT,
        ]);
        $socket = $this->createSocket($connection, 0);

        $this->assertReadTimeout(function () use ($socket) {
            $socket->tryLogin('CRAM-MD5');
        });

        $this->assertFalse($socket->hasConnection());
    }

    /**
     * Without this, the next mechanism's command goes into the abandoned
     * AUTHENTICATE as continuation data, or to a dropped connection.
     */
    public function testLoginStopsTryingMechanismsWhenConnectionWasDropped(): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1 AUTH=CRAM-MD5',
            '1 OK CAPABILITY completed.',
            Connection::READ_TIMEOUT,
        ]);
        $socket = $this->createSocket($connection, 0);

        $this->assertReadTimeout(function () use ($socket) {
            $socket->login();
        });

        $this->assertSame(
            ['1 CAPABILITY', '2 AUTHENTICATE CRAM-MD5'],
            $connection->written
        );
    }

    #[DataProvider('refusedLoginProvider')]
    public function testLoginReportsWrongPasswordWhenConnectionWasDroppedLater($response): void
    {
        $socket = $this->createSocket(new Connection([
            '* CAPABILITY IMAP4rev1 AUTH=CRAM-MD5',
            '1 OK CAPABILITY completed.',
            '2 ' . $response,
            Connection::READ_TIMEOUT,
        ]), 0);

        $this->expectException(Horde_Imap_Client_Exception::class);
        $this->expectExceptionCode(Horde_Imap_Client_Exception::LOGIN_AUTHENTICATIONFAILED);
        $socket->login();
    }

    public static function refusedLoginProvider(): array
    {
        return [
            ['NO [AUTHENTICATIONFAILED] Authentication failed.'],
            ['NO Login failed.'],
        ];
    }

    public function testLoginReportsFailedServerVerification(): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1 AUTH=XOAUTH2 AUTH=SCRAM-SHA-1 AUTH=CRAM-MD5',
            '1 OK CAPABILITY completed.',
            '+ ',
            '2 NO Login failed.',
            '+ ',
            '+ ' . base64_encode('r=nonce,s=c2FsdA==,i=1'),
            '+ ' . base64_encode('v=signature'),
            '* BYE Logging out.',
        ]);
        $socket = $this->createSocket($connection, 0);
        $socket->setParam('xoauth2_token', 'token');

        try {
            $socket->login();
            $this->fail('login() must fail.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(
                Horde_Imap_Client_Exception::LOGIN_SERVER_VERIFICATION_FAILED,
                $e->getCode()
            );
        }
    }

    /**
     * The refused login with the previous mechanism must not hide that the
     * server failed the verification in the login from scratch.
     */
    public function testRepeatedLoginReportsFailedServerVerification(): void
    {
        $socket = $this->createSocket(new Connection([
            '* CAPABILITY IMAP4rev1',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
        ]), 0);
        $socket->login();
        $socket->logout();

        $socket->setConnection(new Connection([
            '3 NO Login failed.',
            '* CAPABILITY IMAP4rev1 AUTH=SCRAM-SHA-1',
            '4 OK CAPABILITY completed.',
            '+ ',
            '+ ' . base64_encode('r=nonce,s=c2FsdA==,i=1'),
            '+ ' . base64_encode('v=signature'),
        ]));

        $this->expectException(Horde_Imap_Client_Exception::class);
        $this->expectExceptionCode(Horde_Imap_Client_Exception::LOGIN_SERVER_VERIFICATION_FAILED);
        $socket->login();
    }

    public function testDigestMd5LoginSucceedsWhenServerConfirmsRspauth(): void
    {
        $connection = $this->digestMd5Connection([
            '* CAPABILITY IMAP4rev1 AUTH=DIGEST-MD5',
            '1 OK CAPABILITY completed.',
            '+ ' . base64_encode('nonce="nonce",algorithm=md5-sess'),
            Connection::DIGEST_MD5_RSPAUTH,
            '2 OK [CAPABILITY IMAP4rev1 AUTH=DIGEST-MD5] Logged in.',
        ]);
        $socket = $this->createSocket($connection, 0);

        $socket->login();

        $this->assertTrue($socket->hasConnection());
        $this->assertSame('2 AUTHENTICATE DIGEST-MD5', $connection->written[1]);
    }

    #[DataProvider('unconfirmedLoginProvider')]
    public function testLoginStopsWhenServerDoesNotConfirmDigestMd5(string $response, int $code): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1 AUTH=DIGEST-MD5 AUTH=PLAIN',
            '1 OK CAPABILITY completed.',
            '+ ' . base64_encode('nonce="nonce",algorithm=md5-sess'),
            $response,
        ]);

        $socket = $this->createSocket($connection, 0);

        try {
            $socket->login();
            $this->fail('login() must fail.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame($code, $e->getCode());
        }

        $this->assertFalse($socket->hasConnection());
        // The last line answers the challenge, no other mechanism follows.
        $this->assertCount(3, $connection->written);
        $this->assertSame('2 AUTHENTICATE DIGEST-MD5', $connection->written[1]);
    }

    public static function unconfirmedLoginProvider(): array
    {
        return [
            [
                '+ ' . base64_encode('rspauth=wrong'),
                Horde_Imap_Client_Exception::LOGIN_SERVER_VERIFICATION_FAILED,
            ],
            [
                '+ ' . base64_encode('rspauth='),
                Horde_Imap_Client_Exception::LOGIN_SERVER_VERIFICATION_FAILED,
            ],
            [
                '2 OK Logged in.',
                Horde_Imap_Client_Exception::SERVER_READERROR,
            ],
        ];
    }

    public function testDigestMd5VerificationFailureDropsConnectionOnTryLogin(): void
    {
        $connection = new Connection([
            '+ ' . base64_encode('nonce="nonce",algorithm=md5-sess'),
            '+ ' . base64_encode('rspauth=wrong'),
        ]);
        $socket = $this->createSocket($connection, 0);

        try {
            $socket->tryLogin('DIGEST-MD5');
            $this->fail('tryLogin() must fail.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(
                Horde_Imap_Client_Exception::LOGIN_SERVER_VERIFICATION_FAILED,
                $e->getCode()
            );
        }

        $this->assertFalse($socket->hasConnection());
    }

    public function testRepeatedLoginStopsWhenServerEndsItTooEarly(): void
    {
        $socket = $this->createSocket(new Connection([
            '* CAPABILITY IMAP4rev1 AUTH=CRAM-MD5',
            '1 OK CAPABILITY completed.',
            '+ ' . self::CRAM_CHALLENGE,
            '2 OK [CAPABILITY IMAP4rev1 AUTH=CRAM-MD5] Logged in.',
        ]), 0);
        $socket->login();
        $socket->logout();

        $socket->setConnection(new Connection(['3 OK Logged in.']));
        $socket->nextConnection = new Connection([]);

        try {
            $socket->login();
            $this->fail('login() must fail.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(Horde_Imap_Client_Exception::SERVER_READERROR, $e->getCode());
        }

        $this->assertSame([], $socket->nextConnection->written);
    }

    /**
     * The refused login with the previous mechanism must not hide that the
     * retried login ended before the SASL exchange finished.
     */
    public function testRepeatedLoginReportsReadErrorFromScratch(): void
    {
        $socket = $this->createSocket(new Connection([
            '* CAPABILITY IMAP4rev1',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
        ]), 0);
        $socket->login();
        $socket->logout();

        $socket->setConnection(new Connection([
            '3 NO Login failed.',
            '* CAPABILITY IMAP4rev1 AUTH=CRAM-MD5',
            '4 OK CAPABILITY completed.',
            '5 OK Logged in.',
        ]));

        $this->expectException(Horde_Imap_Client_Exception::class);
        $this->expectExceptionCode(Horde_Imap_Client_Exception::SERVER_READERROR);
        $socket->login();
    }

    public function testRepeatedLoginUsesNewConnectionWhenConnectionWasDropped(): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1',
            '4 OK CAPABILITY completed.',
            '5 OK [CAPABILITY IMAP4rev1] Logged in.',
        ]);

        $this->loginAgainAfterReadTimeout($connection);

        $this->assertSame(
            ['4 CAPABILITY', '5 LOGIN tim tanstaaftanstaaf'],
            $connection->written
        );
    }

    #[DataProvider('refusedLoginProvider')]
    public function testRepeatedLoginReportsWrongPasswordOnNewConnection($response): void
    {
        $this->expectException(Horde_Imap_Client_Exception::class);
        $this->expectExceptionCode(Horde_Imap_Client_Exception::LOGIN_AUTHENTICATIONFAILED);
        $this->loginAgainAfterReadTimeout(new Connection([
            '* CAPABILITY IMAP4rev1',
            '4 OK CAPABILITY completed.',
            '5 ' . $response,
        ]));
    }

    public function testSearchIsNotRepeatedWhenConnectionWasDropped(): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1 ESEARCH',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1 ESEARCH] Logged in.',
            '* 1 EXISTS',
            '3 OK [READ-ONLY] EXAMINE completed.',
            Connection::READ_TIMEOUT,
        ]);
        $socket = $this->createSocket($connection, 0);
        $query = new Horde_Imap_Client_Search_Query();
        $query->charset('UTF-8', false);
        $query->text('été', false);

        $this->assertReadTimeout(function () use ($socket, $query) {
            $socket->search('INBOX', $query);
        });
        $this->assertSame('4 UID SEARCH RETURN (ALL COUNT) CHARSET UTF-8 TEXT {5}', end($connection->written));
    }

    public function testSearchTriesNoOtherCharsetWhenConnectionWasDropped(): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
            '* 1 EXISTS',
            '3 OK [READ-ONLY] EXAMINE completed.',
            '4 NO [BADCHARSET (ISO-8859-1 ISO-8859-15)] Unknown charset.',
            Connection::READ_TIMEOUT,
        ]);
        $socket = $this->createSocket($connection, 0);
        $query = new Horde_Imap_Client_Search_Query();
        $query->charset('UTF-8', false);
        $query->text('été', false);

        $this->assertReadTimeout(function () use ($socket, $query) {
            $socket->search('INBOX', $query);
        });
        $this->assertSame('5 UID SEARCH CHARSET ISO-8859-1 TEXT {3}', end($connection->written));
    }

    public function testNewConnectionTreatsByeAsDisconnect(): void
    {
        $socket = $this->createSocket(
            new Connection([
                '+ ' . self::CRAM_CHALLENGE,
                Connection::READ_TIMEOUT,
            ]),
            0
        );
        $this->assertReadTimeout(function () use ($socket) {
            $socket->tryLogin('CRAM-MD5');
        });
        $socket->setConnection(new Connection([
            '* BYE Idle timeout.',
        ]));

        try {
            $socket->tryLogin('CRAM-MD5');
            $this->fail('A BYE response must end the command.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(Horde_Imap_Client_Exception::DISCONNECT, $e->getCode());
        }
    }

    /**
     * Logs in and out, and then again: first on a connection that times out,
     * then on the given one.
     */
    private function loginAgainAfterReadTimeout(Connection $connection)
    {
        $socket = $this->createSocket(new Connection([
            '* CAPABILITY IMAP4rev1',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
        ]), 0);
        $socket->login();
        $socket->logout();

        $socket->setConnection(new Connection([
            Connection::READ_TIMEOUT,
        ]));
        $socket->nextConnection = $connection;
        $socket->login();
    }

    private function assertReadTimeout(callable $command)
    {
        try {
            $command();
            $this->fail('The command must give up after read_timeout.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(Horde_Imap_Client_Exception::SERVER_READTIMEOUT, $e->getCode());
        }
    }

    private function createSocket(Connection $connection, $readTimeout)
    {
        $socket = new Socket([
            'password' => self::CRAM_PASSWORD,
            'username' => self::CRAM_USERNAME,
        ]);
        // The constructor drops a 'read_timeout' of 0.
        $socket->setParam('read_timeout', $readTimeout);
        $socket->setConnection($connection);
        return $socket;
    }

    private function digestMd5Connection(array $responses): Connection
    {
        $connection = new Connection($responses);
        $connection->digestMd5 = [
            'username' => self::CRAM_USERNAME,
            'password' => self::CRAM_PASSWORD,
            'hostname' => 'localhost',
            'service' => 'imap',
            'nonce' => 'nonce',
        ];

        return $connection;
    }
}
