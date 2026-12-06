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

namespace Gesdinet\JWTRefreshTokenBundle\DependencyInjection;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use Doctrine\ODM\MongoDB\DocumentManager;
use Doctrine\ORM\EntityManager;
use Gesdinet\JWTRefreshTokenBundle\Request\Extractor\ExtractorInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpKernel\DependencyInjection\ConfigurableExtension;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * @internal
 *
 * @phpstan-type MergedConfig array{ttl: int, ttl_update: bool, block_jwts_on_revocation: array{enabled: bool, cache: string, ttl: int, user_claim: string}, rate_limiter: array{enabled: bool, limiter: string, key: string}, reuse_detection: array{enabled: bool, cache: string, ttl: int}, cleanup_schedule: array{enabled: bool, frequency: string|int, direct: bool}, max_session_lifetime: int|null, max_tokens_per_user: int|null, single_use: bool, single_use_ttl_update: bool, token_parameter_name: string, cookie?: array<string, mixed>, return_expiration: bool, return_expiration_parameter_name: string, refresh_token_class: class-string<\Gesdinet\JWTRefreshTokenBundle\Model\RefreshTokenInterface>, default_invalid_batch_size: int, refresh_token_manager: string|null, cache_pool: string|null, api_platform: array{enabled: bool}, block_previous_jwt: bool, hash_tokens: array{enabled: bool, accept_stored_in_the_clear: bool}, object_manager: string|null, dbal_connection: string|null, dbal_table_name: string, dbal_auto_create_table: bool, dbal_columns: array<string, array{name: string, type: string}>}
 */
final class GesdinetJWTRefreshTokenExtension extends ConfigurableExtension
{
    /**
     * @param MergedConfig $mergedConfig
     *
     * @phpstan-ignore method.childParameterType
     */
    #[\Override]
    protected function loadInternal(array $mergedConfig, ContainerBuilder $container): void
    {
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.php');

        $container->registerForAutoconfiguration(ExtractorInterface::class)->addTag('gesdinet_jwt_refresh_token.request_extractor');

        $this->registerBaseParameters($container, $mergedConfig);
        $this->configureSecurityFeatures($container, $loader, $mergedConfig);
        $this->configureCleanupSchedule($container, $loader, $mergedConfig);
        $this->configureApiPlatform($container, $loader, $mergedConfig);
        $this->configureProfiler($container, $loader, $mergedConfig);
        $this->configurePersistence($container, $loader, $mergedConfig);
    }

