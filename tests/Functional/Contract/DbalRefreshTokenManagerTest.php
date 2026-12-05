<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Contract;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Gesdinet\JWTRefreshTokenBundle\Doctrine\DBAL\RefreshTokenManager;
use Gesdinet\JWTRefreshTokenBundle\Doctrine\DBAL\TableSchemaManager;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Model\ExpiredRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\ListRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class DbalRefreshTokenManagerTest extends TestCase
{
    use ExpiredRefreshTokenManagerContract;
    use FamilyAwareRefreshTokenManagerContract;
    use ListRefreshTokenManagerContract;
    use RefreshTokenManagerContract;
    use RevokeRefreshTokenManagerContract;
    use StorageDecidesTheDeleteContract;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        new TableSchemaManager($this->connection, 'refresh_tokens', [])->createTable(true);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    /**
     * @param positive-int $batchSize
     */
    protected function manager(int $batchSize = RefreshTokenManagerInterface::DEFAULT_BATCH_SIZE): RefreshTokenManagerInterface
    {
        return new RefreshTokenManager($this->connection, $batchSize, 'refresh_tokens', RefreshToken::class);
    }

    /**
     * Nothing sits between this manager and the database: every read is already a real one.
     */
    protected function forgetLoadedObjects(): void
    {
    }

    protected function expiringManager(): ExpiredRefreshTokenManagerInterface&RefreshTokenManagerInterface
    {
        $manager = $this->manager();

        $this->assertInstanceOf(ExpiredRefreshTokenManagerInterface::class, $manager);

        return $manager;
    }

    protected function revokingManager(): RevokeRefreshTokenManagerInterface&RefreshTokenManagerInterface
    {
        $manager = $this->manager();

        $this->assertInstanceOf(RevokeRefreshTokenManagerInterface::class, $manager);

        return $manager;
    }

    protected function listingManager(): ListRefreshTokenManagerInterface&RefreshTokenManagerInterface
    {
        $manager = $this->manager();

        $this->assertInstanceOf(ListRefreshTokenManagerInterface::class, $manager);

        return $manager;
    }

    /**
     * @return array{Connection, string}
     */
    protected function tokenTable(): array
    {
        return [$this->connection, 'refresh_tokens'];
    }
}
