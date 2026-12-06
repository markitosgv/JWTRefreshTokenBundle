<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Gesdinet\JWTRefreshTokenBundle\Scheduler\ClearExpiredRefreshTokensHandler;
use Gesdinet\JWTRefreshTokenBundle\Scheduler\RefreshTokenCleanupScheduleProvider;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $vendor = 'gesdinet_jwt_refresh_token';

    $services->set($vendor.'.scheduler.clear_expired_handler')
        ->class(ClearExpiredRefreshTokensHandler::class)
        ->args([
            service($vendor.'.refresh_token_manager'),
            param($vendor.'.default_invalid_batch_size'),
        ])
        ->tag('messenger.message_handler');

    $services->set($vendor.'.scheduler.cleanup_provider')
        ->class(RefreshTokenCleanupScheduleProvider::class)
        ->args([
            param($vendor.'.cleanup_schedule.frequency'),
            param($vendor.'.cleanup_schedule.direct'),
        ])
        ->tag('scheduler.schedule_provider', ['name' => 'gesdinet_jwt_refresh_token']);
};
