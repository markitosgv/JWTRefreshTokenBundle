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

namespace Gesdinet\JWTRefreshTokenBundle\Event;

use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Symfony\Contracts\EventDispatcher\Event;

final class RefreshTokenCreatedEvent extends Event
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly RefreshTokenInterface $refreshToken,
        private readonly ?string $firewallName = null,
    ) {
    }

    public function getRefreshToken(): RefreshTokenInterface
    {
        return $this->refreshToken;
    }

    public function getFirewallName(): ?string
    {
        return $this->firewallName;
    }
}
