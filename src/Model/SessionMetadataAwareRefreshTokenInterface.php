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

namespace Gesdinet\JWTRefreshTokenBundle\Model;

/**
 * Optional metadata carried on a refresh token for "active devices" UIs.
 *
 * Client-supplied fields such as the User-Agent and IP address are informational only and can be
 * spoofed or change across browser updates.
 *
 * @psalm-mutable
 */
interface SessionMetadataAwareRefreshTokenInterface extends RefreshTokenInterface
{
    /**
     * @psalm-mutation-free
     */
    public function getLastUsedAt(): ?\DateTimeInterface;

    /**
     * @psalm-external-mutation-free
     */
    public function setLastUsedAt(?\DateTimeInterface $lastUsedAt): static;

    /**
     * @psalm-mutation-free
     */
    public function getIpAddress(): ?string;

    /**
     * @psalm-external-mutation-free
     */
    public function setIpAddress(?string $ipAddress): static;

    /**
     * @psalm-mutation-free
     */
    public function getUserAgent(): ?string;

    /**
     * @psalm-external-mutation-free
     */
    public function setUserAgent(?string $userAgent): static;
}
