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

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Unit\DataCollector;

use Gesdinet\JWTRefreshTokenBundle\DataCollector\RefreshTokenDataCollector;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenCreatedEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenNotFoundEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenReuseDetectedEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\Security\ReuseDetection\SpentRefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\Entity\RefreshToken;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class RefreshTokenDataCollectorTest extends TestCase
{
    public function test_collects_configuration_and_lifecycle_events(): void
    {
        $config = [
            'ttl' => 2592000,
            'single_use' => true,
            'hash_tokens' => true,
            'reuse_detection' => true,
            'rate_limiter' => false,
            'block_previous_jwt' => false,
            'block_jwts_on_revocation' => false,
            'cookie' => false,
        ];

        $collector = new RefreshTokenDataCollector('doctrine', $config);

        $this->assertSame('gesdinet_jwt_refresh_token', $collector->getName());
        $this->assertSame('doctrine', $collector->getBackend());
        $this->assertSame($config, $collector->getConfig());
        $this->assertArrayHasKey('gesdinet.refresh_token', RefreshTokenDataCollector::getSubscribedEvents());

        $token = new RefreshToken();
        $token->setUsername('someone');
        $token->setFamily('fam-1');

        $collector->onRefresh(new RefreshEvent(
            $token,
            $this->createStub(TokenInterface::class),
            'api',
            Request::create('/api/token/refresh', 'POST'),
        ));
        $collector->onCreated(new RefreshTokenCreatedEvent($token, 'api'));
        $collector->onRevoked(new RefreshTokenRevokedEvent(RefreshTokenRevokedEvent::REASON_SINGLE_USE, $token, 'fam-1', 'someone'));
        $collector->onNotFound(new RefreshTokenNotFoundEvent(
            new AuthenticationException('missing'),
            new Response(),
        ));
        $collector->onReuseDetected(new RefreshTokenReuseDetectedEvent(
            new SpentRefreshToken('someone', 'fam-1'),
            2,
            Request::create('/api/token/refresh', 'POST'),
        ));

        $collector->collect(Request::create('/'), new Response());

        $this->assertSame(5, $collector->getEventCount());
        $events = $collector->getEvents();
        $this->assertSame('refreshed', $events[0]['type']);
        $this->assertSame('someone', $events[0]['username']);
        $this->assertSame('fam-1', $events[0]['family']);
        $this->assertSame('api', $events[0]['firewall']);
        $this->assertSame('created', $events[1]['type']);
        $this->assertSame('revoked', $events[2]['type']);
        $this->assertSame(RefreshTokenRevokedEvent::REASON_SINGLE_USE, $events[2]['reason']);
        $this->assertSame('not_found', $events[3]['type']);
        $this->assertSame('reuse_detected', $events[4]['type']);

        $collector->reset();
        $this->assertSame(0, $collector->getEventCount());
        $this->assertSame([], $collector->getEvents());
    }
}
