<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Document;

use DateTime;
use Gesdinet\JWTRefreshTokenBundle\Doctrine\RefreshTokenManager;
use Gesdinet\JWTRefreshTokenBundle\Document\RefreshTokenRepository;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGenerator;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\Document\RefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\Document\User;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\ODMTestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('mongodb')]
final class RefreshTokenRepositoryTest extends ODMTestCase
{
    private RefreshTokenGenerator $generator;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ($this->documentManager->getMetadataFactory()->getAllMetadata() as $class) {
            if ($class->isMappedSuperclass) {
                continue;
            }
            if ($class->isEmbeddedDocument) {
                continue;
            }
            if ($class->isQueryResultDocument) {
                continue;
            }
            $this->documentManager->getSchemaManager()->createDocumentCollection($class->name);
        }

        $this->documentManager->getSchemaManager()->ensureIndexes();

        $this->generator = new RefreshTokenGenerator(
            new RefreshTokenManager($this->documentManager, RefreshToken::class, RefreshTokenManagerInterface::DEFAULT_BATCH_SIZE),
        );
    }

    public function test_retrieves_no_tokens_when_all_tokens_are_valid(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $user = new User(sprintf('user-%d@localhost', $i));
            $token = $this->generator->createForUserWithTtl($user, 600);

            $this->documentManager->persist($user);
            $this->documentManager->persist($token);
        }

        $this->documentManager->flush();

        $repo = $this->documentManager->getRepository(RefreshToken::class);
        $this->assertInstanceOf(RefreshTokenRepository::class, $repo);

        $this->assertCount(0, $repo->findInvalid());
    }

    public function test_retrieves_invalid_tokens_when_they_are_expired(): void
    {
        $ttl = 500;

        for ($i = 1; $i <= 5; ++$i) {
            $user = new User(sprintf('user-%d@localhost', $i));
            $token = $this->generator->createForUserWithTtl($user, $ttl);

            $this->documentManager->persist($user);
            $this->documentManager->persist($token);

            $ttl -= 300;
        }

        $this->documentManager->flush();

        $repo = $this->documentManager->getRepository(RefreshToken::class);
        $this->assertInstanceOf(RefreshTokenRepository::class, $repo);

        $this->assertCount(3, $repo->findInvalid());
    }

    public function test_retrieves_all_tokens_older_than_the_specified_time(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $user = new User(sprintf('user-%d@localhost', $i));
            $token = $this->generator->createForUserWithTtl($user, 600);

            $this->documentManager->persist($user);
            $this->documentManager->persist($token);
        }

        $this->documentManager->flush();

        $repo = $this->documentManager->getRepository(RefreshToken::class);
        $this->assertInstanceOf(RefreshTokenRepository::class, $repo);

        $time = new DateTime();
        $time->modify('+1200 seconds');

        $this->assertCount(5, $repo->findInvalid($time));
    }

    public function test_deletes_all_tokens_for_user(): void
    {
        $users = [];

        for ($i = 0; $i < 2; ++$i) {
            $users[$i] = new User("user-{$i}@localhost");
            $this->documentManager->persist($users[$i]);
        }

        for ($i = 0; $i < 3; ++$i) {
            $token = $this->generator->createForUserWithTtl($users[$i % 2], 600);

            $this->documentManager->persist($token);
        }

        $this->documentManager->flush();

        $repo = $this->documentManager->getRepository(RefreshToken::class);
        $this->assertInstanceOf(RefreshTokenRepository::class, $repo);

        $this->assertSame(2, $repo->deleteByUser($users[0]));
        $this->assertSame([], $repo->findBy(['username' => $users[0]->getUserIdentifier()]));
        $this->assertCount(1, $repo->findBy(['username' => $users[1]->getUserIdentifier()]));
    }

    public function test_deletes_nothing_when_user_has_no_tokens_beyond_keep_limit(): void
    {
        $user = new User('under-limit@localhost');
        $this->documentManager->persist($user);
        $this->documentManager->persist($this->generator->createForUserWithTtl($user, 600));
        $this->documentManager->flush();

        $repo = $this->documentManager->getRepository(RefreshToken::class);
        $this->assertInstanceOf(RefreshTokenRepository::class, $repo);

        $this->assertSame(0, $repo->deleteAllButNewestForUser($user, 5));
        $this->assertCount(1, $repo->findBy(['username' => $user->getUserIdentifier()]));
    }

    public function test_retrieves_invalid_tokens_in_batches_with_offset(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            $user = new User(sprintf('batch-user-%d@localhost', $i));
            $token = $this->generator->createForUserWithTtl($user, -600);

            $this->documentManager->persist($user);
            $this->documentManager->persist($token);
        }

        $this->documentManager->flush();

        $repo = $this->documentManager->getRepository(RefreshToken::class);
        $this->assertInstanceOf(RefreshTokenRepository::class, $repo);

        $this->assertCount(1, iterator_to_array($repo->findInvalidBatch(null, 2, 2)));
    }
}
