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
use Horde_Imap_Client;
use Horde_Imap_Client_Exception_ServerResponse;
use Horde_Imap_Client_Ids;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the server's answers to a STORE command.
 */
#[CoversNothing]
class SocketStoreTest extends TestCase
{
    #[DataProvider('rejectedStoreProvider')]
    public function testRejectedStoreThrows(string $response): void
    {
        $socket = $this->createSocket(new Connection([
            ...$this->selectResponses(),
            '4 ' . $response,
        ]));

        $this->expectException(Horde_Imap_Client_Exception_ServerResponse::class);
        $socket->store('INBOX', [
            'add' => [Horde_Imap_Client::FLAG_SEEN],
            'ids' => new Horde_Imap_Client_Ids([42]),
        ]);
    }

    public static function rejectedStoreProvider(): array
    {
        return [
            ['NO [NOPERM] Permission denied.'],
            ['BAD Invalid flag.'],
        ];
    }

    /**
     * RFC 2180 [4.2]: the NO can mean that some of the messages were expunged.
     * The server reports them in its answer to the NOOP.
     */
    public function testRejectedSequenceStoreSendsNoop(): void
    {
        $connection = new Connection([
            ...$this->selectResponses(),
            '4 NO Some of the messages no longer exist.',
            '5 OK NOOP completed.',
        ]);
        $socket = $this->createSocket($connection);

        try {
            $socket->store('INBOX', [
                'add' => [Horde_Imap_Client::FLAG_SEEN],
                'ids' => new Horde_Imap_Client_Ids([1, 2], true),
                'sequence' => true,
            ]);
            $this->fail('store() must report the rejection.');
        } catch (Horde_Imap_Client_Exception_ServerResponse $e) {
            $this->assertSame(
                ['4 STORE 1:2 +FLAGS (\\seen)', '5 NOOP'],
                array_slice($connection->written, -2)
            );
        }
    }

    /**
     * Without UIDPLUS, EXPUNGE deletes every message that is marked as deleted.
     * The client removes that flag from the other messages (here: 7) before that.
     */
    #[DataProvider('rejectedExpungeStoreProvider')]
    public function testExpungeStopsIfStoreIsRejected(array $responses, string $lastCommand): void
    {
        $connection = new Connection([
            ...$this->selectResponses(),
            '* SEARCH 7',
            '4 OK SEARCH completed.',
            ...$responses,
        ]);
        $socket = $this->createSocket($connection);

        try {
            $socket->expunge('INBOX', [
                'delete' => true,
                'ids' => new Horde_Imap_Client_Ids([3]),
            ]);
            $this->fail('expunge() must report the rejection.');
        } catch (Horde_Imap_Client_Exception_ServerResponse $e) {
            $this->assertSame($lastCommand, end($connection->written));
        }
    }

    public static function rejectedExpungeStoreProvider(): array
    {
        return [
            'flag requested message' => [
                ['5 NO [NOPERM] Permission denied.'],
                '5 UID STORE 3 +FLAGS (\\deleted)',
            ],
            'unflag other message' => [
                ['5 OK STORE completed.', '6 NO [NOPERM] Permission denied.'],
                '6 UID STORE 7 -FLAGS (\\deleted)',
            ],
        ];
    }

    private function selectResponses(): array
    {
        return [
            '* CAPABILITY IMAP4rev1',
            '1 OK CAPABILITY completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
            '* 2 EXISTS',
            '3 OK [READ-WRITE] SELECT completed.',
        ];
    }

    private function createSocket(Connection $connection): Socket
    {
        $socket = new Socket([
            // Without a debug log, the client sends STORE with .SILENT.
            'debug' => 'php://memory',
            'password' => 'password',
            'username' => 'user',
        ]);
        $socket->setConnection($connection);
        return $socket;
    }
}
