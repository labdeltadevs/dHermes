<?php

use App\Http\Middleware\EnsureUserCanAccess;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // En hosting compartido el cron ejecuta `schedule:run` cada minuto. El
        // worker solo vive mientras haya trabajo o hasta 20 s de gracia con la
        // cola vacía, así un proceso muerto no bloquea la cola por 24 horas:
        // el mutex expira a los 5 minutos.
        $schedule->command('queue:work', [
            '--queue' => 'exports,default',
            '--sleep' => 1,
            '--stop-when-empty-for' => 20,
            '--max-time' => 50,
            '--tries' => 3,
            '--timeout' => 90,
        ])->everyMinute()->withoutOverlapping(5);

        $schedule->command('exports:recover')->everyTenMinutes()->withoutOverlapping(5);
        $schedule->command('exports:prune')->daily();
        $schedule->command('notifications:purge')->daily();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            ResolveTenant::class,
            EnsureUserCanAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
