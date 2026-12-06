<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Unit\EventListener;

use DateTime;
use Gesdinet\JWTRefreshTokenBundle\Entity\RefreshToken as EntityRefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenCreatedEvent;
use Gesdinet\JWTRefreshTokenBundle\Event\RefreshTokenRevokedEvent;
use Gesdinet\JWTRefreshTokenBundle\EventListener\AttachRefreshTokenOnSuccessListener;
use Gesdinet\JWTRefreshTokenBundle\Generator\RefreshTokenGeneratorInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RevokeRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\SessionMetadataAwareRefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\SessionMetadataTrait;
use Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ExtractorInterface;
use Gesdinet\JWTRefreshTokenBundle\Security\Exception\TokenNotFoundException;
use Gesdinet\JWTRefreshTokenBundle\Security\Http\Authenticator\Token\PostRefreshTokenAuthenticationToken;
use Gesdinet\JWTRefreshTokenBundle\Security\ReuseDetection\SpentRefreshTokenRegistryInterface;
use Gesdinet\JWTRefreshTokenBundle\Tests\Services\UserCreator;
use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use LogicException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The collaborators are built once in setUp(), so a test only sets expectations on the ones it
 * is about. The others stay mock objects without any.
 */
#[AllowMockObjectsWithoutExpectations]
final class AttachRefreshTokenOnSuccessListenerTest extends TestCase
{
    public const int TTL = 2592000;
    public const string TOKEN_PARAMETER_NAME = 'refresh_token';
    public const bool RETURN_EXPIRATION = false;
    public const string RETURN_EXPIRATION_PARAMETER_NAME = 'refresh_token_ttl';

    private MockObject&RefreshTokenManagerInterface $refreshTokenManager;

    private MockObject&RequestStack $requestStack;

    private MockObject&RefreshTokenGeneratorInterface $refreshTokenGenerator;

    private MockObject&ExtractorInterface $extractor;

    private AttachRefreshTokenOnSuccessListener $attachRefreshTokenOnSuccessListener;

