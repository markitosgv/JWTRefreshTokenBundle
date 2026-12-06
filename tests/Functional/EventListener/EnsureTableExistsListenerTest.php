<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Functional\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Gesdinet\JWTRefreshTokenBundle\Doctrine\DBAL\TableSchemaManager;
use Gesdinet\JWTRefreshTokenBundle\EventListener\EnsureTableExistsListener;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\TestLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class EnsureTableExistsListenerTest extends TestCase
{
    private Connection $connection;
    private TableSchemaManager $schemaManager;
    private string $cacheDir;
    private TestLogger $logger;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->schemaManager = new TableSchemaManager(
            $this->connection,
            'refresh_tokens',
            []
        );
        $this->logger = new TestLogger();
        $this->cacheDir = sys_get_temp_dir().'/jwt_test_'.uniqid();
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->close();

        // Clean up cache directory
        if (is_dir($this->cacheDir)) {
            $cacheFile = $this->cacheDir.'/gesdinet_jwt_refresh_token_table.php';
            if (file_exists($cacheFile)) {
                @unlink($cacheFile);
            }
            @rmdir($this->cacheDir);
        }
    }

    public function testCreatesTableOnFirstRequest(): void
    {
        $listener = new EnsureTableExistsListener(
            $this->schemaManager,
            true,
            $this->cacheDir,
            false,
            $this->logger
        );

        $this->assertFalse($this->schemaManager->tableExists(), 'Table should not exist initially');

        $event = $this->createRequestEvent();
        $listener->onKernelRequest($event);

        $this->assertTrue($this->schemaManager->tableExists(), 'Table should be created');
        $this->assertSame([], $this->logger->logs, 'No errors should be logged on success');
    }

    public function testDoesNotRecreateExistingTable(): void
    {
        // Create table manually first
        $this->schemaManager->createTable();

        $listener = new EnsureTableExistsListener(
            $this->schemaManager,
            true,
            $this->cacheDir,
            false,
            $this->logger
        );

        $event = $this->createRequestEvent();
        $listener->onKernelRequest($event);

        $this->assertTrue($this->schemaManager->tableExists());
        $this->assertSame([], $this->logger->logs, 'No errors should be logged when table already exists');
    }

    public function testReportsAndRethrowsOnDatabaseFailure(): void
    {
        // Use an invalid table name with special characters that will cause an error
        $badSchemaManager = new TableSchemaManager(
            $this->connection,
            'invalid-table-name-with-special-chars!@#', // Invalid table name
            []
        );

        $listener = new EnsureTableExistsListener(
            $badSchemaManager,
            true,
            $this->cacheDir,
            false,
            $this->logger
        );

        $event = $this->createRequestEvent();

        try {
            $listener->onKernelRequest($event);
            $this->fail('The failure has to reach the caller instead of surfacing later as a missing table');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not be created', $e->getMessage());
            $this->assertStringContainsString('dbal_auto_create_table', $e->getMessage(), 'The message should say how to avoid it');
        }

        $this->assertCount(1, $this->logger->logs, 'Expected one error to be logged');
        $this->assertSame(LogLevel::ERROR, $this->logger->logs[0]['level']);
        $this->assertStringContainsString('Failed to create the refresh tokens table', $this->logger->logs[0]['message']);
        $this->assertArrayHasKey('exception', $this->logger->logs[0]['context']);
        $this->assertArrayHasKey('error', $this->logger->logs[0]['context']);
    }

    public function testWorksWithoutLogger(): void
    {
        $listener = new EnsureTableExistsListener(
            $this->schemaManager,
            true,
            $this->cacheDir,
            false // No logger
        );

        $event = $this->createRequestEvent();

        // Should not throw exception
        $listener->onKernelRequest($event);

        $this->assertTrue($this->schemaManager->tableExists());
    }

    public function testDoesNotCreateTableWhenDisabled(): void
    {
        $listener = new EnsureTableExistsListener(
            $this->schemaManager,
            false, // auto_create_table disabled
            $this->cacheDir,
            false,
            $this->logger
        );

        $event = $this->createRequestEvent();
        $listener->onKernelRequest($event);

        $this->assertFalse($this->schemaManager->tableExists(), 'Table should not be created when disabled');
    }

    public function testSkipsTableCreationOnSubRequests(): void
    {
        $listener = new EnsureTableExistsListener(
            $this->schemaManager,
            true,
            $this->cacheDir,
            false,
            $this->logger
        );

        $event = $this->createRequestEvent(HttpKernelInterface::SUB_REQUEST);
        $listener->onKernelRequest($event);

        $this->assertFalse($this->schemaManager->tableExists(), 'Table should not be created on sub-requests');
    }

    public function testUsesCache(): void
    {
        $listener = new EnsureTableExistsListener(
            $this->schemaManager,
            true,
            $this->cacheDir,
            false,
            $this->logger
        );

        // First request creates table
        $event = $this->createRequestEvent();
        $listener->onKernelRequest($event);

        $this->assertTrue($this->schemaManager->tableExists());

        // Cache file should be created
        $cacheFile = $this->cacheDir.'/gesdinet_jwt_refresh_token_table.php';
        $this->assertFileExists($cacheFile);

        // Drop table to test cache prevents recreation attempt
        $this->schemaManager->dropTable();

        // Second request should use cache and skip table creation
        $event2 = $this->createRequestEvent();
        $listener->onKernelRequest($event2);

        // Table still doesn't exist because cache prevented the check
        $this->assertFalse($this->schemaManager->tableExists());
    }

    private function createRequestEvent(int $requestType = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');

        return new RequestEvent($kernel, $request, $requestType);
    }

    public function test_listens_early_in_the_request(): void
    {
        $events = EnsureTableExistsListener::getSubscribedEvents();

        $this->assertArrayHasKey(KernelEvents::REQUEST, $events);
        // Ahead of anything that might reach for the table
        $this->assertSame(['onKernelRequest', 512], $events[KernelEvents::REQUEST]);
    }
}
