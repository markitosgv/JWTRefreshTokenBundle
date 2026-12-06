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

use Rector\Config\RectorConfig;

/*
 * 3.0 to 3.1.
 *
 * Empty: 3.1 only added `ExpiredRefreshTokenManagerInterface`,
 * `DeleteExpiredRefreshTokenRepositoryInterface`, the `--direct` option on `gesdinet:jwt:clear`,
 * and fixed `hash_tokens` validation so stored hashes cannot be replayed as tokens.
 *
 * Custom repositories that want the single-statement `DELETE` path can implement
 * `DeleteExpiredRefreshTokenRepositoryInterface`, which is optional.
 */
return static function (RectorConfig $rectorConfig): void {
};
