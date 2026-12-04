<?php

declare(strict_types=1);

namespace Firith\Converse\GoogleChat;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Facades\Converse;

class GoogleChatServiceProvider extends ServiceProvider
{
    /**
     * Register the "google-chat" driver with Converse.
     */
    public function boot(): void
    {
        Converse::extend(GoogleChatDriver::DRIVER, function (Application $app, array $config): GoogleChatDriver {
            return new GoogleChatDriver($config);
        });
    }
}
