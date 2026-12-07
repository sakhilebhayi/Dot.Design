<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\JetstreamServiceProvider;
use App\Providers\StudioAiServiceProvider;
use App\Providers\StudioBackendServiceProvider;
use App\Providers\StudioBrandServiceProvider;
use App\Providers\StudioBusinessServiceProvider;
use App\Providers\StudioIntegrationsServiceProvider;
use Dot\Connect\DotConnectServiceProvider;
use Dot\SsoClient\DotSsoServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    JetstreamServiceProvider::class,
    StudioBusinessServiceProvider::class,
    StudioIntegrationsServiceProvider::class,
    StudioBackendServiceProvider::class,
    StudioAiServiceProvider::class,
    StudioBrandServiceProvider::class,
    DotSsoServiceProvider::class,
    DotConnectServiceProvider::class,
];