    /**
     * @param MergedConfig $mergedConfig
     */
    private function registerBaseParameters(ContainerBuilder $container, array $mergedConfig): void
    {
        $container->setParameter('gesdinet_jwt_refresh_token.ttl', $mergedConfig['ttl']);
        $container->setParameter('gesdinet_jwt_refresh_token.ttl_update', $mergedConfig['ttl_update']);
        $container->setParameter('gesdinet_jwt_refresh_token.max_tokens_per_user', $mergedConfig['max_tokens_per_user']);
        $container->setParameter('gesdinet_jwt_refresh_token.max_session_lifetime', $mergedConfig['max_session_lifetime']);
        $container->setParameter('gesdinet_jwt_refresh_token.single_use', $mergedConfig['single_use']);
        $container->setParameter('gesdinet_jwt_refresh_token.single_use_ttl_update', $mergedConfig['single_use_ttl_update']);
        $container->setParameter('gesdinet_jwt_refresh_token.token_parameter_name', $mergedConfig['token_parameter_name']);
        $container->setParameter('gesdinet_jwt_refresh_token.cookie', $mergedConfig['cookie'] ?? []);
        $container->setParameter('gesdinet_jwt_refresh_token.return_expiration', $mergedConfig['return_expiration']);
        $container->setParameter('gesdinet_jwt_refresh_token.return_expiration_parameter_name', $mergedConfig['return_expiration_parameter_name']);
        $container->setParameter('gesdinet_jwt_refresh_token.refresh_token.class', $mergedConfig['refresh_token_class']);
        $container->setParameter('gesdinet_jwt_refresh_token.default_invalid_batch_size', $mergedConfig['default_invalid_batch_size']);

        // Filled in by the authenticator factory, one entry per firewall that configures it. The
        // bundle is usable without one on any firewall, so it has to exist either way — and the
        // factory may have run first, in which case what it recorded stays
        if (!$container->hasParameter('gesdinet_jwt_refresh_token.firewall_options')) {
            $container->setParameter('gesdinet_jwt_refresh_token.firewall_options', []);
        }

        if (!$container->hasParameter('gesdinet_jwt_refresh_token.check_paths')) {
            $container->setParameter('gesdinet_jwt_refresh_token.check_paths', []);
        }

        $container->setParameter('gesdinet_jwt_refresh_token.doctor.config', [
            'single_use' => $mergedConfig['single_use'],
            'hash_tokens' => $mergedConfig['hash_tokens']['enabled'],
            'accept_stored_in_the_clear' => $mergedConfig['hash_tokens']['accept_stored_in_the_clear'],
            'reuse_detection' => $mergedConfig['reuse_detection']['enabled'],
            'rate_limiter' => $mergedConfig['rate_limiter']['enabled'],
            'dbal_auto_create_table' => $mergedConfig['dbal_auto_create_table'],
            'cookie_enabled' => true === ($mergedConfig['cookie']['enabled'] ?? false),
            'cookie_secure' => true === ($mergedConfig['cookie']['secure'] ?? true),
        ]);
    }

    /**
     * @param MergedConfig $mergedConfig
     */
    private function configureSecurityFeatures(ContainerBuilder $container, PhpFileLoader $loader, array $mergedConfig): void
    {
        if ($mergedConfig['block_previous_jwt']) {
            $loader->load('block_previous_jwt.php');
        }

        if ($mergedConfig['hash_tokens']['enabled']) {
            $container->setParameter('gesdinet_jwt_refresh_token.hash_tokens.accept_stored_in_the_clear', $mergedConfig['hash_tokens']['accept_stored_in_the_clear']);
            $loader->load('hashed_manager.php');
        }

        if ($mergedConfig['block_jwts_on_revocation']['enabled']) {
            $container->setAlias('gesdinet_jwt_refresh_token.block_jwts_on_revocation.cache', $mergedConfig['block_jwts_on_revocation']['cache']);
            $container->setParameter('gesdinet_jwt_refresh_token.block_jwts_on_revocation.ttl', $mergedConfig['block_jwts_on_revocation']['ttl']);
            $container->setParameter('gesdinet_jwt_refresh_token.block_jwts_on_revocation.user_claim', $mergedConfig['block_jwts_on_revocation']['user_claim']);
            $loader->load('block_jwts_on_revocation.php');
        }

        if ($mergedConfig['rate_limiter']['enabled']) {
            // @codeCoverageIgnoreStart
            // symfony/rate-limiter is a development dependency of this bundle, so the interface is
            // always there while the tests run and this branch cannot be reached from them. Taking
            // it out of the test environment to exercise one throw would cost the RefreshRateLimiter
            // tests, which are worth more.
            if (!interface_exists(RateLimiterFactoryInterface::class)) {
                throw new RuntimeException('The "rate_limiter" option needs the Symfony RateLimiter component. Try running "composer require symfony/rate-limiter".');
            }
            // @codeCoverageIgnoreEnd

            $container->setAlias('gesdinet_jwt_refresh_token.rate_limiter.limiter', $mergedConfig['rate_limiter']['limiter']);
            $container->setParameter('gesdinet_jwt_refresh_token.rate_limiter.key', $mergedConfig['rate_limiter']['key']);
            $loader->load('rate_limiter.php');
        }

        if ($mergedConfig['reuse_detection']['enabled']) {
            if (!$mergedConfig['single_use']) {
                // Without single_use a token is not spent when it is used, so it is never recorded
                // and nothing is ever recognised. Turning this on would cost a cache round trip per
                // failed refresh and detect nothing, while reading in configuration as protection
                throw new InvalidConfigurationException('The "reuse_detection" option needs "single_use" to be true. Without it a refresh token is not replaced when it is used, so there is no spent token for a reuse to be recognised against.');
            }

            $container->setAlias('gesdinet_jwt_refresh_token.reuse_detection.cache', $mergedConfig['reuse_detection']['cache']);
            $container->setParameter('gesdinet_jwt_refresh_token.reuse_detection.ttl', $mergedConfig['reuse_detection']['ttl']);
            $loader->load('reuse_detection.php');
        }
    }

