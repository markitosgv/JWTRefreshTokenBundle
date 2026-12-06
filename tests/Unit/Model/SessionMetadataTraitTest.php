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

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Unit\Model;

use Gesdinet\JWTRefreshTokenBundle\Model\AbstractRefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Model\SessionMetadataAwareRefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\SessionMetadataTrait;
use PHPUnit\Framework\TestCase;

final class SessionMetadataTraitTest extends TestCase
{
    public function test_stores_and_exposes_session_metadata(): void
    {
        $token = new class() extends AbstractRefreshToken implements SessionMetadataAwareRefreshTokenInterface {
            use SessionMetadataTrait;
        };

        $this->assertNull($token->getLastUsedAt());
        $this->assertNull($token->getIpAddress());
        $this->assertNull($token->getUserAgent());

        $now = new \DateTimeImmutable();

        $this->assertSame($token, $token->setLastUsedAt($now));
        $this->assertSame($token, $token->setIpAddress('192.0.2.10'));
        $this->assertSame($token, $token->setUserAgent('Mozilla/5.0'));

        $this->assertSame($now, $token->getLastUsedAt());
        $this->assertSame('192.0.2.10', $token->getIpAddress());
        $this->assertSame('Mozilla/5.0', $token->getUserAgent());
    }
}
