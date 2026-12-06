<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Gesdinet\JWTRefreshTokenBundle\DataCollector\RefreshTokenDataCollector;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $vendor = 'gesdinet_jwt_refresh_token';

    $services->set($vendor.'.data_collector')
        ->class(RefreshTokenDataCollector::class)
        ->args([
            param($vendor.'.profiler.backend'),
            param($vendor.'.profiler.config'),
        ])
        ->tag('data_collector', [
            'template' => '@GesdinetJWTRefreshToken/Collector/refresh_token.html.twig',
            'id' => 'gesdinet_jwt_refresh_token',
        ])
        ->tag('kernel.event_subscriber');
};
