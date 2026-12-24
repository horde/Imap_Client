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

use Horde_Imap_Client_Base_Debug;

/**
 * Makes a connection use the given stream.
 */
trait StreamConnection
{
    public function __construct($stream)
    {
        $this->_stream = $stream;
        $this->_params = [
            'debug' => new Horde_Imap_Client_Base_Debug(fopen('php://memory', 'w')),
        ];
    }
}
