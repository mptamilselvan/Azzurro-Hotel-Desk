<?php

namespace App\Providers;

use App\Services\Hotel\HotelApiClient;
use App\Services\Hotel\HotelRunner;
use App\Services\Hotel\MessageResponder;
use App\Services\Hotel\NoticeHandler;
use App\Services\Hotel\RoomAssigner;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(HotelApiClient::class, fn () => new HotelApiClient);
        $this->app->singleton(RoomAssigner::class);
        $this->app->singleton(MessageResponder::class);
        $this->app->singleton(NoticeHandler::class);
        $this->app->singleton(HotelRunner::class);
    }

    public function boot(): void
    {
        //
    }
}
