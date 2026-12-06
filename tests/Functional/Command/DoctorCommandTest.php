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

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Command;

use Gesdinet\JWTRefreshTokenBundle\Command\DoctorCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class DoctorCommandTest extends TestCase
{
    public function test_reports_ok_when_hardened_for_production(): void
    {
        $command = new DoctorCommand(
            [
                'single_use' => true,
                'hash_tokens' => true,
                'accept_stored_in_the_clear' => false,
                'reuse_detection' => true,
                'rate_limiter' => true,
                'dbal_auto_create_table' => false,
                'cookie_enabled' => true,
                'cookie_secure' => true,
            ],
            'prod',
            ['/api/token/refresh'],
        );

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Diagnostic checks completed.', $tester->getDisplay());
        $this->assertStringNotContainsString('WARNING', $tester->getDisplay());
        $this->assertStringNotContainsString('ERROR', $tester->getDisplay());
    }

    public function test_reports_warnings_for_permissive_defaults(): void
    {
        $command = new DoctorCommand(
            [
                'single_use' => false,
                'hash_tokens' => false,
                'accept_stored_in_the_clear' => true,
                'reuse_detection' => false,
                'rate_limiter' => false,
                'dbal_auto_create_table' => false,
                'cookie_enabled' => false,
                'cookie_secure' => true,
            ],
            'dev',
            [],
        );

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('WARNING', $tester->getDisplay());
    }

    public function test_reports_warning_for_in_the_clear_fallback_and_missing_reuse_detection(): void
    {
        $command = new DoctorCommand(
            [
                'single_use' => true,
                'hash_tokens' => true,
                'accept_stored_in_the_clear' => true,
                'reuse_detection' => false,
                'rate_limiter' => true,
                'dbal_auto_create_table' => false,
                'cookie_enabled' => false,
                'cookie_secure' => true,
            ],
            'prod',
            ['/api/token/refresh'],
        );

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('accept_stored_in_the_clear', $tester->getDisplay());
        $this->assertStringContainsString('reuse_detection is disabled', $tester->getDisplay());
    }

    public function test_fails_when_critical_production_errors_exist(): void
    {
        $command = new DoctorCommand(
            [
                'single_use' => true,
                'hash_tokens' => true,
                'accept_stored_in_the_clear' => false,
                'reuse_detection' => true,
                'rate_limiter' => true,
                'dbal_auto_create_table' => true,
                'cookie_enabled' => true,
                'cookie_secure' => false,
            ],
            'prod',
            ['/api/token/refresh'],
        );

        $tester = new CommandTester($command);
        $tester->execute([]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('ERROR', $tester->getDisplay());
        $this->assertStringContainsString('critical configuration errors', $tester->getDisplay());
    }
}
