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

namespace Horde\Imap\Client\Test\Stub;

use Horde_Imap_Client_Exception;
use Horde_Imap_Client_Socket_Connection_Socket;
use Horde_Imap_Client_Tokenize;
use Horde_Imap_Client_Translation;
use LogicException;

/**
 * Connection that answers with scripted responses, without a server.
 */
class Connection extends Horde_Imap_Client_Socket_Connection_Socket
{
    /** Script entry for a read that times out without data. */
    public const READ_TIMEOUT = false;

    /** @var string[]  Lines written by the client, without line endings. */
    public $written = [];

    /** @var array<string|false> */
    private $responses;

    public function __construct(array $responses, $connected = false)
    {
        $this->responses = $responses;
        $this->_connected = $connected;
    }

    public function close()
    {
        $this->_connected = false;
    }

    public function write($data, $eol = false)
    {
        $this->_buffer .= $data;
        if ($eol) {
            $this->written[] = $this->_buffer;
            $this->_buffer = '';
        }
    }

    public function read($size = null)
    {
        if (!$this->responses) {
            throw new LogicException('No scripted server response left.');
        }

        $response = array_shift($this->responses);
        if ($response === self::READ_TIMEOUT) {
            /* A real read timeout takes time; let elapsed-time checks see
             * some. */
            usleep(1000);
            throw new Horde_Imap_Client_Exception(
                Horde_Imap_Client_Translation::r("Error when communicating with the mail server."),
                Horde_Imap_Client_Exception::SERVER_READTIMEOUT
            );
        }

        $token = new Horde_Imap_Client_Tokenize();
        $token->add($response);
        return $token;
    }
}
