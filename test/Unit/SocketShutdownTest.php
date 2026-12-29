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
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use WeakReference;

/**
 * Tests that clients are freed once they are no longer used, and that each
 * client logs out when it is freed or at the end of the process.
 */
#[CoversNothing]
class SocketShutdownTest extends TestCase
{
    public function testDroppedClientLogsOutWhenFreed(): void
    {
        $connection = $this->createLoginConnection();
        $socket = $this->createSocket($connection);
        $socket->login();
        $ref = WeakReference::create($socket);

        unset($socket);
        // A client is part of a reference cycle.
        gc_collect_cycles();

        $this->assertNull($ref->get());
        $this->assertSame(
            ['1 CAPABILITY', '2 LOGIN user pass', '3 LOGOUT'],
            $connection->written
        );
    }

    public function testExceptionFromLogoutOfDroppedClientDoesNotEscape(): void
    {
        $connection = new Connection([
            '* CAPABILITY IMAP4rev1',
            '1 OK Capability completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
        ], true);
        $socket = $this->createSocket($connection);
        $socket->login();

        unset($socket);
        gc_collect_cycles();

        $this->assertSame(
            ['1 CAPABILITY', '2 LOGIN user pass', '3 LOGOUT'],
            $connection->written
        );
    }

    public function testFailedCloneDoesNotLogOutTheClient(): void
    {
        $connection = $this->createLoginConnection();
        $socket = $this->createSocket($connection);
        $socket->login();

        try {
            clone $socket;
            $this->fail('The client was cloned.');
        } catch (LogicException $e) {
        }

        $this->assertSame(['1 CAPABILITY', '2 LOGIN user pass'], $connection->written);
    }

    public function testClientInUseLogsOutAfterFatalError(): void
    {
        $result = $this->runShutdownScript('fatal');

        $this->assertSame("1 LOGOUT\n", $result['output'], $result['errors']);
        $this->assertSame(255, $result['status']);
        $this->assertStringContainsString('Cannot redeclare', $result['errors']);
    }

    /**
     * The client logs out at the end of the process, before the later
     * shutdown function, and again once it is freed after logging in again
     * in that function.
     */
    public function testClientUsedByLaterShutdownFunctionLogsOutAgain(): void
    {
        $result = $this->runShutdownScript('reuse');

        $this->assertSame("1 LOGOUT\nshutdown function\n2 LOGOUT\n", $result['output']);
        $this->assertSame('', $result['errors']);
        $this->assertSame(0, $result['status']);
    }

    private function createLoginConnection()
    {
        return new Connection([
            '* CAPABILITY IMAP4rev1',
            '1 OK Capability completed.',
            '2 OK [CAPABILITY IMAP4rev1] Logged in.',
            '* BYE Logging out',
            '3 OK Logout completed.',
        ], true);
    }

    private function createSocket(Connection $connection)
    {
        $socket = new Socket([
            'password' => 'pass',
            'username' => 'user',
        ]);
        $socket->setConnection($connection);

        return $socket;
    }

    /**
     * @return array  The script's standard output ('output'), error output
     *                ('errors') and exit status ('status').
     */
    private function runShutdownScript($mode)
    {
        if (PHP_SAPI !== 'cli') {
            $this->markTestSkipped('Runs a script with the PHP CLI.');
        }

        /* Files, so that the script can't block on a full pipe. */
        $output = tmpfile();
        $errors = tmpfile();
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../fixtures/shutdown_logout.php', $mode],
            [1 => $output, 2 => $errors],
            $pipes
        );
        $this->assertIsResource($process);
        $status = proc_close($process);
        rewind($output);
        rewind($errors);

        return [
            'output' => stream_get_contents($output),
            'errors' => stream_get_contents($errors),
            'status' => $status,
        ];
    }
}
