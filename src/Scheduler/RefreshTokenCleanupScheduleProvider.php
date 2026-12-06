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

namespace Gesdinet\JWTRefreshTokenBundle\Scheduler;

use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

final readonly class RefreshTokenCleanupScheduleProvider implements ScheduleProviderInterface
{
    public function __construct(
        private string|int $frequency,
        private bool $direct,
    ) {
    }

    #[\Override]
    public function getSchedule(): Schedule
    {
        return new Schedule()->add(
            RecurringMessage::every($this->frequency, new ClearExpiredRefreshTokensMessage($this->direct))
        );
    }
}