    /**
     * @param MergedConfig $mergedConfig
     */
    private function configureCleanupSchedule(ContainerBuilder $container, PhpFileLoader $loader, array $mergedConfig): void
    {
        if (!$mergedConfig['cleanup_schedule']['enabled']) {
            return;
        }

        // @codeCoverageIgnoreStart
        if (!interface_exists(ScheduleProviderInterface::class)) {
            throw new RuntimeException('The "cleanup_schedule" option needs the Symfony Scheduler component. Try running "composer require symfony/scheduler".');
        }
        // @codeCoverageIgnoreEnd

        $container->setParameter('gesdinet_jwt_refresh_token.cleanup_schedule.frequency', $mergedConfig['cleanup_schedule']['frequency']);
        $container->setParameter('gesdinet_jwt_refresh_token.cleanup_schedule.direct', $mergedConfig['cleanup_schedule']['direct']);

        $loader->load('cleanup_schedule.php');
    }

    /**
     * @param MergedConfig $mergedConfig
     */
    private function configureApiPlatform(ContainerBuilder $container, PhpFileLoader $loader, array $mergedConfig): void
    {
        if (!$mergedConfig['api_platform']['enabled']) {
            return;
        }

        // @codeCoverageIgnoreStart
        // api-platform/openapi is a development dependency of this bundle, so the interface is
        // always there while the tests run and this branch cannot be reached from them. Taking
        // it out of the test environment to exercise one throw would cost the OpenApiFactory
        // tests, which are worth more.
        if (!interface_exists(OpenApiFactoryInterface::class)) {
            throw new RuntimeException('API Platform cannot be detected. Try running "composer require api-platform/core".');
        }
        // @codeCoverageIgnoreEnd

        $container->setParameter('gesdinet_jwt_refresh_token.rate_limiter.enabled', $mergedConfig['rate_limiter']['enabled']);

        $loader->load('api_platform.php');
    }

    /**
     * @param MergedConfig $mergedConfig
     */
    private function configureProfiler(ContainerBuilder $container, PhpFileLoader $loader, array $mergedConfig): void
    {
        if (!$container->hasParameter('kernel.debug') || true !== $container->getParameter('kernel.debug')) {
            return;
        }

        $backend = match (true) {
            null !== $mergedConfig['refresh_token_manager'] => 'custom',
            null !== $mergedConfig['cache_pool'] => 'cache',
            null !== $mergedConfig['dbal_connection'] => 'dbal',
            default => 'doctrine',
        };

        $container->setParameter('gesdinet_jwt_refresh_token.profiler.backend', $backend);
        $container->setParameter('gesdinet_jwt_refresh_token.profiler.config', [
            'ttl' => $mergedConfig['ttl'],
            'single_use' => $mergedConfig['single_use'],
            'hash_tokens' => $mergedConfig['hash_tokens']['enabled'],
            'reuse_detection' => $mergedConfig['reuse_detection']['enabled'],
            'rate_limiter' => $mergedConfig['rate_limiter']['enabled'],
            'block_previous_jwt' => $mergedConfig['block_previous_jwt'],
            'block_jwts_on_revocation' => $mergedConfig['block_jwts_on_revocation']['enabled'],
            'cookie' => true === ($mergedConfig['cookie']['enabled'] ?? false),
        ]);

        $loader->load('profiler.php');
    }

