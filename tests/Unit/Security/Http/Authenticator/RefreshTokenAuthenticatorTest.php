<?php

declare(strict_types=1);

namespace Gesdinet\JWTRefreshTokenBundle\Tests\Unit\Security\Http\Authenticator;

use DateTime;
use DateTimeInterface;
use Gesdinet\JWTRefreshTokenBundle\Http\RefreshAuthenticationFailureResponse;
use Gesdinet\JWTRefreshTokenBundle\Model\FamilyRefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface;
use Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenManagerInterface;
use Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ExtractorInterface;
use Gesdinet\JWTRefreshTokenBundle\Security\Exception\InvalidTokenException;
use Gesdinet\JWTRefreshTokenBundle\Security\Exception\MissingTokenException;
use Gesdinet\JWTRefreshTokenBundle\Security\Exception\TokenNotFoundException;
use Gesdinet\JWTRefreshTokenBundle\Security\Exception\TooManyRefreshRequestsException;
use Gesdinet\JWTRefreshTokenBundle\Security\Http\Authenticator\RefreshTokenAuthenticator;
use Gesdinet\JWTRefreshTokenBundle\Security\Http\Authenticator\Token\PostRefreshTokenAuthenticationToken;
use Gesdinet\JWTRefreshTokenBundle\Security\RateLimiting\RefreshRateLimiter;
use Gesdinet\JWTRefreshTokenBundle\Security\ReuseDetection\RefreshTokenReuseDetector;
use Gesdinet\JWTRefreshTokenBundle\Security\ReuseDetection\SpentRefreshToken;
use Gesdinet\JWTRefreshTokenBundle\Security\ReuseDetection\SpentRefreshTokenRegistryInterface;
use Gesdinet\JWTRefreshTokenBundle\Tests\Services\UserCreator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\LogicException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The collaborators are built once in setUp(), so a test only sets expectations on the ones it
 * is about. The others stay mock objects without any.
 */
#[AllowMockObjectsWithoutExpectations]
final class RefreshTokenAuthenticatorTest extends TestCase
{
    private MockObject&RefreshTokenManagerInterface $refreshTokenManager;

    private MockObject&ExtractorInterface $extractor;

    private MockObject&AuthenticationSuccessHandlerInterface $successHandler;

    private MockObject&AuthenticationFailureHandlerInterface $failureHandler;

    private MockObject&HttpUtils $httpUtils;

    private RefreshTokenAuthenticator $refreshTokenAuthenticator;

    protected function setUp(): void
    {
        $this->refreshTokenManager = $this->createMock(RefreshTokenManagerInterface::class);
        $this->extractor = $this->createMock(ExtractorInterface::class);
        $this->successHandler = $this->createMock(AuthenticationSuccessHandlerInterface::class);
        $this->failureHandler = $this->createMock(AuthenticationFailureHandlerInterface::class);
        $this->httpUtils = $this->createMock(HttpUtils::class);

        $this->refreshTokenAuthenticator = new RefreshTokenAuthenticator(
            $this->refreshTokenManager,
            $this->createMock(EventDispatcherInterface::class),
            $this->extractor,
            $this->createMock(UserProviderInterface::class),
            $this->successHandler,
            $this->failureHandler,
            ['check_path' => '/api/token/refresh'],
            $this->httpUtils
        );
    }

    public function testReportsTheRequestAsSupportedWhenConfiguredToCheckThePathForPostRequestsOnly(): void
    {
        $this->appendOptionsOnRefreshTokenAuthenticator([
            'check_path' => 'api_refresh',
        ]);

        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        $this->httpUtils->expects($this->once())
            ->method('checkRequestPath')
            ->with($request, 'api_refresh')
            ->willReturn(true);

        $this->assertTrue($this->refreshTokenAuthenticator->supports($request));
    }

    public function testReportsTheRequestAsNotSupportedWhenTheRequestPathDoesNotMatchTheConfiguration(): void
    {
        $this->appendOptionsOnRefreshTokenAuthenticator([
            'check_path' => 'api_refresh',
        ]);

        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        $this->httpUtils->expects($this->once())
            ->method('checkRequestPath')
            ->with($request, 'api_refresh')
            ->willReturn(false);

        $this->assertFalse($this->refreshTokenAuthenticator->supports($request));
    }

    public function testAuthenticatesTheRequestWhenTtlUpdateIsDisabled(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var RefreshTokenInterface&MockObject $refreshToken */
        $refreshToken = $this->createMock(RefreshTokenInterface::class);
        $token = 'my-refresh-token';

        $this->createExtractorGetRefreshTokenExpectation($request, $token);
        $this->createRefreshTokenManagerGetExpectation($token, $refreshToken);
        $this->createRefreshTokenIsValidExpectation($refreshToken, true);
        $this->createRefreshTokenGetUsernameExpectation($refreshToken, 'test@example.com');

        $passport = $this->refreshTokenAuthenticator->authenticate($request);
        $this->assertSame('test@example.com', $passport->getBadge(\Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge::class)?->getUserIdentifier());
    }

