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

/**
 * @psalm-immutable
 */
final readonly class ClearExpiredRefreshTokensMessage
{
    public function __construct(
        public bool $direct = true,
    ) {
    }
}