    protected function setUp(): void
    {
        $this->refreshTokenManager = $this->createMock(RefreshTokenManagerInterface::class);
        $this->requestStack = $this->createMock(RequestStack::class);
        $this->refreshTokenGenerator = $this->createMock(RefreshTokenGeneratorInterface::class);
        $this->extractor = $this->createMock(ExtractorInterface::class);

        $this->attachRefreshTokenOnSuccessListener = new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            self::RETURN_EXPIRATION,
            self::RETURN_EXPIRATION_PARAMETER_NAME
        );
    }

    public function testDoesNothingWithoutACurrentRequest(): void
    {
        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);

        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn(null);

        $event->expects($this->never())->method('setData');

        $this->attachRefreshTokenOnSuccessListener->attachRefreshToken($event);
    }

    public function testTreatsAnEmptyExtractedTokenAsNoTokenAtAll(): void
    {
        /** @var RefreshTokenInterface&Stub $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);
        $refreshToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');
        $refreshToken->method('getValid')->willReturn(new DateTime('+1 day'));

        // An empty value must not be reused, a new token is generated instead
        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->willReturn($refreshToken);

        $event = $this->createEventExpectingData(
            [self::TOKEN_PARAMETER_NAME => 'thenewlyissuedrefreshtoken'],
            ''
        );

        $this->attachRefreshTokenOnSuccessListener->attachRefreshToken($event);
    }

    /**
     * Rotation on its own lets a user refresh for as long as they keep at it, since each token
     * arrives with a full ttl. Turning the update off ends the chain when the first token would
     * have expired.
     */
    public function testIssuesTheReplacementForWhatWasLeftOfTheSingleUseToken(): void
    {
        $expiresIn = 3600;

        /** @var RefreshTokenInterface&Stub $oldToken */
        $oldToken = $this->createStub(RefreshTokenInterface::class);
        $oldToken->method('getValid')->willReturn(new DateTime(sprintf('+%d seconds', $expiresIn)));

        $this->refreshTokenManager->method('get')->willReturn($oldToken);
        $this->refreshTokenManager->method('delete')->willReturn(1);

        /** @var RefreshTokenInterface&Stub $newToken */
        $newToken = $this->createStub(RefreshTokenInterface::class);
        $newToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');

        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($this->anything(), $this->callback(
                // Not the full ttl the listener is configured with, but what the old one had left
                static fn (int $ttl): bool => $ttl > $expiresIn - 10 && $ttl <= $expiresIn
            ))
            ->willReturn($newToken);

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);

        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            false
        )->attachRefreshToken($event);
    }

    /**
     * A token with no expiry has no time left to hand on, so a replacement made without the
     * single use ttl update is issued for none at all, rather than the listener's full ttl.
     */
    public function testIssuesNoTimeForASingleUseTokenWithoutAnExpiry(): void
    {
        /** @var RefreshTokenInterface&Stub $noExpiry */
        $noExpiry = $this->createStub(RefreshTokenInterface::class);
        $noExpiry->method('getValid')->willReturn(null);

        $this->refreshTokenManager->method('get')->willReturn($noExpiry);
        $this->refreshTokenManager->method('delete')->willReturn(1);

        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($this->anything(), 0)
            ->willReturn(new EntityRefreshToken());

        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            false
        )->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    /**
     * The authenticator has already loaded the token to authenticate with it, and Symfony puts the
     * security token in storage before the success handler runs, so looking it up again is a second
     * query for the same row.
     */
    public function testUsesTheTokenTheAuthenticatorAlreadyLoaded(): void
    {
        $refreshTokenString = 'thepreviouslyissuedrefreshtoken';

        /** @var RefreshTokenInterface&Stub $alreadyLoaded */
        $alreadyLoaded = $this->createStub(RefreshTokenInterface::class);
        $alreadyLoaded->method('getRefreshToken')->willReturn($refreshTokenString);
        $alreadyLoaded->method('getValid')->willReturn(new DateTime('+600 seconds'));

        $this->refreshTokenManager->expects($this->never())->method('get');

        $this->extractor->method('getRefreshToken')->willReturn($refreshTokenString);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        $response = new Response();

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);
        $event->method('getResponse')->willReturn($response);

        $this->listenerReading($alreadyLoaded, true)->attachRefreshToken($event);

        $this->assertSame($alreadyLoaded->getValid()?->getTimestamp(), $response->headers->getCookies()[0]->getExpiresTime());
    }

    /**
     * A token left in storage by something other than this request is not the one to act on, so the
     * value decides rather than the type. Hashed storage never matches, which just means the lookup
     * happens as it did before.
     */
    public function testLooksTheTokenUpWhenTheOneInStorageIsNotTheOneAskedFor(): void
    {
        $refreshTokenString = 'thepreviouslyissuedrefreshtoken';

        /** @var RefreshTokenInterface&Stub $somebodyElses */
        $somebodyElses = $this->createStub(RefreshTokenInterface::class);
        $somebodyElses->method('getRefreshToken')->willReturn('a-token-from-another-request');

        /** @var RefreshTokenInterface&Stub $theRightOne */
        $theRightOne = $this->createStub(RefreshTokenInterface::class);
        $theRightOne->method('getValid')->willReturn(new DateTime('+600 seconds'));

        $this->refreshTokenManager
            ->expects($this->once())
            ->method('get')
            ->with($refreshTokenString)
            ->willReturn($theRightOne);

        $this->extractor->method('getRefreshToken')->willReturn($refreshTokenString);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);
        $event->method('getResponse')->willReturn(new Response());

        $this->listenerReading($somebodyElses, true)->attachRefreshToken($event);
    }

    /**
     * Hashed storage puts the hash on the model, so it is the value presented that identifies the
     * token, and the one the authenticator loaded is still the one used.
     */
    public function testUsesTheTokenTheAuthenticatorLoadedWhenStorageHoldsItsHash(): void
    {
        $alreadyLoaded = new EntityRefreshToken();
        $alreadyLoaded->setRefreshToken('sha256$'.hash('sha256', 'thepreviouslyissuedrefreshtoken'));
        $alreadyLoaded->setValid(new DateTime('+600 seconds'));
        $alreadyLoaded->setFamily('the-chain');

        $this->refreshTokenManager->expects($this->never())->method('get');
        $this->refreshTokenManager->expects($this->once())->method('delete')->with($alreadyLoaded)->willReturn(1);

        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);

        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        $this->singleUseListenerAuthenticatedWith($alreadyLoaded, 'thepreviouslyissuedrefreshtoken')
            ->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        $this->assertSame('the-chain', $issued->getFamily());
    }

    /**
     * Two requests presenting the same token both authenticate with it, and only one of their
     * deletes reaches the row. The other is refused rather than handed a pair of its own.
     */
    public function testRefusesTheRefreshWhenAnotherRequestSpentTheTokenFirst(): void
    {
        $alreadyLoaded = new EntityRefreshToken();
        $alreadyLoaded->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $alreadyLoaded->setValid(new DateTime('+600 seconds'));

        $this->refreshTokenManager->method('delete')->willReturn(0);
        $this->refreshTokenManager->expects($this->never())->method('save');
        $this->refreshTokenGenerator->expects($this->never())->method('createForUserWithTtl');

        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        $tokenStorage = new TokenStorage();
        $listener = $this->singleUseListenerAuthenticatedWith($alreadyLoaded, 'thepreviouslyissuedrefreshtoken', $tokenStorage);

        try {
            $listener->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
            $this->fail('The refresh was not refused');
        } catch (TokenNotFoundException) {
        }

        $this->assertNull($tokenStorage->getToken(), 'Nobody is left signed in on a token that was refused');
    }

    /**
     * A login carrying a token it did not authenticate with is not refused for it: when the token
     * turns out to be spent already, there is simply no chain to carry on.
     */
    public function testStartsAChainOnLoginWhenTheTokenItCarriedWasSpentFirst(): void
    {
        $carried = new EntityRefreshToken();
        $carried->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $carried->setValid(new DateTime('+600 seconds'));
        $carried->setFamily('somebody-elses-chain');

        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $this->refreshTokenManager->method('get')->willReturn($carried);
        $this->refreshTokenManager->method('delete')->willReturn(0);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        $this->singleUseListener()->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        $this->assertNotNull($issued->getFamily());
        $this->assertNotSame('somebody-elses-chain', $issued->getFamily());
    }

    private function singleUseListenerAuthenticatedWith(RefreshTokenInterface $refreshToken, string $presented, ?TokenStorage $tokenStorage = null): AttachRefreshTokenOnSuccessListener
    {
        $tokenStorage ??= new TokenStorage();
        $tokenStorage->setToken(new PostRefreshTokenAuthenticationToken(UserCreator::create(), 'api', [], $refreshToken, $presented));

        return $this->singleUseListener($tokenStorage);
    }

    private function listenerReading(RefreshTokenInterface $inStorage, bool $cookie): AttachRefreshTokenOnSuccessListener
    {
        // A real one rather than a stub: the class is final, and it is a value object anyway. The
        // value presented is the one the token carries, as it is when storage keeps it in the clear
        $securityToken = new PostRefreshTokenAuthenticationToken(
            $this->createStub(UserInterface::class),
            'api',
            [],
            $inStorage,
            $inStorage->getRefreshToken()
        );

        $tokenStorage = $this->createStub(TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn($securityToken);

        return new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            ['enabled' => $cookie],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            null,
            $tokenStorage
        );
    }

    public function testRevokesTheOldestSessionsOnceTheUserIsOverTheLimit(): void
    {
        /** @var RefreshTokenInterface&Stub $newToken */
        $newToken = $this->createStub(RefreshTokenInterface::class);
        $newToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');

        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($newToken);

        $user = $this->createStub(UserInterface::class);

        /** @var RefreshTokenManagerInterface&RevokeRefreshTokenManagerInterface&MockObject $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([RefreshTokenManagerInterface::class, RevokeRefreshTokenManagerInterface::class]);
        $manager
            ->expects($this->once())
            ->method('revokeAllButNewestForUser')
            ->with($user, 3)
            ->willReturn(1);

        $this->listenerWith($manager, 3)->attachRefreshToken($this->eventFor($user));
    }

    public function testLeavesTheSessionsAloneWithoutALimit(): void
    {
        /** @var RefreshTokenInterface&Stub $newToken */
        $newToken = $this->createStub(RefreshTokenInterface::class);
        $newToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');

        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($newToken);

        /** @var RefreshTokenManagerInterface&RevokeRefreshTokenManagerInterface&MockObject $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([RefreshTokenManagerInterface::class, RevokeRefreshTokenManagerInterface::class]);
        $manager->expects($this->never())->method('revokeAllButNewestForUser');

        $this->listenerWith($manager, null)->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    /**
     * A limit that cannot be applied is worse than no limit, because it is believed.
     */
    public function testRefusesToPretendToLimitSessionsAManagerCannotRevoke(): void
    {
        /** @var RefreshTokenInterface&Stub $newToken */
        $newToken = $this->createStub(RefreshTokenInterface::class);
        $newToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');

        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($newToken);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('needs a refresh token manager implementing');

        $this->listenerWith($this->refreshTokenManager, 3)->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    /**
     * @param positive-int|null $maxTokensPerUser
     */
    private function listenerWith(RefreshTokenManagerInterface $manager, ?int $maxTokensPerUser): AttachRefreshTokenOnSuccessListener
    {
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn(null);

        return new AttachRefreshTokenOnSuccessListener(
            $manager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            $maxTokensPerUser
        );
    }

    private function eventFor(UserInterface $user): AuthenticationSuccessEvent
    {
        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($user);
        $event->method('getData')->willReturn([]);

        return $event;
    }

    /**
     * The cookie used to be given a ttl from now regardless of the token in it, which the browser
     * would then keep sending after the token behind it had expired.
     */
    public function testTheCookieExpiresWhenTheTokenInsideItDoes(): void
    {
        $expiresAt = new DateTime('+90 seconds');

        /** @var RefreshTokenInterface&Stub $newToken */
        $newToken = $this->createStub(RefreshTokenInterface::class);
        $newToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');
        $newToken->method('getValid')->willReturn($expiresAt);

        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($newToken);

        $response = new Response();

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);
        $event->method('getResponse')->willReturn($response);

        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn(null);

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            ['enabled' => true],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME
        )->attachRefreshToken($event);

        $cookies = $response->headers->getCookies();

        $this->assertCount(1, $cookies);
        $this->assertSame($expiresAt->getTimestamp(), $cookies[0]->getExpiresTime());
    }

    public function testIssuesAFullTtlWithTheSingleUseUpdateLeftOn(): void
    {
        /** @var RefreshTokenInterface&Stub $oldToken */
        $oldToken = $this->createStub(RefreshTokenInterface::class);
        $oldToken->method('getValid')->willReturn(new DateTime('+60 seconds'));

        $this->refreshTokenManager->method('get')->willReturn($oldToken);
        $this->refreshTokenManager->method('delete')->willReturn(1);

        /** @var RefreshTokenInterface&Stub $newToken */
        $newToken = $this->createStub(RefreshTokenInterface::class);
        $newToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');

        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($this->anything(), self::TTL)
            ->willReturn($newToken);

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);

        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true
        )->attachRefreshToken($event);
    }

    public function testAttachesTheExpirationOfTheReusedToken(): void
    {
        $expiration = new DateTime('+1 day');

        /** @var RefreshTokenInterface&Stub $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);
        $refreshToken->method('getValid')->willReturn($expiration);

        $this->refreshTokenManager
            ->method('get')
            ->willReturn($refreshToken);

        $event = $this->createEventExpectingData([
            self::TOKEN_PARAMETER_NAME => 'thepreviouslyissuedrefreshtoken',
            self::RETURN_EXPIRATION_PARAMETER_NAME => $expiration->getTimestamp(),
        ]);

        $this->createListenerReturningExpiration()->attachRefreshToken($event);
    }

    public function testAttachesAZeroExpirationWhenTheTokenHasNoExpirationDate(): void
    {
        /** @var RefreshTokenInterface&Stub $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);
        $refreshToken->method('getValid')->willReturn(null);

        $this->refreshTokenManager
            ->method('get')
            ->willReturn($refreshToken);

        $event = $this->createEventExpectingData([
            self::TOKEN_PARAMETER_NAME => 'thepreviouslyissuedrefreshtoken',
            self::RETURN_EXPIRATION_PARAMETER_NAME => 0,
        ]);

        $this->createListenerReturningExpiration()->attachRefreshToken($event);
    }

    public function testAttachesTheExpirationOfAFreshlyGeneratedToken(): void
    {
        $expiration = new DateTime('+1 day');

        /** @var RefreshTokenInterface&Stub $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);
        $refreshToken->method('getValid')->willReturn($expiration);
        $refreshToken->method('getRefreshToken')->willReturn('thenewlyissuedrefreshtoken');

        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->willReturn($refreshToken);

        $event = $this->createEventExpectingData([
            self::TOKEN_PARAMETER_NAME => 'thenewlyissuedrefreshtoken',
            self::RETURN_EXPIRATION_PARAMETER_NAME => $expiration->getTimestamp(),
        ], null);

        $this->createListenerReturningExpiration()->attachRefreshToken($event);
    }

    /**
     * @param array<string, mixed> $expectedData
     */
    private function createEventExpectingData(array $expectedData, ?string $extractedToken = 'thepreviouslyissuedrefreshtoken'): AuthenticationSuccessEvent&MockObject
    {
        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);

        $event->method('getUser')->willReturn($this->createMock(UserInterface::class));
        $event->method('getData')->willReturn([]);

        $request = Request::create('/', 'POST');

        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->willReturn($extractedToken);

        $event
            ->expects($this->once())
            ->method('setData')
            ->with($expectedData);

        return $event;
    }

    private function createListenerReturningExpiration(): AttachRefreshTokenOnSuccessListener
    {
        return new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            true,
            self::RETURN_EXPIRATION_PARAMETER_NAME
        );
    }

    public function testAttachesTheTokenToTheResponseBodyOnRefresh(): void
    {
        /** @var UserInterface&Stub $user */
        $user = $this->createStub(UserInterface::class);

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);

        $event
            ->expects($this->once())
            ->method('getUser')
            ->willReturn($user);

        $event
            ->expects($this->once())
            ->method('getData')
            ->willReturn([]);

        $refreshTokenString = 'thepreviouslyissuedrefreshtoken';
        $refreshTokenArray = [self::TOKEN_PARAMETER_NAME => $refreshTokenString];
        $request = Request::create('/', 'POST', $refreshTokenArray);

        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->with($request, self::TOKEN_PARAMETER_NAME)
            ->willReturn($refreshTokenString);

        $event
            ->expects($this->atLeastOnce())
            ->method('setData')
            ->with($refreshTokenArray);

        $this->attachRefreshTokenOnSuccessListener->attachRefreshToken($event);
    }

    public function testAddsTheTokenToTheResponseCookiesOnRefresh(): void
    {
        /** @var UserInterface&Stub $user */
        $user = $this->createStub(UserInterface::class);

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);

        $event
            ->expects($this->once())
            ->method('getUser')
            ->willReturn($user);

        $event
            ->expects($this->once())
            ->method('getData')
            ->willReturn([]);

        $refreshTokenString = 'thepreviouslyissuedrefreshtoken';
        $refreshTokenArray = [self::TOKEN_PARAMETER_NAME => $refreshTokenString];
        $request = Request::create('/', 'POST', $refreshTokenArray);

        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->with($request, self::TOKEN_PARAMETER_NAME)
            ->willReturn($refreshTokenString);

        $event
            ->expects($this->atLeastOnce())
            ->method('getResponse')
            ->willReturn(new Response());

        $event
            ->expects($this->atLeastOnce())
            ->method('setData')
            ->with([]);

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            ['enabled' => true],
            self::RETURN_EXPIRATION,
            self::RETURN_EXPIRATION_PARAMETER_NAME
        )->attachRefreshToken($event);
    }

    /**
     * The token goes in an HttpOnly cookie the frontend cannot read, and the body keeps the
     * expiration so it still knows how long the refresh session lasts.
     */
    public function testKeepsTheExpirationInTheBodyWhenTheTokenMovesToACookie(): void
    {
        $expiration = new DateTime('+1 month');

        /** @var RefreshTokenInterface&Stub $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);
        $refreshToken->method('getValid')->willReturn($expiration);

        $this->refreshTokenManager->method('get')->willReturn($refreshToken);

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);

        $response = new Response();
        $event->method('getResponse')->willReturn($response);

        $request = Request::create('/', 'POST');

        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->willReturn('thepreviouslyissuedrefreshtoken');

        $event
            ->expects($this->once())
            ->method('setData')
            ->with([self::RETURN_EXPIRATION_PARAMETER_NAME => $expiration->getTimestamp()]);

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            ['enabled' => true, 'http_only' => true, 'remove_token_from_body' => true],
            true,
            self::RETURN_EXPIRATION_PARAMETER_NAME
        )->attachRefreshToken($event);

        $cookies = $response->headers->getCookies();

        $this->assertCount(1, $cookies);
        $this->assertSame(self::TOKEN_PARAMETER_NAME, $cookies[0]->getName());
        $this->assertSame('thepreviouslyissuedrefreshtoken', $cookies[0]->getValue());
        $this->assertTrue($cookies[0]->isHttpOnly(), 'The token itself stays out of reach of the frontend');
    }

    public function testAttachTokenOnRefreshWithSingleUseToken(): void
    {
        $this->setSingleUseOnEventListener(true);

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);

        /** @var RefreshTokenInterface&Stub $oldRefreshToken */
        $oldRefreshToken = $this->createStub(RefreshTokenInterface::class);

        /** @var RefreshTokenInterface&MockObject $newRefreshToken */
        $newRefreshToken = $this->createMock(RefreshTokenInterface::class);

        $user = UserCreator::create();

        $event
            ->expects($this->once())
            ->method('getUser')
            ->willReturn($user);

        $event
            ->expects($this->once())
            ->method('getData')
            ->willReturn([]);

        $refreshTokenString = 'thepreviouslyissuedrefreshtoken';
        $request = Request::create('/', 'POST', [self::TOKEN_PARAMETER_NAME => $refreshTokenString]);

        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->with($request, self::TOKEN_PARAMETER_NAME)
            ->willReturn($refreshTokenString);

        $this->refreshTokenManager
            ->expects($this->once())
            ->method('get')
            ->willReturn($oldRefreshToken);

        $this->refreshTokenManager
            ->expects($this->atLeastOnce())
            ->method('delete')
            ->with($oldRefreshToken);

        $newRefreshTokenString = 'thenewlyissuedrefreshtoken';

        $newRefreshToken
            ->expects($this->once())
            ->method('getRefreshToken')
            ->willReturn($newRefreshTokenString);

        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($user, self::TTL)
            ->willReturn($newRefreshToken);

        $this->refreshTokenManager
            ->expects($this->atLeastOnce())
            ->method('save')
            ->with($newRefreshToken);

        $event
            ->expects($this->atLeastOnce())
            ->method('setData')
            ->with([self::TOKEN_PARAMETER_NAME => $newRefreshTokenString]);

        $this->attachRefreshTokenOnSuccessListener->attachRefreshToken($event);
    }

    public function testAttachesTheTokenToTheResponseBodyOnCredentialsAuth(): void
    {
        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);

        /** @var UserInterface&Stub $user */
        $user = $this->createStub(UserInterface::class);

        /** @var RefreshTokenInterface&MockObject $refreshToken */
        $refreshToken = $this->createMock(RefreshTokenInterface::class);

        $event
            ->expects($this->once())
            ->method('getUser')
            ->willReturn($user);

        $event
            ->expects($this->once())
            ->method('getData')
            ->willReturn([]);

        $request = Request::create('/', 'POST');
        $this->requestStack
            ->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->with($request, self::TOKEN_PARAMETER_NAME)
            ->willReturn(null);

        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($user, self::TTL)
            ->willReturn($refreshToken);

        $this->refreshTokenManager
            ->expects($this->atLeastOnce())
            ->method('save')
            ->with($refreshToken);

        $refreshToken
            ->expects($this->once())
            ->method('getRefreshToken')
            ->willReturn('token');

        $event
            ->expects($this->atLeastOnce())
            ->method('setData')
            ->with($this->callback('is_array'));

        $this->attachRefreshTokenOnSuccessListener->attachRefreshToken($event);
    }

    public function testGivesAFreshlyIssuedTokenAFamilyOfItsOwn(): void
    {
        $issued = $this->issueOnLogin();

        $this->assertNotNull($issued->getFamily(), 'A login starts a chain, so its token belongs to one');
    }

    public function testStartsADifferentChainForEveryLogin(): void
    {
        $first = $this->issueOnLogin();
        $second = $this->issueOnLogin();

        $this->assertNotSame(
            $first->getFamily(),
            $second->getFamily(),
            'Two logins are two sessions; ending one must not be able to end the other'
        );
    }

    /**
     * The point of the family: the token handed out on a refresh belongs to the same chain as the
     * one it replaced, so a session survives being refreshed while staying one session.
     */
    public function testCarriesTheFamilyOverToTheReplacementToken(): void
    {
        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $replaced->setValid(new DateTime('+600 seconds'));
        $replaced->setFamily('the-chain-this-session-started-as');

        $issued = $this->issueOnRefreshReplacing($replaced);

        $this->assertSame('the-chain-this-session-started-as', $issued->getFamily());
    }

    /**
     * A token class of an application's own need not have families. The replacement then starts a
     * chain rather than the listener reaching for a method that is not there.
     */
    public function testStartsAChainWhenTheTokenBeingReplacedHasNoFamilies(): void
    {
        /** @var RefreshTokenInterface&Stub $replaced */
        $replaced = $this->createStub(RefreshTokenInterface::class);
        $replaced->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');
        $replaced->method('getValid')->willReturn(new DateTime('+600 seconds'));

        $this->assertNotNull($this->issueOnRefreshReplacing($replaced)->getFamily());
    }

    /**
     * Refreshing a token the storage has never heard of leaves nothing to carry on from, so the
     * replacement starts its own chain rather than being left without one.
     */
    public function testStartsAChainWhenTheTokenBeingRefreshedIsUnknown(): void
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $this->refreshTokenManager->method('get')->willReturn(null);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('atokennobodyissued');

        $this->singleUseListener()->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        $this->assertNotNull($issued->getFamily());
    }

    public function testLeavesChainsUnboundedWithoutAMaximumSessionLifetime(): void
    {
        $this->assertNull($this->issueOnLogin()->getFamilyValid(), 'The default is the behaviour the bundle has always had');
    }

    public function testGivesANewChainTheConfiguredDeadline(): void
    {
        $issued = $this->issueOnLoginWithAMaximumSessionLifetimeOf(86400);

        $deadline = $issued->getFamilyValid();

        $this->assertInstanceOf(\DateTimeInterface::class, $deadline);
        $this->assertEqualsWithDelta(time() + 86400, $deadline->getTimestamp(), 5);
    }

    /**
     * The whole point of the ceiling. Recomputed on every refresh it would move forward each time,
     * which is exactly the unbounded session it exists to prevent.
     */
    public function testCarriesTheChainDeadlineOverUnchanged(): void
    {
        $deadline = new DateTime('+2 hours');

        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $replaced->setValid(new DateTime('+600 seconds'));
        $replaced->setFamily('the-chain');
        $replaced->setFamilyValid($deadline);

        $issued = $this->issueOnRefreshReplacingWithAMaximumSessionLifetimeOf($replaced, 86400);

        $this->assertSame(
            $deadline->getTimestamp(),
            $issued->getFamilyValid()?->getTimestamp(),
            'The deadline is the one the chain started with, not one counted from this refresh'
        );
    }

    /**
     * A ttl longer than what is left of the chain would outlive the session, so it is cut short.
     */
    public function testCutsTheTokenExpiryBackToTheChainDeadline(): void
    {
        $deadline = new DateTime('+60 seconds');

        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $replaced->setValid(new DateTime('+600 seconds'));
        $replaced->setFamily('the-chain');
        $replaced->setFamilyValid($deadline);

        // self::TTL is 30 days, far past the minute the chain has left
        $issued = $this->issueOnRefreshReplacingWithAMaximumSessionLifetimeOf($replaced, 86400);

        $this->assertSame($deadline->getTimestamp(), $issued->getValid()?->getTimestamp());
    }

    /**
     * The ceiling is a ceiling, not a ttl of its own: a token expiring first is left alone.
     */
    public function testLeavesATokenExpiringBeforeTheChainAlone(): void
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');
        $issued->setValid(new DateTime('+600 seconds'));

        $generator = $this->createStub(RefreshTokenGeneratorInterface::class);
        $generator->method('createForUserWithTtl')->willReturn($issued);

        $expected = $issued->getValid()?->getTimestamp();

        $this->runLoginThrough($this->listenerWithAMaximumSessionLifetimeOf(86400, $generator));

        $this->assertSame($expected, $issued->getValid()?->getTimestamp());
    }

    private function issueOnLoginWithAMaximumSessionLifetimeOf(int $seconds): EntityRefreshToken
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $generator = $this->createStub(RefreshTokenGeneratorInterface::class);
        $generator->method('createForUserWithTtl')->willReturn($issued);

        $this->runLoginThrough($this->listenerWithAMaximumSessionLifetimeOf($seconds, $generator));

        return $issued;
    }

    private function issueOnRefreshReplacingWithAMaximumSessionLifetimeOf(EntityRefreshToken $replaced, int $seconds): EntityRefreshToken
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');
        $issued->setValid(new DateTime('+'.self::TTL.' seconds'));

        $this->refreshTokenManager->method('get')->willReturn($replaced);
        $this->refreshTokenManager->method('delete')->willReturn(1);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            null,
            null,
            null,
            $seconds
        )->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        return $issued;
    }

    private function listenerWithAMaximumSessionLifetimeOf(int $seconds, RefreshTokenGeneratorInterface $generator): AttachRefreshTokenOnSuccessListener
    {
        $requestStack = $this->createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        $extractor = $this->createStub(ExtractorInterface::class);
        $extractor->method('getRefreshToken')->willReturn(null);

        return new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $generator,
            $extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            null,
            null,
            null,
            $seconds
        );
    }

    private function runLoginThrough(AttachRefreshTokenOnSuccessListener $listener): void
    {
        $listener->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    /**
     * The record has to be written while the row is still there. Afterwards nothing says the token
     * ever existed, and a replay of it is indistinguishable from any other wrong token.
     */
    public function testRecordsTheSpentTokenBeforeDeletingIt(): void
    {
        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $replaced->setValid(new DateTime('+600 seconds'));

        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $order = [];

        $registry = $this->createMock(SpentRefreshTokenRegistryInterface::class);
        $registry
            ->expects($this->once())
            ->method('remember')
            ->with('thepreviouslyissuedrefreshtoken', $replaced)
            ->willReturnCallback(static function () use (&$order): void {
                $order[] = 'remembered';
            });

        $this->refreshTokenManager
            ->expects($this->once())
            ->method('delete')
            ->willReturnCallback(static function () use (&$order): int {
                $order[] = 'deleted';

                return 1;
            });

        $this->refreshTokenManager->method('get')->willReturn($replaced);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            null,
            null,
            $registry
        )->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        $this->assertSame(['remembered', 'deleted'], $order);
    }

    /**
     * What the client sent is what gets recorded, not what the model carries. With `hash_tokens` on
     * the two are different strings: the model read back from storage holds the hash. Recording the
     * model's value keyed the spend under the hash while every replay asks with the raw token, so
     * the detection never fired, with no error and no log. Reported as #433.
     */
    public function testRecordsTheTokenTheClientSentRatherThanTheStoredHash(): void
    {
        $raw = 'thepreviouslyissuedrefreshtoken';

        // What a hashing manager hands back for that raw value
        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('sha256$'.hash('sha256', $raw));
        $replaced->setValid(new DateTime('+600 seconds'));

        $registry = $this->createMock(SpentRefreshTokenRegistryInterface::class);
        $registry
            ->expects($this->once())
            ->method('remember')
            ->with($raw, $replaced);

        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $this->refreshTokenManager->method('get')->willReturn($replaced);
        $this->refreshTokenManager->method('delete')->willReturn(1);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn($raw);

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            null,
            null,
            $registry
        )->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    /**
     * Reuse detection is off unless it is configured, and the listener without it behaves as before.
     */
    public function testRecordsNothingWithoutARegistry(): void
    {
        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $replaced->setValid(new DateTime('+600 seconds'));

        $this->refreshTokenManager->expects($this->once())->method('delete')->willReturn(1);

        $this->assertNotNull($this->issueOnRefreshReplacing($replaced)->getRefreshToken());
    }

    /**
     * The whole point of per-firewall configuration: a customer API and an internal one wanting
     * different session lengths, which used to be impossible because the listener never knew which
     * firewall a request arrived on.
     */
    public function testUsesTheTtlTheFirewallAsksFor(): void
    {
        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($this->anything(), 3600)
            ->willReturn($this->anIssuedToken());

        $this->loginThrough($this->listenerForFirewall('internal', ['internal' => ['ttl' => 3600]]));
    }

    public function testFallsBackToTheBundleTtlForAFirewallThatSaysNothing(): void
    {
        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($this->anything(), self::TTL)
            ->willReturn($this->anIssuedToken());

        $this->loginThrough($this->listenerForFirewall('customers', ['internal' => ['ttl' => 3600]]));
    }

    /**
     * A request matching no firewall at all, and one where the security bundle is not installed,
     * behave as the bundle did before firewalls could say anything.
     */
    public function testFallsBackToTheBundleTtlWithoutAFirewallAtAll(): void
    {
        $this->refreshTokenGenerator
            ->expects($this->once())
            ->method('createForUserWithTtl')
            ->with($this->anything(), self::TTL)
            ->willReturn($this->anIssuedToken());

        $this->loginThrough($this->listenerForFirewall(null, ['internal' => ['ttl' => 3600]]));
    }

    public function testUsesTheTokenParameterNameTheFirewallAsksFor(): void
    {
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($this->anIssuedToken());

        /** @var AuthenticationSuccessEvent&MockObject $event */
        $event = $this->createMock(AuthenticationSuccessEvent::class);
        $event->method('getUser')->willReturn($this->createStub(UserInterface::class));
        $event->method('getData')->willReturn([]);
        $event
            ->expects($this->once())
            ->method('setData')
            ->with($this->callback(static fn (array $data): bool => array_key_exists('rt', $data)));

        $this->listenerForFirewall('internal', ['internal' => ['token_parameter_name' => 'rt']])
            ->attachRefreshToken($event);
    }

    /**
     * The one #242 was about: one firewall rotating its tokens while another does not.
     */
    public function testHonoursSingleUsePerFirewall(): void
    {
        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('thepreviouslyissuedrefreshtoken');
        $replaced->setValid(new DateTime('+600 seconds'));

        $this->refreshTokenManager->method('get')->willReturn($replaced);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($this->anIssuedToken());
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        // The bundle default is single_use off, so without the firewall saying so nothing is deleted
        $this->refreshTokenManager->expects($this->once())->method('delete')->willReturn(1);

        $this->listenerForFirewall('internal', ['internal' => ['single_use' => true]])
            ->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    public function testHonoursTheSessionLimitPerFirewall(): void
    {
        /** @var RefreshTokenManagerInterface&RevokeRefreshTokenManagerInterface&MockObject $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([RefreshTokenManagerInterface::class, RevokeRefreshTokenManagerInterface::class]);
        $manager->expects($this->once())->method('revokeAllButNewestForUser')->with($this->anything(), 2)->willReturn(0);

        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($this->anIssuedToken());

        $this->listenerForFirewall('internal', ['internal' => ['max_tokens_per_user' => 2]], $manager)
            ->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    private function anIssuedToken(): EntityRefreshToken
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        return $issued;
    }

    /**
     * @param array<string, array<string, mixed>> $firewallOptions
     */
    private function listenerForFirewall(?string $firewall, array $firewallOptions, ?RefreshTokenManagerInterface $manager = null): AttachRefreshTokenOnSuccessListener
    {
        $map = $this->createStub(FirewallMap::class);
        $map->method('getFirewallConfig')->willReturn(
            null === $firewall ? null : new FirewallConfig($firewall, 'user_checker')
        );

        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        return new AttachRefreshTokenOnSuccessListener(
            $manager ?? $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            false,
            self::RETURN_EXPIRATION_PARAMETER_NAME,
            true,
            null,
            null,
            null,
            null,
            $firewallOptions,
            $map
        );
    }

    private function loginThrough(AttachRefreshTokenOnSuccessListener $listener): void
    {
        $this->extractor->method('getRefreshToken')->willReturn(null);

        $listener->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));
    }

    /**
     * Runs one login through the listener and hands back the token it issued.
     */
    private function issueOnLogin(): EntityRefreshToken
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $generator = $this->createStub(RefreshTokenGeneratorInterface::class);
        $generator->method('createForUserWithTtl')->willReturn($issued);

        $requestStack = $this->createStub(RequestStack::class);
        $requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));

        $extractor = $this->createStub(ExtractorInterface::class);
        $extractor->method('getRefreshToken')->willReturn(null);

        new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $requestStack,
            self::TOKEN_PARAMETER_NAME,
            false,
            $generator,
            $extractor,
            []
        )->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        return $issued;
    }

    /**
     * Runs one single-use refresh of the given token through the listener and hands back the token
     * issued in its place.
     */
    private function issueOnRefreshReplacing(RefreshTokenInterface $replaced): EntityRefreshToken
    {
        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('thenewlyissuedrefreshtoken');

        $this->refreshTokenManager->method('get')->willReturn($replaced);
        $this->refreshTokenManager->method('delete')->willReturn(1);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('thepreviouslyissuedrefreshtoken');

        $this->singleUseListener()->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        return $issued;
    }

    private function singleUseListener(?TokenStorageInterface $tokenStorage = null): AttachRefreshTokenOnSuccessListener
    {
        return new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            tokenStorage: $tokenStorage,
        );
    }

    private function setSingleUseOnEventListener(bool $singleUse): void
    {
        $this->attachRefreshTokenOnSuccessListener = new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            $singleUse,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            self::RETURN_EXPIRATION,
            self::RETURN_EXPIRATION_PARAMETER_NAME
        );
    }

    public function testDispatchesAuditEventsOnSingleUseRotation(): void
    {
        $replaced = new EntityRefreshToken();
        $replaced->setRefreshToken('old-token');
        $replaced->setUsername('someone');
        $replaced->setFamily('fam-1');
        $replaced->setValid(new \DateTimeImmutable('+600 seconds'));

        $issued = new EntityRefreshToken();
        $issued->setRefreshToken('new-token');
        $issued->setValid(new \DateTimeImmutable('+600 seconds'));

        $this->refreshTokenManager->method('get')->willReturn($replaced);
        $this->refreshTokenManager->method('delete')->willReturn(1);
        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);
        $this->requestStack->method('getCurrentRequest')->willReturn(Request::create('/', 'POST'));
        $this->extractor->method('getRefreshToken')->willReturn('old-token');

        $dispatched = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) use (&$dispatched): object {
                $dispatched[] = $event;

                return $event;
            });

        $listener = new AttachRefreshTokenOnSuccessListener(
            $this->refreshTokenManager,
            self::TTL,
            $this->requestStack,
            self::TOKEN_PARAMETER_NAME,
            true,
            $this->refreshTokenGenerator,
            $this->extractor,
            [],
            eventDispatcher: $dispatcher,
        );

        $listener->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        $this->assertInstanceOf(RefreshTokenRevokedEvent::class, $dispatched[0]);
        $this->assertSame(RefreshTokenRevokedEvent::REASON_SINGLE_USE, $dispatched[0]->getReason());
        $this->assertInstanceOf(RefreshTokenCreatedEvent::class, $dispatched[1]);
        $this->assertSame($issued, $dispatched[1]->getRefreshToken());
    }

    public function testPopulatesSessionMetadataWhenTheTokenSupportsIt(): void
    {
        $issued = new class() extends \Gesdinet\JWTRefreshTokenBundle\Model\AbstractRefreshToken implements SessionMetadataAwareRefreshTokenInterface {
            use SessionMetadataTrait;
        };
        $issued->setRefreshToken('meta-token');
        $issued->setValid(new \DateTimeImmutable('+600 seconds'));

        $this->refreshTokenGenerator->method('createForUserWithTtl')->willReturn($issued);

        $request = Request::create('/', 'POST', [], [], [], [
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_USER_AGENT' => str_repeat('A', 600),
        ]);
        $this->requestStack->method('getCurrentRequest')->willReturn($request);

        $this->singleUseListener()->attachRefreshToken($this->eventFor($this->createStub(UserInterface::class)));

        $this->assertInstanceOf(\DateTimeImmutable::class, $issued->getLastUsedAt());
        $this->assertSame('198.51.100.42', $issued->getIpAddress());
        $this->assertSame(str_repeat('A', 512), $issued->getUserAgent());
    }
}
