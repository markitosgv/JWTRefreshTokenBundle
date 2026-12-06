<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Functional\EventListener;

use Doctrine\ORM\Tools\SchemaTool;
use Gesdinet\JWTRefreshTokenBundle\Doctrine\RefreshTokenManager;
use Gesdinet\JWTRefreshTokenBundle\EventListener\AttachRefreshTokenOnSuccessListener;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGenerator;
use Gesdinet\JWTRefreshTokenBundle\Model\HashedRefreshTokenManager;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Request\Extractor\RequestBodyExtractor;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\Entity\RefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\Fixtures\Entity\User;
use Gesdinet\JWTRefreshTokenBundle\Tests\Functional\ORMTestCase;
use Gesdinet\JWTRefreshTokenBundle\Tests\Services\UserCreator;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the client is given when storage is hashed, which in 3.2.0 was the hash.
 *
 * `hash_tokens` stores a digest instead of the token, and the hashing manager leaves that digest on
 * the model it saved. The success listener read the value for the response from the model after
 * saving it, so a login or a refresh answered with `sha256$…`: a value the endpoint refuses by
 * design, which left every client unable to refresh or log out with what it had been given.
 *
 * The listener is run over the real managers rather than mocks, because a mocked `save()` does not
 * change the model and that change is the whole bug.
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class AttachRefreshTokenWithHashedTokensTest extends ORMTestCase
{
    private const string TOKEN_PARAMETER_NAME = 'refresh_token';

    protected function setUp(): void
    {
        parent::setUp();

        new SchemaTool($this->entityManager)->createSchema([
            $this->entityManager->getClassMetadata(RefreshToken::class),
            $this->entityManager->getClassMetadata(User::class),
        ]);
    }

    public function test_a_login_answers_with_the_token_and_not_with_its_stored_hash(): void
    {
        $manager = $this->hashedManager();

        $event = $this->attach($manager, Request::create('/api/login', 'POST'));

        $issued = $event->getData()[self::TOKEN_PARAMETER_NAME] ?? null;
        $this->assertIsString($issued);
        $this->assertStringStartsNotWith('sha256$', $issued, 'The client was handed the stored form of its token');

        $this->entityManager->clear();

        $stored = $manager->get($issued);
        $this->assertInstanceOf(RefreshTokenInterface::class, $stored, 'The token in the answer has to be one the endpoint accepts');
        $this->assertSame('sha256$'.hash('sha256', $issued), $stored->getRefreshToken(), 'Storage still holds the hash and nothing else');
    }

    public function test_a_single_use_refresh_answers_with_a_token_that_can_be_refreshed_again(): void
    {
        $manager = $this->hashedManager();

        $first = $this->attach($manager, Request::create('/api/login', 'POST'))->getData()[self::TOKEN_PARAMETER_NAME];
        $this->assertIsString($first);

        $second = $this->attach($manager, $this->refreshRequest($first), singleUse: true)->getData()[self::TOKEN_PARAMETER_NAME] ?? null;
        $this->assertIsString($second);
        $this->assertNotSame($first, $second);

        $this->entityManager->clear();

        $this->assertNull($manager->get($first), 'The token that was refreshed is spent');
        $this->assertInstanceOf(RefreshTokenInterface::class, $manager->get($second), 'The chain has to carry on from the token in the answer');
    }

    public function test_the_cookie_carries_the_token_and_not_its_stored_hash(): void
    {
        $manager = $this->hashedManager();

        $event = $this->attach($manager, Request::create('/api/login', 'POST'), cookie: true);

        $cookies = $event->getResponse()->headers->getCookies();
        $this->assertCount(1, $cookies);

        $issued = $cookies[0]->getValue();
        $this->assertIsString($issued);
        $this->assertStringStartsNotWith('sha256$', $issued);

        $this->entityManager->clear();

        $this->assertInstanceOf(RefreshTokenInterface::class, $manager->get($issued));
    }

    /**
     * The same login without hashing, so the tests above are known to be about hashing and not
     * about the listener answering with something else altogether.
     */
    public function test_the_same_login_answers_with_the_stored_value_without_hashing(): void
    {
        $manager = $this->plainManager();

        $issued = $this->attach($manager, Request::create('/api/login', 'POST'))->getData()[self::TOKEN_PARAMETER_NAME] ?? null;
        $this->assertIsString($issued);

        $this->entityManager->clear();

        $this->assertSame($issued, $manager->get($issued)?->getRefreshToken());
    }

    private function attach(RefreshTokenManagerInterface $manager, Request $request, bool $singleUse = false, bool $cookie = false): AuthenticationSuccessEvent
    {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $listener = new AttachRefreshTokenOnSuccessListener(
            $manager,
            600,
            $requestStack,
            self::TOKEN_PARAMETER_NAME,
            $singleUse,
            new RefreshTokenGenerator($manager),
            new RequestBodyExtractor(),
            ['enabled' => $cookie],
        );

        $event = new AuthenticationSuccessEvent([], UserCreator::create('someone'), new Response());
        $listener->attachRefreshToken($event);

        return $event;
    }

    private function refreshRequest(string $refreshToken): Request
    {
        return Request::create(
            '/api/token/refresh',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([self::TOKEN_PARAMETER_NAME => $refreshToken], \JSON_THROW_ON_ERROR),
        );
    }

    private function hashedManager(): RefreshTokenManagerInterface
    {
        return new HashedRefreshTokenManager($this->plainManager());
    }

    private function plainManager(): RefreshTokenManagerInterface
    {
        return new RefreshTokenManager($this->entityManager, RefreshToken::class, RefreshTokenManagerInterface::DEFAULT_BATCH_SIZE);
    }
}
