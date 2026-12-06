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

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Unit\Scheduler;

use Gesdinet\JWTRefreshTokenBundle\Model\ExpiredRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Scheduler\ClearExpiredRefreshTokensHandler;
use Gesdinet\JWTRefreshTokenBundle\Scheduler\ClearExpiredRefreshTokensMessage;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ClearExpiredRefreshTokensHandlerTest extends TestCase
{
    public function test_uses_direct_deletion_when_enabled_and_supported(): void
    {
        /** @var ExpiredRefreshTokenManagerInterface&MockObject&RefreshTokenManagerInterface $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([
            RefreshTokenManagerInterface::class,
            ExpiredRefreshTokenManagerInterface::class,
        ]);
        $manager->expects($this->once())->method('revokeAllExpired')->with(null)->willReturn(3);
        $manager->expects($this->never())->method('revokeAllInvalidBatch');

        $handler = new ClearExpiredRefreshTokensHandler($manager, 500);
        $handler(new ClearExpiredRefreshTokensMessage(true));
    }

    public function test_falls_back_to_batch_deletion_when_direct_is_disabled(): void
    {
        /** @var ExpiredRefreshTokenManagerInterface&MockObject&RefreshTokenManagerInterface $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([
            RefreshTokenManagerInterface::class,
            ExpiredRefreshTokenManagerInterface::class,
        ]);
        $manager->expects($this->never())->method('revokeAllExpired');
        $manager->expects($this->once())->method('revokeAllInvalidBatch')->with(null, 250)->willReturn([]);

        $handler = new ClearExpiredRefreshTokensHandler($manager, 250);
        $handler(new ClearExpiredRefreshTokensMessage(false));
    }

    public function test_falls_back_to_batch_deletion_when_manager_cannot_delete_directly(): void
    {
        $manager = $this->createMock(RefreshTokenManagerInterface::class);
        $manager->expects($this->once())->method('revokeAllInvalidBatch')->with(null, 500)->willReturn([]);

        $handler = new ClearExpiredRefreshTokensHandler($manager, 500);
        $handler(new ClearExpiredRefreshTokensMessage(true));
    }
}
