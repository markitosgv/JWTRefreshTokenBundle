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

namespace Gesdinet\JWTRefreshTokenBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @phpstan-type DoctorConfig array{
 *     single_use: bool,
 *     hash_tokens: bool,
 *     accept_stored_in_the_clear: bool,
 *     reuse_detection: bool,
 *     rate_limiter: bool,
 *     dbal_auto_create_table: bool,
 *     cookie_enabled: bool,
 *     cookie_secure: bool,
 * }
 * @phpstan-type DoctorResult array{status: 'OK'|'WARNING'|'ERROR', check: string, message: string}
 */
#[AsCommand(name: 'gesdinet:jwt:doctor', description: 'Inspect refresh token configuration for common security and production pitfalls.')]
final class DoctorCommand extends Command
{
    /**
     * @param DoctorConfig $config
     * @param list<string> $checkPaths
     */
    public function __construct(
        private readonly array $config,
        private readonly string $environment = 'prod',
        private readonly array $checkPaths = [],
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $results = [
            $this->checkFirewallPaths(),
            $this->checkTokenHashing(),
            $this->checkRotationAndReuseDetection(),
            $this->checkRateLimiter(),
            $this->checkDbalAutoCreate(),
            $this->checkCookieSecurity(),
        ];

        $io->table(
            ['Status', 'Check', 'Details'],
            array_map(
                static fn (array $result): array => [$result['status'], $result['check'], $result['message']],
                $results,
            ),
        );

        foreach ($results as $result) {
            if ('ERROR' === $result['status']) {
                $io->error('One or more critical configuration errors were found.');

                return Command::FAILURE;
            }
        }

        $io->success('Diagnostic checks completed.');

        return Command::SUCCESS;
    }

    /**
     * @return DoctorResult
     *
     * @psalm-mutation-free
     */
    private function checkFirewallPaths(): array
    {
        if ([] === $this->checkPaths) {
            return [
                'status' => 'WARNING',
                'check' => 'Firewall check_path',
                'message' => 'No firewall configures refresh_jwt (check_paths is empty).',
            ];
        }

        return [
            'status' => 'OK',
            'check' => 'Firewall check_path',
            'message' => sprintf('Configured on: %s', implode(', ', $this->checkPaths)),
        ];
    }

    /**
     * @return DoctorResult
     *
     * @psalm-mutation-free
     */
    private function checkTokenHashing(): array
    {
        if (!$this->config['hash_tokens']) {
            return [
                'status' => 'WARNING',
                'check' => 'Token hashing',
                'message' => 'hash_tokens is disabled; refresh tokens are stored in the clear.',
            ];
        }

        if ($this->config['accept_stored_in_the_clear']) {
            return [
                'status' => 'WARNING',
                'check' => 'Token hashing',
                'message' => 'hash_tokens.accept_stored_in_the_clear is still true; disable it once legacy tokens expire.',
            ];
        }

        return [
            'status' => 'OK',
            'check' => 'Token hashing',
            'message' => 'Tokens are hashed and in-the-clear fallback is off.',
        ];
    }

    /**
     * @return DoctorResult
     *
     * @psalm-mutation-free
     */
    private function checkRotationAndReuseDetection(): array
    {
        if (!$this->config['single_use']) {
            return [
                'status' => 'WARNING',
                'check' => 'Rotation & reuse detection',
                'message' => 'single_use is disabled; refresh tokens are not rotated on use.',
            ];
        }

        if (!$this->config['reuse_detection']) {
            return [
                'status' => 'WARNING',
                'check' => 'Rotation & reuse detection',
                'message' => 'reuse_detection is disabled; replayed tokens do not revoke their session family.',
            ];
        }

        return [
            'status' => 'OK',
            'check' => 'Rotation & reuse detection',
            'message' => 'Single-use rotation and reuse detection are both enabled.',
        ];
    }

    /**
     * @return DoctorResult
     *
     * @psalm-mutation-free
     */
    private function checkRateLimiter(): array
    {
        if (!$this->config['rate_limiter']) {
            return [
                'status' => 'WARNING',
                'check' => 'Rate limiter',
                'message' => 'rate_limiter is disabled on the refresh endpoint.',
            ];
        }

        return [
            'status' => 'OK',
            'check' => 'Rate limiter',
            'message' => 'Refresh endpoint rate limiting is enabled.',
        ];
    }

    /**
     * @return DoctorResult
     *
     * @psalm-mutation-free
     */
    private function checkDbalAutoCreate(): array
    {
        if ($this->config['dbal_auto_create_table'] && 'prod' === $this->environment) {
            return [
                'status' => 'ERROR',
                'check' => 'DBAL auto_create_table',
                'message' => 'dbal_auto_create_table is enabled in prod; run a migration instead.',
            ];
        }

        return [
            'status' => 'OK',
            'check' => 'DBAL auto_create_table',
            'message' => 'Not running DDL on requests in prod.',
        ];
    }

    /**
     * @return DoctorResult
     *
     * @psalm-mutation-free
     */
    private function checkCookieSecurity(): array
    {
        if ($this->config['cookie_enabled'] && !$this->config['cookie_secure'] && 'prod' === $this->environment) {
            return [
                'status' => 'ERROR',
                'check' => 'Cookie security',
                'message' => 'cookie.secure is false in prod; enable secure cookies over HTTPS.',
            ];
        }

        return [
            'status' => 'OK',
            'check' => 'Cookie security',
            'message' => $this->config['cookie_enabled'] ? 'Secure cookies are enabled.' : 'Cookie transport is disabled.',
        ];
    }
}
