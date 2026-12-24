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

use ErrorException;
use Horde\Imap\Client\Test\Stub\Socket;
use Horde\Imap\Client\Test\Stub\StreamConnection;
use Horde_Imap_Client_Exception;
use Horde_Imap_Client_Socket_Connection_Pop3;
use Horde_Imap_Client_Socket_Connection_Socket;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Tests that stream I/O failures become Horde_Imap_Client_Exception even when
 * an error handler throws on PHP warnings and notices, as Laravel's does.
 */
#[CoversNothing]
class SocketConnectionErrorHandlerTest extends TestCase
{
    private string $file;

    private int $errorReporting;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'horde_imap');

        // PHPUnit lowers the level during tests, which would hide warnings.
        $this->errorReporting = error_reporting(E_ALL);
        set_error_handler(function ($level, $message, $file = '', $line = 0) {
            if (error_reporting() & $level & ~(E_DEPRECATED | E_USER_DEPRECATED)) {
                throw new ErrorException($message, 0, $level, $file, $line);
            }

            return false;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        error_reporting($this->errorReporting);
        unlink($this->file);
    }

    public function testImapWriteErrorThrowsWriteError(): void
    {
        $this->expectClientException(Horde_Imap_Client_Exception::SERVER_WRITEERROR);
        $this->createImapConnection('r')->write('1 NOOP', true);
    }

    public function testImapLiteralWriteErrorThrowsWriteError(): void
    {
        $literal = fopen('php://memory', 'w+');
        fwrite($literal, 'literal data');

        $this->expectClientException(Horde_Imap_Client_Exception::SERVER_WRITEERROR);
        $this->createImapConnection('r')->writeLiteral($literal, 12);
    }

    public function testImapReadErrorThrowsReadTimeout(): void
    {
        $this->expectClientException(Horde_Imap_Client_Exception::SERVER_READTIMEOUT);
        $this->createImapConnection('w')->read();
    }

    public function testPop3WriteErrorThrowsWriteError(): void
    {
        $this->expectClientException(Horde_Imap_Client_Exception::SERVER_WRITEERROR);
        $this->createPop3Connection('r')->write('NOOP');
    }

    public function testPop3ReadErrorThrowsReadError(): void
    {
        $this->expectClientException(Horde_Imap_Client_Exception::SERVER_READERROR);
        $this->createPop3Connection('w')->read();
    }

    /**
     * A write error must drop the connection, so that later commands
     * reconnect and logout() doesn't write to the broken stream again.
     */
    public function testWriteErrorDropsConnection(): void
    {
        $socket = new Socket([
            'password' => 'secret',
            'username' => 'user',
        ]);
        $socket->setConnection($this->createImapConnection('r'));

        try {
            $socket->tryLogin('CRAM-MD5');
            $this->fail('The write error must be reported.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame(Horde_Imap_Client_Exception::SERVER_WRITEERROR, $e->getCode());
        }

        $this->assertFalse($socket->hasConnection());
    }

    private function expectClientException(int $code): void
    {
        $this->expectException(Horde_Imap_Client_Exception::class);
        $this->expectExceptionCode($code);
    }

    /**
     * @param string $mode  'r' makes writes fail, 'w' makes reads fail.
     */
    private function createImapConnection(string $mode): Horde_Imap_Client_Socket_Connection_Socket
    {
        return new class (fopen($this->file, $mode)) extends Horde_Imap_Client_Socket_Connection_Socket {
            use StreamConnection;
        };
    }

    /**
     * @param string $mode  'r' makes writes fail, 'w' makes reads fail.
     */
    private function createPop3Connection(string $mode): Horde_Imap_Client_Socket_Connection_Pop3
    {
        return new class (fopen($this->file, $mode)) extends Horde_Imap_Client_Socket_Connection_Pop3 {
            use StreamConnection;
        };
    }
}
