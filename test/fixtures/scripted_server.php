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

/* Mail server that follows a script, given as JSON. It has an object for each
 * connection, with the greeting and then the answer to each expected command.
 * Closes the connection after the last answer or at an unexpected command.
 * Prints its address. */

$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false) . "\n";

foreach (json_decode($argv[1], true) as $answers) {
    $client = stream_socket_accept($server, 10);
    fwrite($client, array_shift($answers) . "\r\n");
    foreach ($answers as $command => $answer) {
        if (!str_contains((string) fgets($client), $command)) {
            break;
        }
        fwrite($client, $answer . "\r\n");
    }
    fclose($client);
}
