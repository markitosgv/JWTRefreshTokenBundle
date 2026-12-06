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

use Gesdinet\JWTRefreshTokenBundle\Command\ListSessionsCommand;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\ListRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Session\SessionLister;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\Entity\RefreshToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ListSessionsCommandTest extends TestCase
{
    public function test_fails_when_backend_cannot_list_sessions(): void
    {
        $tester = new CommandTester(new ListSessionsCommand());
        $tester->execute(['username' => 'someone']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('does not support listing or ending sessions', $tester->getDisplay());
    }

    public function test_fails_when_username_is_empty(): void
    {
        /** @var FamilyRefreshTokenManagerInterface&ListRefreshTokenManagerInterface&Stub $manager */
        $manager = $this->createStubForIntersectionOfInterfaces([
            FamilyRefreshTokenManagerInterface::class,
            ListRefreshTokenManagerInterface::class,
        ]);

        $tester = new CommandTester(new ListSessionsCommand(new SessionLister($manager)));
        $tester->execute(['username' => '']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function test_reports_when_the_user_has_no_sessions(): void
    {
        /** @var FamilyRefreshTokenManagerInterface&ListRefreshTokenManagerInterface&Stub $manager */
        $manager = $this->createStubForIntersectionOfInterfaces([
            FamilyRefreshTokenManagerInterface::class,
            ListRefreshTokenManagerInterface::class,
        ]);
        $manager->method('findAllForUser')->willReturn([]);

        $tester = new CommandTester(new ListSessionsCommand(new SessionLister($manager)));
        $tester->execute(['username' => 'someone']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('no active sessions', $tester->getDisplay());
    }

    public function test_lists_active_sessions_in_a_table(): void
    {
        $token = new RefreshToken();
        $token->setRefreshToken('tok');
        $token->setUsername('someone');
        $token->setValid(new \DateTimeImmutable('+1 hour'));
        $token->setFamily('fam-1');
        $token->setFamilyValid(new \DateTimeImmutable('+1 day'));

        /** @var FamilyRefreshTokenManagerInterface&ListRefreshTokenManagerInterface&Stub $manager */
        $manager = $this->createStubForIntersectionOfInterfaces([
            FamilyRefreshTokenManagerInterface::class,
            ListRefreshTokenManagerInterface::class,
        ]);
        $manager->method('findAllForUser')->willReturn([$token]);

        $tester = new CommandTester(new ListSessionsCommand(new SessionLister($manager)));
        $tester->execute(['username' => 'someone']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('fam-1', $tester->getDisplay());
        $this->assertStringContainsString('Family', $tester->getDisplay());
    }

    public function test_ends_a_session_and_dispatches_revoked_event(): void
    {
        $token = new RefreshToken();
        $token->setRefreshToken('tok');
        $token->setUsername('someone');
        $token->setValid(new \DateTimeImmutable('+1 hour'));
        $token->setFamily('fam-1');

        /** @var FamilyRefreshTokenManagerInterface&ListRefreshTokenManagerInterface&MockObject $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([
            FamilyRefreshTokenManagerInterface::class,
            ListRefreshTokenManagerInterface::class,
        ]);
        $manager->method('findAllForUser')->willReturn([$token]);
        $manager->expects($this->once())->method('revokeFamily')->with('fam-1')->willReturn(2);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(static fn (object $event): bool => $event instanceof RefreshTokenRevokedEvent
                && RefreshTokenRevokedEvent::REASON_CLI === $event->getReason()
                && 'fam-1' === $event->getFamily()
                && 'someone' === $event->getUsername()
                && 2 === $event->getRevokedCount()));

        $tester = new CommandTester(new ListSessionsCommand(new SessionLister($manager), $dispatcher));
        $tester->execute(['username' => 'someone', '--end' => 'fam-1']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Ended session "fam-1" (2 token(s) revoked).', $tester->getDisplay());
    }
}
