<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Command;

use Gesdinet\JWTRefreshTokenBundle\Command\RevokeRefreshTokenCommand;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class RevokeRefreshTokenCommandTest extends TestCase
{
    public function test_does_not_revoke_a_nonexisting_token(): void
    {
        $token = 'refresh-token';

        /** @var MockObject&RefreshTokenManagerInterface $refreshTokenManager */
        $refreshTokenManager = $this->createMock(RefreshTokenManagerInterface::class);
        $refreshTokenManager->expects($this->once())
            ->method('get')
            ->with($token)
            ->willReturn(null);

        $command = new RevokeRefreshTokenCommand($refreshTokenManager);

        $commandTester = new CommandTester($command);
        $commandTester->execute(['refresh_token' => $token]);

        $this->assertSame(1, $commandTester->getStatusCode());
        $this->assertStringContainsString('does not exist', $commandTester->getDisplay());
    }

    public function test_revokes_a_token(): void
    {
        $token = 'refresh-token';

        /** @var Stub&RefreshTokenInterface $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);

        /** @var MockObject&RefreshTokenManagerInterface $refreshTokenManager */
        $refreshTokenManager = $this->createMock(RefreshTokenManagerInterface::class);
        $refreshTokenManager->expects($this->once())
            ->method('get')
            ->with($token)
            ->willReturn($refreshToken);

        $command = new RevokeRefreshTokenCommand($refreshTokenManager);

        $commandTester = new CommandTester($command);
        $commandTester->execute(['refresh_token' => $token]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Revoked refresh token', $commandTester->getDisplay());
    }

    public function test_requires_either_token_or_family(): void
    {
        $refreshTokenManager = $this->createStub(RefreshTokenManagerInterface::class);
        $commandTester = new CommandTester(new RevokeRefreshTokenCommand($refreshTokenManager));
        $commandTester->execute([]);

        $this->assertSame(Command::INVALID, $commandTester->getStatusCode());
        $this->assertStringContainsString('Provide a refresh_token argument or pass --family', $commandTester->getDisplay());
    }

    public function test_revokes_a_family_and_dispatches_event(): void
    {
        /** @var FamilyRefreshTokenManagerInterface&MockObject&RefreshTokenManagerInterface $refreshTokenManager */
        $refreshTokenManager = $this->createMockForIntersectionOfInterfaces([
            RefreshTokenManagerInterface::class,
            FamilyRefreshTokenManagerInterface::class,
        ]);
        $refreshTokenManager->expects($this->once())->method('revokeFamily')->with('fam-1')->willReturn(4);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(static fn (object $event): bool => $event instanceof RefreshTokenRevokedEvent
                && RefreshTokenRevokedEvent::REASON_CLI === $event->getReason()
                && 'fam-1' === $event->getFamily()
                && 4 === $event->getRevokedCount()));

        $commandTester = new CommandTester(new RevokeRefreshTokenCommand($refreshTokenManager, $dispatcher));
        $commandTester->execute(['--family' => 'fam-1']);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertStringContainsString('Revoked 4 token(s) in family "fam-1"', $commandTester->getDisplay());
    }

    public function test_rejects_family_revocation_when_manager_cannot_do_it(): void
    {
        $refreshTokenManager = $this->createStub(RefreshTokenManagerInterface::class);
        $commandTester = new CommandTester(new RevokeRefreshTokenCommand($refreshTokenManager));
        $commandTester->execute(['--family' => 'fam-1']);

        $this->assertSame(Command::INVALID, $commandTester->getStatusCode());
        $this->assertStringContainsString('does not support revoking by family', (string) preg_replace('/\s+/', ' ', $commandTester->getDisplay()));
    }
}
