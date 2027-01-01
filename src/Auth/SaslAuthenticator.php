<?php

declare(strict_types=1);

/**
 * Copyright 2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @copyright 2026 Horde LLC
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Imap\Client\Auth;

use Horde\Imap\Client\ConnectionConfig;
use Horde\Imap\Client\Event\AuthenticationFailed;
use Horde\Imap\Client\Event\AuthenticationSucceeded;
use Horde\Imap\Client\Exception\AuthenticationException;
use Horde\Sasl\ChannelBinding\ChannelBindingProvider;
use Horde\Sasl\ClientMechanism;
use Horde\Sasl\Credentials\Credentials;
use Horde\Sasl\Data\AdditionalData;
use Horde\Sasl\Data\Challenge;
use Horde\Sasl\Exception\AuthenticationFailedException;
use Horde\Sasl\Exception\DowngradeDetectedException;
use Horde\Sasl\Exception\MechanismException;
use Horde\Sasl\Exception\PolicyViolationException;
use Horde\Sasl\Exception\UnsupportedMechanismException;
use Horde\Sasl\MechanismName;
use Horde\Sasl\Negotiation\ClientMechanismFactory;
use Horde\Sasl\Negotiation\DefaultClientMechanismFactory;
use Horde\Sasl\Negotiation\Negotiator;
use Horde\Sasl\Negotiation\SaslPolicy;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Drives an IMAP `AUTHENTICATE` exchange over horde/Sasl.
 *
 * Maps `Horde\Sasl\ClientMechanism` onto IMAP's continuation protocol via the {@see AuthenticationChannel} interface.
 *
 * @author    Ralf Lang <ralf.lang@ralf-lang.de>
 * @copyright 2027 The Horde Project
 * @license   http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
final class SaslAuthenticator
{
    private const DRAFT_MECHANISM_VALUES = [
        'SCRAM-SHA-512',
        'SCRAM-SHA-512-PLUS',
        'SCRAM-SHA-224',
        'SCRAM-SHA-224-PLUS',
        'SCRAM-SHA-384',
        'SCRAM-SHA-384-PLUS',
        'SCRAM-SHA3-512',
        'SCRAM-SHA3-512-PLUS',
    ];

    private ?Credentials $credentials;

    private readonly ClientMechanismFactory $factory;

    private readonly bool $supportsDraftMechanismOptIn;

    public function __construct(
        private readonly ConnectionConfig $config,
        ?Credentials $credentials = null,
        private readonly ?ChannelBindingProvider $binding = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        ?ClientMechanismFactory $factory = null,
        private readonly Negotiator $negotiator = new Negotiator(),
    ) {
        $this->credentials = $credentials;
        if ($factory === null) {
            [$defaultFactory, $supportsDraftMechanismOptIn] = self::defaultFactory(
                $binding,
                $config->includeDraftSaslMechanisms,
            );
            $this->factory = $defaultFactory;
            $this->supportsDraftMechanismOptIn = $supportsDraftMechanismOptIn;
        } else {
            $this->factory = $factory;
            $this->supportsDraftMechanismOptIn = true;
        }
    }

    /**
     * Run one full `AUTHENTICATE` exchange to completion.
     *
     * @param list<string>  $offeredMechanisms The mechanism names the server
     *                                        advertised (e.g. from
     *                                        `Capability::getParams('AUTH')`).
     * @param bool          $tlsActive         Whether the transport currently
     *                                        has an active TLS session.
     * @param Credentials|null $credentials    Supply (or replace) the
     *                                        credential for this call. For
     *                                        STARTTLS-deferred auth or a
     *                                        refreshed token. Falls back to
     *                                        the credential supplied at
     *                                        construction if omitted.
     *
     * @throws AuthenticationException If no mechanism can be negotiated, the
     *                                the server rejects the exchange, or the
     *                                exchange is otherwise malformed.
     */
    public function authenticate(
        AuthenticationChannel $channel,
        array $offeredMechanisms,
        bool $tlsActive,
        ?Credentials $credentials = null,
    ): void {
        if ($this->config->includeDraftSaslMechanisms && !$this->supportsDraftMechanismOptIn) {
            throw new AuthenticationException(
                'The installed horde/sasl version does not support draft mechanism opt-in.',
            );
        }

        if ($credentials !== null) {
            $this->credentials = $credentials;
        }

        if ($this->credentials === null) {
            throw new AuthenticationException(
                'No credentials supplied: Pass them to the constructor or to authenticate().'
            );
        }

        $policy = $this->config->saslPolicy ?? SaslPolicy::secureDefaults();

        [$mechanismName, $mechanism] = $this->negotiate($offeredMechanisms, $this->credentials, $policy, $tlsActive);

        $initial = $mechanism->initialResponse();
        $channel->sendAuthenticate(
            $mechanismName->value,
            $initial->hasData() ? $initial->octets() : null,
        );

        $this->runExchange($channel, $mechanism, $mechanismName);
    }

    /**
     * @return array{0: MechanismName, 1: ClientMechanism}
     */
    private function negotiate(
        array $offeredMechanisms,
        Credentials $credentials,
        SaslPolicy $policy,
        bool $tlsActive,
    ): array {
        if (!$this->supportsDraftMechanismOptIn) {
            $offeredMechanisms = array_values(array_filter(
                $offeredMechanisms,
                static fn(string $name): bool => !in_array(
                    strtoupper($name),
                    self::DRAFT_MECHANISM_VALUES,
                    true,
                ),
            ));
        }

        try {
            $mechanismName = $this->negotiator->select(
                $offeredMechanisms,
                $this->factory,
                $credentials,
                $policy,
                $tlsActive,
                // Downgrade-attack (TOFU pinning) detection deferred. No
                // persistence point exists yet.
                null,
            );

            $binding = $mechanismName->usesChannelBinding() ? $this->binding : null;
            $mechanism = $this->factory->create($mechanismName, $credentials, $binding);
        } catch (UnsupportedMechanismException|PolicyViolationException|DowngradeDetectedException $e) {
            $this->dispatch(new AuthenticationFailed($e->getMessage()));

            throw new AuthenticationException($e->getMessage(), 0, $e);
        }

        return [$mechanismName, $mechanism];
    }

    private function runExchange(
        AuthenticationChannel $channel,
        ClientMechanism $mechanism,
        MechanismName $mechanismName,
    ): void {
        $awaitingAdditionalData = false;

        try {
            while (true) {
                $event = $channel->nextEvent();

                if ($event->isOutcome()) {
                    if ($event->isSuccess() && $awaitingAdditionalData) {
                        // The server skipped the additional-data round
                        // (RFC 5802's server-final message) and jumped
                        // straight to OK. The server signature was never
                        // verified and must be treated as untrusted (potential MITM).
                        throw new AuthenticationFailedException(
                            'Server reported success without sending the expected additional-data'
                                . ' round. Its proof could not be verified.'
                        );
                    }

                    $this->concludeExchange($event, $mechanismName);

                    return;
                }

                if ($awaitingAdditionalData) {
                    $mechanism->consumeAdditionalData(AdditionalData::bytes($event->payload()));
                    $channel->sendResponse('');
                    $awaitingAdditionalData = false;

                    continue;
                }

                // Every mechanism's own step() rejects an unexpected
                // continuation with a specific exception.
                // - MechanismException for PLAIN/LOGIN/EXTERNAL/ANONYMOUS
                // - AuthenticationFailedException for OAUTHBEARER/XOAUTH2 (RFC 7628 §3.1's
                // failure challenge).
                $response = $mechanism->step(Challenge::bytes($event->payload()));
                $channel->sendResponse($response->hasData() ? $response->octets() : '');

                if (self::expectsAdditionalData($mechanismName)) {
                    // SCRAM's client mechanism sends exactly one step()
                    // response (the client-final message) and only
                    // reaches isComplete() after consumeAdditionalData()
                    // verifies the server signature. So the next
                    // continuation is always routed there unconditionally.
                    $awaitingAdditionalData = true;
                }
            }
        } catch (MechanismException|AuthenticationFailedException $e) {
            $channel->cancel();
            $this->dispatch(new AuthenticationFailed($e->getMessage()));

            throw new AuthenticationException($e->getMessage(), 0, $e);
        }
    }

    private function concludeExchange(ChannelEvent $event, MechanismName $mechanismName): void
    {
        if (!$event->isSuccess()) {
            $this->dispatch(new AuthenticationFailed($event->text()));

            throw new AuthenticationException(
                $event->text() !== '' ? $event->text() : 'Authentication failed.'
            );
        }

        $this->dispatch(new AuthenticationSucceeded($mechanismName->value));
    }

    private function dispatch(object $event): void
    {
        $this->dispatcher?->dispatch($event);
    }

    private static function expectsAdditionalData(MechanismName $mechanismName): bool
    {
        return str_starts_with($mechanismName->value, 'SCRAM-');
    }

    /**
     * @return array{ClientMechanismFactory, bool}
     */
    private static function defaultFactory(
        ?ChannelBindingProvider $binding,
        bool $includeDraftMechanisms,
    ): array {
        $constructor = (new \ReflectionClass(DefaultClientMechanismFactory::class))->getConstructor();
        $parameters = $constructor?->getParameters() ?? [];
        $hasDraftOption = false;
        foreach ($parameters as $parameter) {
            if ($parameter->getName() === 'includeDraftMechanisms') {
                $hasDraftOption = true;
                break;
            }
        }

        if ($hasDraftOption) {
            return [
                new DefaultClientMechanismFactory($binding, $includeDraftMechanisms),
                true,
            ];
        }

        if ($parameters !== []) {
            return [new DefaultClientMechanismFactory($binding), false];
        }

        return [new DefaultClientMechanismFactory(), false];
    }
}
