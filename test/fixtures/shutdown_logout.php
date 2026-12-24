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

/* Prints each line that the client writes to the server, up to the end of
 * the process. The argument selects the scenario. */

use Horde\Imap\Client\Test\Stub\Connection;
use Horde\Imap\Client\Test\Stub\Socket;

require __DIR__ . '/../../vendor/autoload.php';

/* Each login uses a new connection, which answers the LOGOUT. */
$socket = new class (['username' => 'user']) extends Socket {
    protected function _login()
    {
        $this->setConnection(new class ([
            '* BYE Logging out',
            ($this->_tag + 1) . ' OK Logout completed.',
        ], true) extends Connection {
            public function write($data, $eol = false)
            {
                parent::write($data, $eol);
                if ($eol) {
                    echo end($this->written), "\n";
                }
            }
        });
        return true;
    }
};
$socket->login();

switch ($argv[1]) {
    case 'fatal':
        eval('function horde_imap_client_fatal() {} function horde_imap_client_fatal() {}');
        break;

    case 'reuse':
        register_shutdown_function(function () use ($socket) {
            echo "shutdown function\n";
            $socket->login();
        });
        break;

    default:
        throw new InvalidArgumentException('Unknown scenario: ' . $argv[1]);
}
