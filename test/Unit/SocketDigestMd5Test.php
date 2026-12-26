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
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for DIGEST-MD5 server verification during IMAP login.
 */
#[CoversNothing]
class SocketDigestMd5Test extends TestCase
{
    public const USERNAME = 'tim';
    public const PASSWORD = 'tanstaaftanstaaf';

    public function testDigestMd5LoginSucceedsWhenServerConfirmsRspauth(): void
    {
        $connection = $this->digestMd5Connection([
            '* CAPABILITY IMAP4rev1 AUTH=DIGEST-MD5',
            '1 OK CAPABILITY completed.',
            '+ ' . base64_encode('nonce="nonce",algorithm=md5-sess'),
            Connection::DIGEST_MD5_RSPAUTH,
            '2 OK [CAPABILITY IMAP4rev1 AUTH=DIGEST-MD5] Logged in.',
        ]);
        $socket = $this->createSocket($connection);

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

        $socket = $this->createSocket($connection);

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
        $socket = $this->createSocket($connection);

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

    private function createSocket(Connection $connection)
    {
        $socket = new Socket([
            'password' => self::PASSWORD,
            'username' => self::USERNAME,
        ]);
        $socket->setConnection($connection);
        return $socket;
    }

    private function digestMd5Connection(array $responses): Connection
    {
        $connection = new Connection($responses);
        $connection->digestMd5 = [
            'username' => self::USERNAME,
            'password' => self::PASSWORD,
            'hostname' => 'localhost',
            'service' => 'imap',
            'nonce' => 'nonce',
        ];

        return $connection;
    }
}
