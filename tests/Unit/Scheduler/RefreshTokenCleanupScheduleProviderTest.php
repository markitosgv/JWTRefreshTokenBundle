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

use Gesdinet\JWTRefreshTokenBundle\Scheduler\ClearExpiredRefreshTokensMessage;
use Gesdinet\JWTRefreshTokenBundle\Scheduler\RefreshTokenCleanupScheduleProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class RefreshTokenCleanupScheduleProviderTest extends TestCase
{
    public function test_builds_a_schedule_with_the_configured_frequency_and_mode(): void
    {
        $provider = new RefreshTokenCleanupScheduleProvider('6 hours', false);
        $schedule = $provider->getSchedule();
        $messages = $schedule->getRecurringMessages();

        $this->assertCount(1, $messages);

        $context = $messages[0]->getProvider()->getMessages(new MessageContext(
            'gesdinet_jwt_refresh_token',
            $messages[0]->getId(),
            $messages[0]->getTrigger(),
            new \DateTimeImmutable(),
        ));
        $yielded = iterator_to_array($context, false);

        $this->assertCount(1, $yielded);
        $this->assertEquals(new ClearExpiredRefreshTokensMessage(false), $yielded[0]);
    }
}
