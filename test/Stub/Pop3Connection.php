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

use Closure;
use Horde_Imap_Client_Socket_Connection_Pop3;
use LogicException;

/**
 * POP3 connection that answers with scripted responses, without a server.
 */
class Pop3Connection extends Horde_Imap_Client_Socket_Connection_Pop3
{
    /** @var string[]  Lines written by the client, without line endings. */
    public $written = [];

    /** @var array */
    private $responses;

    /**
     * @param array $responses  Lines sent by the server. A closure gets the
     *                          lines written so far and returns such a line.
     */
    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function write($data, $debug = true)
    {
        $this->written[] = $data;
    }

    public function read($size = null)
    {
        if (!$this->responses) {
            throw new LogicException('No scripted server response left.');
        }

        $response = array_shift($this->responses);
        if ($response instanceof Closure) {
            $response = $response($this->written);
        }
        return $response . "\r\n";
    }
}
