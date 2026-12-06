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

use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(name: 'gesdinet:jwt:revoke', description: 'Revoke a refresh token or a session family.')]
final class RevokeRefreshTokenCommand extends Command
{
    public function __construct(
        private readonly RefreshTokenManagerInterface $refreshTokenManager,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('refresh_token', InputArgument::OPTIONAL, 'The refresh token to revoke');
        $this->addOption('family', null, InputOption::VALUE_REQUIRED, 'Revoke every token belonging to this session family');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $family = $input->getOption('family');

        if (is_string($family) && '' !== $family) {
            return $this->revokeFamily($io, $family);
        }

        $refreshTokenParam = $input->getArgument('refresh_token');

        if (!is_string($refreshTokenParam) || '' === $refreshTokenParam) {
            $io->error('Provide a refresh_token argument or pass --family.');

            return Command::INVALID;
        }

        $refreshToken = $this->refreshTokenManager->get($refreshTokenParam);

        if (null === $refreshToken) {
            $io->error(sprintf('Refresh token "%s" does not exist', $refreshTokenParam));

            return 1;
        }

        $this->refreshTokenManager->delete($refreshToken);
        $this->eventDispatcher?->dispatch(new RefreshTokenRevokedEvent(
            RefreshTokenRevokedEvent::REASON_CLI,
            $refreshToken,
            null,
            $refreshToken->getUsername(),
        ));

        $io->success(sprintf('Revoked refresh token "%s"', $refreshTokenParam));

        return 0;
    }

    private function revokeFamily(SymfonyStyle $io, string $family): int
    {
        if (!$this->refreshTokenManager instanceof FamilyRefreshTokenManagerInterface) {
            $io->error(sprintf('The refresh token manager "%s" does not support revoking by family.', get_debug_type($this->refreshTokenManager)));

            return Command::INVALID;
        }

        $revoked = $this->refreshTokenManager->revokeFamily($family);
        $this->eventDispatcher?->dispatch(new RefreshTokenRevokedEvent(
            RefreshTokenRevokedEvent::REASON_CLI,
            null,
            $family,
            null,
            $revoked,
        ));

        $io->success(sprintf('Revoked %d token(s) in family "%s"', $revoked, $family));

        return 0;
    }
}
