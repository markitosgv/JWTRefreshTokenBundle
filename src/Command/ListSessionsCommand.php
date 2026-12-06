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
use Gesdinet\JWTRefreshTokenBundle\Session\Session;
use Gesdinet\JWTRefreshTokenBundle\Session\SessionLister;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(name: 'gesdinet:jwt:sessions', description: 'List active refresh-token sessions for a user.')]
final class ListSessionsCommand extends Command
{
    public function __construct(
        private readonly ?SessionLister $sessionLister = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('username', InputArgument::REQUIRED, 'The user identifier to inspect');
        $this->addOption('end', null, InputOption::VALUE_REQUIRED, 'End the given session family for this user');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (null === $this->sessionLister) {
            $io->error('The active storage backend does not support listing or ending sessions.');

            return Command::INVALID;
        }

        $username = $input->getArgument('username');
        $family = $input->getOption('end');

        if (!is_string($username) || '' === $username || (null !== $family && !is_string($family))) {
            $io->error('The username and --end option must each be a single non-empty string.');

            return Command::INVALID;
        }

        $user = new InMemoryUser($username, null);

        if (null !== $family) {
            return $this->endSession($io, $this->sessionLister, $user, $family);
        }

        $sessions = $this->sessionLister->forUser($user);

        if ([] === $sessions) {
            $io->info(sprintf('There are no active sessions for "%s".', $username));

            return Command::SUCCESS;
        }

        $rows = array_map(
            static fn (Session $session): array => [
                $session->id ?? '(legacy)',
                $session->expiresAt->format(\DateTimeInterface::ATOM),
                $session->endsAt?->format(\DateTimeInterface::ATOM) ?? '-',
                (string) $session->tokens,
            ],
            $sessions,
        );

        $io->table(['Family', 'Expires at', 'Chain ends at', 'Tokens'], $rows);

        return Command::SUCCESS;
    }

    private function endSession(SymfonyStyle $io, SessionLister $sessionLister, InMemoryUser $user, string $family): int
    {
        $revoked = $sessionLister->end($user, $family);

        if ($revoked > 0) {
            $this->eventDispatcher?->dispatch(new RefreshTokenRevokedEvent(
                RefreshTokenRevokedEvent::REASON_CLI,
                null,
                $family,
                $user->getUserIdentifier(),
                $revoked,
            ));
        }

        $io->success(sprintf('Ended session "%s" (%d token(s) revoked).', $family, $revoked));

        return Command::SUCCESS;
    }
}