    public function testAuthenticatesTheRequestWhenTtlUpdateIsEnabled(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var RefreshTokenInterface&MockObject $refreshToken */
        $refreshToken = $this->createMock(RefreshTokenInterface::class);

        $this->appendOptionsOnRefreshTokenAuthenticator(['ttl_update' => true]);

        $token = 'my-refresh-token';

        $this->createExtractorGetRefreshTokenExpectation($request, $token);
        $this->createRefreshTokenManagerGetExpectation($token, $refreshToken);
        $this->createRefreshTokenIsValidExpectation($refreshToken, true);
        $this->createRefreshTokenGetUsernameExpectation($refreshToken, 'test@example.com');

        $refreshToken
            ->expects($this->atLeastOnce())
            ->method('setValid')
            ->with($this->isInstanceOf(DateTimeInterface::class));

        $this->refreshTokenManager
            ->expects($this->atLeastOnce())
            ->method('save')
            ->with($refreshToken);

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    public function testBringsForwardTheExpirationWhenTheConfiguredTtlIsNegative(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var RefreshTokenInterface&MockObject $refreshToken */
        $refreshToken = $this->createMock(RefreshTokenInterface::class);

        $this->appendOptionsOnRefreshTokenAuthenticator(['ttl_update' => true, 'ttl' => -600]);

        $token = 'my-refresh-token';

        $this->createExtractorGetRefreshTokenExpectation($request, $token);
        $this->createRefreshTokenManagerGetExpectation($token, $refreshToken);
        $this->createRefreshTokenIsValidExpectation($refreshToken, true);
        $this->createRefreshTokenGetUsernameExpectation($refreshToken, 'test@example.com');

        $refreshToken
            ->expects($this->once())
            ->method('setValid')
            ->with($this->callback(static fn (DateTimeInterface $valid): bool => $valid < new DateTime()));

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    public function testDoesNotAuthenticateTheRequestWhenTheTokenIsNotValid(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var RefreshTokenInterface&MockObject $refreshToken */
        $refreshToken = $this->createMock(RefreshTokenInterface::class);
        $token = 'my-refresh-token';

        $this->createExtractorGetRefreshTokenExpectation($request, $token);
        $this->createRefreshTokenManagerGetExpectation($token, $refreshToken);
        $this->createRefreshTokenIsValidExpectation($refreshToken, false);

        $this->expectExceptionObject(
            new InvalidTokenException('Refresh token "my-refresh-token" is invalid.')
        );

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    public function testDoesNotAuthenticateTheRequestWhenTheTokenHasNoUser(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var RefreshTokenInterface&MockObject $refreshToken */
        $refreshToken = $this->createMock(RefreshTokenInterface::class);
        $token = 'my-refresh-token';

        $this->createExtractorGetRefreshTokenExpectation($request, $token);
        $this->createRefreshTokenManagerGetExpectation($token, $refreshToken);
        $this->createRefreshTokenIsValidExpectation($refreshToken, true);

        $refreshToken
            ->method('getUsername')
            ->willReturn(null);

        $this->expectExceptionObject(
            new InvalidTokenException('Refresh token "my-refresh-token" is not attached to a user.')
        );

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    public function testDoesNotAuthenticateTheRequestWhenTheTokenIsNotFoundInStorage(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);
        $token = 'my-refresh-token';

        $this->createExtractorGetRefreshTokenExpectation($request, $token);
        $this->createRefreshTokenManagerGetExpectation($token, null);

        $this->expectExceptionObject(new TokenNotFoundException());

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    /**
     * A token with no row is either simply wrong or one that was already spent, and only the
     * registry can tell. The request fails either way; what the detector changes is whether the
     * chain the token came from survives.
     */
    public function testAsksWhetherAnUnknownTokenIsOneThatWasAlreadySpent(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        $this->createExtractorGetRefreshTokenExpectation($request, 'a-replayed-token');
        $this->createRefreshTokenManagerGetExpectation('a-replayed-token', null);

        $registry = $this->createMock(SpentRefreshTokenRegistryInterface::class);
        $registry
            ->expects($this->once())
            ->method('recall')
            ->with('a-replayed-token')
            ->willReturn(new SpentRefreshToken('the-chain', 'someone'));

        /** @var RefreshTokenManagerInterface&FamilyRefreshTokenManagerInterface&MockObject $manager */
        $manager = $this->createMockForIntersectionOfInterfaces([RefreshTokenManagerInterface::class, FamilyRefreshTokenManagerInterface::class]);
        $manager->expects($this->once())->method('revokeFamily')->with('the-chain')->willReturn(1);

        $this->expectExceptionObject(new TokenNotFoundException());

        $this->authenticatorDetectingReuseWith($registry, $manager)->authenticate($request);
    }

    /**
     * Reuse detection is off unless it is configured, and an authenticator without it behaves as it
     * always did rather than reaching for a service that is not there.
     */
    public function testRefusesAnUnknownTokenWithoutADetectorAtAll(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        $this->createExtractorGetRefreshTokenExpectation($request, 'a-token-nobody-ever-had');
        $this->createRefreshTokenManagerGetExpectation('a-token-nobody-ever-had', null);

        $this->expectExceptionObject(new TokenNotFoundException());

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    /**
     * The limit is on the endpoint, so it applies before the token is looked at: one applied only to
     * requests that got as far as a query would not bound the work the endpoint does, and the time
     * the refusal took would tell a caller whether their token existed.
     */
    public function testRefusesARateLimitedRequestWithoutTouchingTheStorage(): void
    {
        $request = Request::create('/api/token/refresh', 'POST', server: ['REMOTE_ADDR' => '203.0.113.1']);

        $this->extractor->method('getRefreshToken')->willReturn('a-perfectly-good-token');

        // Twice through with an allowance of one: the first is answered, the second is refused. One
        // query for two requests is what says the refusal never reached the storage
        $this->refreshTokenManager->expects($this->once())->method('get')->willReturn($this->aValidToken());

        $authenticator = $this->authenticatorLimitedTo(1);

        $authenticator->authenticate($request);

        $this->expectException(TooManyRefreshRequestsException::class);

        $authenticator->authenticate($request);
    }

    private function aValidToken(): RefreshTokenInterface
    {
        /** @var RefreshTokenInterface&Stub $refreshToken */
        $refreshToken = $this->createStub(RefreshTokenInterface::class);
        $refreshToken->method('isValid')->willReturn(true);
        $refreshToken->method('getUsername')->willReturn('someone');

        return $refreshToken;
    }

    private function authenticatorLimitedTo(int $requests): RefreshTokenAuthenticator
    {
        return new RefreshTokenAuthenticator(
            $this->refreshTokenManager,
            $this->createMock(EventDispatcherInterface::class),
            $this->extractor,
            $this->createMock(UserProviderInterface::class),
            $this->successHandler,
            $this->failureHandler,
            ['check_path' => '/api/token/refresh'],
            $this->httpUtils,
            null,
            new RefreshRateLimiter(
                new RateLimiterFactory(
                    ['id' => 'refresh', 'policy' => 'fixed_window', 'limit' => $requests, 'interval' => '1 minute'],
                    new InMemoryStorage()
                )
            )
        );
    }

    private function authenticatorDetectingReuseWith(
        SpentRefreshTokenRegistryInterface $registry,
        RefreshTokenManagerInterface $manager,
    ): RefreshTokenAuthenticator {
        return new RefreshTokenAuthenticator(
            $this->refreshTokenManager,
            $this->createMock(EventDispatcherInterface::class),
            $this->extractor,
            $this->createMock(UserProviderInterface::class),
            $this->successHandler,
            $this->failureHandler,
            ['check_path' => '/api/token/refresh'],
            $this->httpUtils,
            new RefreshTokenReuseDetector($registry, $manager, new EventDispatcher())
        );
    }

    public function testDoesNotAuthenticateTheRequestWhenTheTokenIsNotFoundInTheRequest(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);
        $this->createExtractorGetRefreshTokenExpectation($request, null);

        $this->expectExceptionObject(new MissingTokenException());

        $this->refreshTokenAuthenticator->authenticate($request);
    }

    public function testCreatesTheToken(): void
    {
        $username = 'username';
        $user = UserCreator::create($username);
        $passport = $this->createUserPassport($username, $user);
        $passport->setAttribute('refreshToken', $this->createMock(RefreshTokenInterface::class));

        $token = $this->refreshTokenAuthenticator->createToken($passport, 'test');
        $this->assertInstanceOf(PostRefreshTokenAuthenticationToken::class, $token);
    }

    /**
     * Storage may hold a hash, so what the client presented is carried along for the success
     * listener to recognise the token by.
     */
    public function testCarriesTheValuePresentedOverToTheToken(): void
    {
        $request = Request::create('/');
        $refreshToken = $this->aValidToken();

        $this->createExtractorGetRefreshTokenExpectation($request, 'the-presented-token');
        $this->refreshTokenManager->method('get')->willReturn($refreshToken);

        $authenticated = $this->refreshTokenAuthenticator->authenticate($request);

        // The user is loaded by the firewall rather than here, so the passport handed back is
        // given a user before the token is made from it
        $passport = $this->createUserPassport('someone', UserCreator::create('someone'));
        $passport->setAttribute('refreshToken', $authenticated->getAttribute('refreshToken'));
        $passport->setAttribute('presentedRefreshToken', $authenticated->getAttribute('presentedRefreshToken'));

        $token = $this->refreshTokenAuthenticator->createToken($passport, 'test');

        $this->assertInstanceOf(PostRefreshTokenAuthenticationToken::class, $token);
        $this->assertSame('the-presented-token', $token->getPresentedRefreshToken());
    }

    public function testDoesNotCreateTheTokenWhenThePassportDoesNotHaveTheRefreshToken(): void
    {
        $username = 'username';
        $user = UserCreator::create($username);
        $passport = $this->createUserPassport($username, $user);

        $this->expectException(LogicException::class);

        $this->refreshTokenAuthenticator->createToken($passport, 'test');
    }

    public function testHandlesSuccessfulAuthentication(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var TokenInterface&Stub $token */
        $token = $this->createStub(TokenInterface::class);

        /** @var Response&Stub $response */
        $response = $this->createStub(Response::class);

        $this->successHandler
            ->expects($this->once())
            ->method('onAuthenticationSuccess')
            ->with($request, $token)
            ->willReturn($response);

        $this->assertSame(
            $response,
            $this->refreshTokenAuthenticator->onAuthenticationSuccess($request, $token, 'test')
        );
    }

    /**
     * The token is spent once the user is authenticated, and a request racing with the same token
     * may have spent it first. The refusal is answered like any other failed refresh.
     */
    public function testAnswersARefusalFromTheSuccessHandlerAsAFailure(): void
    {
        $request = Request::create('/');
        $token = $this->createStub(TokenInterface::class);
        $refusal = new TokenNotFoundException();
        $response = new Response('', Response::HTTP_UNAUTHORIZED);

        $this->successHandler->method('onAuthenticationSuccess')->willThrowException($refusal);
        $this->failureHandler
            ->expects($this->once())
            ->method('onAuthenticationFailure')
            ->with($request, $refusal)
            ->willReturn($response);

        $this->assertSame($response, $this->refreshTokenAuthenticator->onAuthenticationSuccess($request, $token, 'test'));
    }

    public function testHandlesAnAuthenticationFailure(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var AuthenticationException&Stub $exception */
        $exception = $this->createStub(AuthenticationException::class);

        /** @var Response&Stub $response */
        $response = $this->createStub(Response::class);

        $this->failureHandler
            ->expects($this->once())
            ->method('onAuthenticationFailure')
            ->with($request, $exception)
            ->willReturn($response);

        $this->assertSame(
            $response,
            $this->refreshTokenAuthenticator->onAuthenticationFailure($request, $exception)
        );
    }

    public function testStartsAnAuthenticationRequest(): void
    {
        /** @var Request&Stub $request */
        $request = $this->createStub(Request::class);

        /** @var AuthenticationException&MockObject $exception */
        $exception = $this->createMock(AuthenticationException::class);

        $exception
            ->expects($this->once())
            ->method('getMessageKey')
            ->willReturn('Testing Failure');

        $response = $this->refreshTokenAuthenticator->start($request, $exception);
        $this->assertInstanceOf(RefreshAuthenticationFailureResponse::class, $response);
    }

    private function createExtractorGetRefreshTokenExpectation(Request $request, ?string $token): void
    {
        $this->extractor
            ->expects($this->once())
            ->method('getRefreshToken')
            ->with($request)
            ->willReturn($token);
    }

    private function createRefreshTokenManagerGetExpectation(string $token, ?RefreshTokenInterface $refreshToken): void
    {
        $this->refreshTokenManager
            ->expects($this->once())
            ->method('get')
            ->with($token)
            ->willReturn($refreshToken);
    }

    private function createRefreshTokenIsValidExpectation(MockObject $refreshToken, bool $isValid): void
    {
        $refreshToken
            ->expects($this->once())
            ->method('isValid')
            ->willReturn($isValid);
    }

    private function createRefreshTokenGetUsernameExpectation(MockObject $refreshToken, string $username): void
    {
        $refreshToken
            ->expects($this->once())
            ->method('getUsername')
            ->willReturn($username);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function appendOptionsOnRefreshTokenAuthenticator(array $options): void
    {
        $reflector = new ReflectionClass(RefreshTokenAuthenticator::class);
        $property = $reflector->getProperty('options');

        /** @var array<string, mixed> $current */
        $current = $property->getValue($this->refreshTokenAuthenticator);

        $property->setValue($this->refreshTokenAuthenticator, array_merge($current, $options));
    }

    private function createUserPassport(string $userIdentifier, UserInterface $user): SelfValidatingPassport
    {
        return new SelfValidatingPassport(
            new UserBadge(
                $userIdentifier,
                static fn (string $userIdentifier): UserInterface => $user
            )
        );
    }
}
