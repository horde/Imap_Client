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

    /** Script entry that answers DIGEST-MD5 with a matching rspauth. */
    public const DIGEST_MD5_RSPAUTH = 'digest-md5-rspauth';

    /** @var string[]  Lines written by the client, without line endings. */
    public $written = [];

    /**
     * Credentials used to compute DIGEST_MD5_RSPAUTH.
     *
     * @var array{username: string, password: string, hostname: string, service: string, nonce: string}
     */
    public $digestMd5 = [
        'username' => '',
        'password' => '',
        'hostname' => 'localhost',
        'service' => 'imap',
        'nonce' => '',
    ];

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
        if ($response === self::DIGEST_MD5_RSPAUTH) {
            $response = '+ ' . base64_encode('rspauth=' . $this->digestMd5RspAuth());
        }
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

    /**
     * RFC 2831 rspauth for the DIGEST-MD5 response the client just wrote.
     */
    private function digestMd5RspAuth(): string
    {
        if (!$this->written) {
            throw new LogicException('No DIGEST-MD5 client response written.');
        }

        $raw = base64_decode(end($this->written), true);
        if ($raw === false) {
            throw new LogicException('DIGEST-MD5 client response is not base64.');
        }

        $tokens = [];
        preg_match_all('/([a-z-]+)=("[^"]+"|[^,]+)/i', $raw, $matches, PREG_SET_ORDER);
        foreach ($matches as $val) {
            $tokens[strtolower($val[1])] = trim($val[2], '"');
        }

        if (empty($tokens['cnonce'])) {
            throw new LogicException('DIGEST-MD5 client response is missing cnonce.');
        }

        $username = $this->digestMd5['username'];
        $password = $this->digestMd5['password'];
        $realm = $tokens['realm'] ?? '';
        $nonce = $this->digestMd5['nonce'];
        $cnonce = $tokens['cnonce'];
        $digestUri = $this->digestMd5['service'] . '/' . $this->digestMd5['hostname'];

        $a1 = sprintf(
            '%s:%s:%s',
            pack('H32', hash('md5', sprintf('%s:%s:%s', $username, $realm, $password))),
            $nonce,
            $cnonce
        );

        return hash(
            'md5',
            sprintf(
                '%s:%s:00000001:%s:auth:%s',
                hash('md5', $a1),
                $nonce,
                $cnonce,
                hash('md5', ':' . $digestUri)
            )
        );
    }
}
