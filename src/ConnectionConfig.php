<?php

declare(strict_types=1);

/**
 * Copyright 2008-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @copyright 2008-2026 The Horde Project
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Imap\Client;

use Horde\Idna\Idna;
use Horde\Idna\RootDotPolicy;
use Horde\Sasl\Negotiation\SaslPolicy;

/**
 * Immutable connection configuration DTO.
 *
 * Replaces the associative array previously passed to
 * Horde_Imap_Client_Base::__construct().  All values are stored.
 * The TCP connection is deferred until the first real protocol call.
 *
 * When $port is null the implementation picks the conventional default
 * (993 for SSL, 143 for plain/TLS IMAP or 995/110 for POP3).
 *
 * Credentials are intentionally split from configuration DTO.
 * @see Horde\Sasl\Credentials.
 *
 * $saslPolicy configures which SASL mechanisms are acceptable for this
 * connection. Defaults to SaslPolicy::secureDefaults()
 * Legacy servers may require SaslPolicy::legacyCompatible() or a custom
 * policy. The caller opts in explicitly.
 *
 * @author    Michael Slusarz <slusarz@horde.org>
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @copyright 2008-2026 The Horde Project
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
final class ConnectionConfig
{
    public function __construct(
        public readonly string $hostspec = 'localhost',
        public readonly ?int $port = null,
        public readonly SecureMode $secure = SecureMode::None,
        public readonly int $timeout = 30,
        public readonly int $readTimeout = 120,
        public readonly ?array $context = null,
        public readonly array $capabilityIgnore = [],
        public readonly ?array $id = null,
        public readonly array $lang = [],
        public readonly ?SaslPolicy $saslPolicy = null,
        public readonly bool $includeDraftSaslMechanisms = false,
    ) {}

    /**
     * Return the ASCII hostname used by the socket transport.
     *
     * ASCII hostnames and IP literals are passed through unchanged. Unicode
     * DNS names are validated and converted to their A-label form.
     *
     * @throws Exception\ConnectionException If IDNA validation or conversion
     *                                        fails.
     */
    public function socketHost(): string
    {
        if (preg_match('/[^\x00-\x7F]/', $this->hostspec) !== 1) {
            return $this->hostspec;
        }

        $idna = Idna::create();
        if (!method_exists($idna, 'normalizeForDns')) {
            throw new Exception\ConnectionException(
                'The installed horde/idna version does not support strict DNS normalization.',
            );
        }

        $result = $idna->normalizeForDns(
            $this->hostspec,
            RootDotPolicy::Accept,
        );
        $ascii = $result->ascii();

        if (!$result->isValid() || $ascii === null) {
            $diagnostic = $result->diagnostics()[0] ?? null;
            $reason = $diagnostic?->message ?? 'IDNA validation is unavailable.';

            throw new Exception\ConnectionException(
                'Invalid internationalized server hostname: ' . $reason,
            );
        }

        return $ascii;
    }
}
