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
 * 3.1 to 3.2.
 *
 * Empty: 3.2 preserves all public method signatures (`DateTimeInterface`), while switching the
 * underlying Doctrine mappings (`datetime_immutable` / `date_immutable`) and internal instantiations
 * to `DateTimeImmutable`.
 *
 * Check application code for `instanceof \DateTime` or in-place `->modify()` calls on
 * `getValid()` / `getFamilyValid()` against the checklist in UPGRADE-3.2.md and UPGRADE-RECTOR.md.
 */
return static function (RectorConfig $rectorConfig): void {
};
