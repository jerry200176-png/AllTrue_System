<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public const HOME = '/';

    public function boot(): void
    {
        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            // #6223 AI connector (OAuth + /mcp), before the SPA catch-all below.
            Route::group([], base_path('routes/mcp.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
