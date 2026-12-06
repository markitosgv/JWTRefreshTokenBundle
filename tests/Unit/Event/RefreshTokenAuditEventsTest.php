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

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Unit\Event;

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenCreatedEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use PHPUnit\Framework\TestCase;

final class RefreshTokenAuditEventsTest extends TestCase
{
    public function test_created_event_exposes_token_and_firewall(): void
    {
        $token = $this->createStub(RefreshTokenInterface::class);
        $event = new RefreshTokenCreatedEvent($token, 'api');

        $this->assertSame($token, $event->getRefreshToken());
        $this->assertSame('api', $event->getFirewallName());
    }

    public function test_revoked_event_exposes_details(): void
    {
        $token = $this->createStub(RefreshTokenInterface::class);
        $event = new RefreshTokenRevokedEvent(
            RefreshTokenRevokedEvent::REASON_SINGLE_USE,
            $token,
            'fam-1',
            'someone',
            3,
        );

        $this->assertSame(RefreshTokenRevokedEvent::REASON_SINGLE_USE, $event->getReason());
        $this->assertSame($token, $event->getRefreshToken());
        $this->assertSame('fam-1', $event->getFamily());
        $this->assertSame('someone', $event->getUsername());
        $this->assertSame(3, $event->getRevokedCount());
    }
}
