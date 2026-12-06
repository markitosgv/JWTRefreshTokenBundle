<?php

declare(strict_types=1);

/*
 * This file is part of the GesdinetJWTRefreshTokenBundle package.
 *
 * (c) Gesdinet <http://www.gesdinet.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Gesdinet\JWTRefreshTokenBundle\DataCollector;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenCreatedEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenNotFoundEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenReuseDetectedEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyAwareRefreshTokenInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;

/**
 * @phpstan-type CollectorEvent array{type: string, username: ?string, family: ?string, firewall: ?string, reason: ?string}
 * @phpstan-type CollectorConfig array{ttl: int, single_use: bool, hash_tokens: bool, reuse_detection: bool, rate_limiter: bool, block_previous_jwt: bool, block_jwts_on_revocation: bool, cookie: bool}
 */
final class RefreshTokenDataCollector extends DataCollector implements EventSubscriberInterface
{
    /**
     * @param CollectorConfig $config
     *
     * @psalm-mutation-free
     */
    public function __construct(
        string $backend,
        array $config,
    ) {
        $this->data = [
            'backend' => $backend,
            'config' => $config,
            'events' => [],
        ];
    }

    /**
     * @return array<string, string>
     *
     * @psalm-pure
     */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            'gesdinet.refresh_token' => 'onRefresh',
            RefreshTokenCreatedEvent::class => 'onCreated',
            RefreshTokenRevokedEvent::class => 'onRevoked',
            'gesdinet.refresh_token_not_found' => 'onNotFound',
            RefreshTokenReuseDetectedEvent::class => 'onReuseDetected',
        ];
    }

    public function onRefresh(RefreshEvent $event): void
    {
        $refreshToken = $event->getRefreshToken();
        $this->recordEvent(
            'refreshed',
            $refreshToken->getUsername(),
            $refreshToken instanceof FamilyAwareRefreshTokenInterface ? $refreshToken->getFamily() : null,
            $event->getFirewallName(),
            null,
        );
    }

    public function onCreated(RefreshTokenCreatedEvent $event): void
    {
        $refreshToken = $event->getRefreshToken();
        $this->recordEvent(
            'created',
            $refreshToken->getUsername(),
            $refreshToken instanceof FamilyAwareRefreshTokenInterface ? $refreshToken->getFamily() : null,
            $event->getFirewallName(),
            null,
        );
    }

    public function onRevoked(RefreshTokenRevokedEvent $event): void
    {
        $this->recordEvent(
            'revoked',
            $event->getUsername(),
            $event->getFamily(),
            null,
            $event->getReason(),
        );
    }

    public function onNotFound(RefreshTokenNotFoundEvent $event): void
    {
        $this->recordEvent('not_found', null, null, null, null);
    }

    public function onReuseDetected(RefreshTokenReuseDetectedEvent $event): void
    {
        $spentToken = $event->getSpentToken();
        $this->recordEvent(
            'reuse_detected',
            $spentToken->username,
            $spentToken->family,
            null,
            null,
        );
    }

    /**
     * @psalm-mutation-free
     */
    #[\Override]
    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        // Events and configuration are already captured via event listeners and constructor injection.
    }

    /**
     * @psalm-pure
     */
    #[\Override]
    public function getName(): string
    {
        return 'gesdinet_jwt_refresh_token';
    }

    #[\Override]
    public function reset(): void
    {
        $this->data['events'] = [];
    }

    public function getBackend(): string
    {
        /** @var string $backend */
        $backend = $this->data['backend'] ?? 'unknown';

        return $backend;
    }

    /**
     * @return CollectorConfig
     */
    public function getConfig(): array
    {
        /** @var CollectorConfig $config */
        $config = $this->data['config'] ?? [];

        return $config;
    }

    /**
     * @return list<CollectorEvent>
     */
    public function getEvents(): array
    {
        /** @var list<CollectorEvent> $events */
        $events = $this->data['events'] ?? [];

        return $events;
    }

    public function getEventCount(): int
    {
        return count($this->getEvents());
    }

    private function recordEvent(
        string $type,
        ?string $username,
        ?string $family,
        ?string $firewall,
        ?string $reason,
    ): void {
        /** @var list<CollectorEvent> $events */
        $events = $this->data['events'] ?? [];
        $events[] = [
            'type' => $type,
            'username' => $username,
            'family' => $family,
            'firewall' => $firewall,
            'reason' => $reason,
        ];
        $this->data['events'] = $events;
    }
}
