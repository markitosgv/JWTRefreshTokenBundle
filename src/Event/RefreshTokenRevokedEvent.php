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

final class RefreshTokenRevokedEvent extends Event
{
    public const string REASON_SINGLE_USE = 'single_use';
    public const string REASON_CLI = 'cli';

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $reason,
        private readonly ?RefreshTokenInterface $refreshToken = null,
        private readonly ?string $family = null,
        private readonly ?string $username = null,
        private readonly int $revokedCount = 1,
    ) {
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getRefreshToken(): ?RefreshTokenInterface
    {
        return $this->refreshToken;
    }

    public function getFamily(): ?string
    {
        return $this->family;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function getRevokedCount(): int
    {
        return $this->revokedCount;
    }
}
