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

use Gesdinet\JWTRefreshTokenBundle\Model\ExpiredRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;

final readonly class ClearExpiredRefreshTokensHandler
{
    /**
     * @param positive-int $defaultBatchSize
     */
    public function __construct(
        private RefreshTokenManagerInterface $refreshTokenManager,
        private int $defaultBatchSize,
    ) {
    }

    public function __invoke(ClearExpiredRefreshTokensMessage $message): void
    {
        if ($message->direct && $this->refreshTokenManager instanceof ExpiredRefreshTokenManagerInterface) {
            $this->refreshTokenManager->revokeAllExpired();

            return;
        }

        $this->refreshTokenManager->revokeAllInvalidBatch(null, $this->defaultBatchSize);
    }
}