    /**
     * @param MergedConfig $mergedConfig
     */
    private function configurePersistence(ContainerBuilder $container, PhpFileLoader $loader, array $mergedConfig): void
    {
        if (null !== $mergedConfig['refresh_token_manager']) {
            // Nothing Doctrine is loaded, so the bundle runs on storage it knows nothing about
            $container->setAlias('gesdinet_jwt_refresh_token.refresh_token_manager', $mergedConfig['refresh_token_manager'])
                ->setPublic(true);
        } elseif (null !== $mergedConfig['cache_pool']) {
            $container->setAlias('gesdinet_jwt_refresh_token.cache_pool', $mergedConfig['cache_pool']);
            $loader->load('cache_services.php');
        } elseif (null !== $mergedConfig['dbal_connection']) {
            $this->configureDBALManager($container, $mergedConfig);
            $loader->load('dbal_services.php');
        } else {
            $this->configureObjectManager($container, $mergedConfig['object_manager']);
            $loader->load('om_services.php');
        }
    }

    /**
     * Trailing `...` because what arrives is the whole merged configuration, of which this reads
     * four keys. A sealed shape would be a promise that nothing else is in the array, which is not
     * true and which both analysers are right to object to.
     *
     * @param array{dbal_connection: string, dbal_table_name: string, dbal_auto_create_table: bool, dbal_columns: array<string, array{name: string, type: string}>, ...} $config
     */
    private function configureDBALManager(ContainerBuilder $container, array $config): void
    {
        $container->setAlias('gesdinet_jwt_refresh_token.dbal.connection', $config['dbal_connection']);

        $container->setParameter('gesdinet_jwt_refresh_token.dbal.connection', $config['dbal_connection']);
        $container->setParameter('gesdinet_jwt_refresh_token.dbal.table_name', $config['dbal_table_name']);
        $container->setParameter('gesdinet_jwt_refresh_token.dbal.auto_create_table', $config['dbal_auto_create_table']);
        $container->setParameter('gesdinet_jwt_refresh_token.dbal.columns', $config['dbal_columns']);
    }

    /**
     * Takes the one value it reads rather than the whole configuration, which is both what it wants
     * and what stops the array shape being a claim about keys it never looks at.
     */
    private function configureObjectManager(ContainerBuilder $container, ?string $objectManager): void
    {
        if (null !== $objectManager) {
            $container->setAlias('gesdinet_jwt_refresh_token.object_manager', $objectManager);
            // @codeCoverageIgnoreStart
            // willBeAvailable() asks whether a package is a runtime dependency of something
            // installed, and names doctrine-bundle and mongodb-odm-bundle as the packages that
            // would make it so. Neither is a dependency here — the tests build entity and document
            // managers directly — so both of these are false whatever is installed. Adding those
            // bundles to require-dev would pull a Symfony application's worth of packages to reach
            // two setAlias() calls.
        } elseif (ContainerBuilder::willBeAvailable('doctrine/orm', EntityManager::class, ['doctrine/doctrine-bundle'])) {
            $container->setAlias('gesdinet_jwt_refresh_token.object_manager', 'doctrine.orm.entity_manager');
        } elseif (ContainerBuilder::willBeAvailable('doctrine/mongodb-odm', DocumentManager::class, ['doctrine/mongodb-odm-bundle'])) {
            $container->setAlias('gesdinet_jwt_refresh_token.object_manager', 'doctrine_mongodb.odm.document_manager');
            // @codeCoverageIgnoreEnd
        } else {
            throw new RuntimeException('The "object_manager" node must be configured when neither "doctrine/orm" or "doctrine/mongodb-odm" are installed.');
        }
    }
}
