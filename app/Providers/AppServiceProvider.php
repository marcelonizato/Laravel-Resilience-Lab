<?php

namespace App\Providers;

use App\Integrations\Clients\SimulatorGateway;
use App\Integrations\Contracts\NotificationGateway;
use App\Integrations\Contracts\PaymentGateway;
use App\Integrations\Contracts\ShippingGateway;
use App\Support\Resilience\PhpRandomInteger;
use App\Support\Resilience\RandomInteger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RandomInteger::class, PhpRandomInteger::class);
        $this->app->singleton(SimulatorGateway::class);
        $this->app->singleton(PaymentGateway::class, fn (Application $app): SimulatorGateway => $app->make(SimulatorGateway::class));
        $this->app->singleton(ShippingGateway::class, fn (Application $app): SimulatorGateway => $app->make(SimulatorGateway::class));
        $this->app->singleton(NotificationGateway::class, fn (Application $app): SimulatorGateway => $app->make(SimulatorGateway::class));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
