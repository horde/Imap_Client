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
use Horde_Imap_Client_Socket_Connection_Pop3;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the connection to a POP3 server.
 */
#[CoversNothing]
class SocketPop3Test extends TestCase
{
    #[DataProvider('lineBreakProvider')]
    public function testWriteRejectsLineBreaks(string $command): void
    {
        $stream = fopen('php://memory', 'w+');
        $connection = new class ($stream) extends Horde_Imap_Client_Socket_Connection_Pop3 {
            public function __construct($stream)
            {
                $this->_stream = $stream;
            }
        };

        try {
            $connection->write($command, false);
            $this->fail('write() must reject the command.');
        } catch (Horde_Imap_Client_Exception $e) {
            $this->assertSame('', stream_get_contents($stream, -1, 0));
        }
    }

    public static function lineBreakProvider(): array
    {
        return [
            ["USER user\r\nNOOP"],
            ["USER user\nNOOP"],
            ["USER user\rNOOP"],
            ["USER user\0"],
        ];
    }
}
