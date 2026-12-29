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

/* IMAP server for two connections. The arguments are the command at which it
 * closes the first connection, and the status in both greetings. Refuses each
 * LANGUAGE. Prints its address. */

$greeting = $argv[2];
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false) . "\n";

foreach ([$argv[1], null] as $lastCommand) {
    $client = stream_socket_accept($server, 10);
    fwrite($client, "* $greeting [CAPABILITY IMAP4rev1 LANGUAGE] Ready.\r\n");
    while (($line = fgets($client)) !== false) {
        [$tag, $command] = explode(' ', trim($line));
        if ($command === $lastCommand) {
            break;
        }
        if ($command === 'CAPABILITY') {
            fwrite($client, "* CAPABILITY IMAP4rev1 IDLE LANGUAGE\r\n");
        }
        fwrite($client, $tag . ($command === 'LANGUAGE' ? ' NO' : ' OK') . " Completed.\r\n");
    }
    fclose($client);
}
