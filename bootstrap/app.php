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
        // worker sondea la cola cada segundo durante 55 s y luego sale, así un
        // pedido se recoge en pocos segundos sin proceso permanente.
        $schedule->command('queue:work', [
            '--queue' => 'exports',
            '--sleep' => 1,
            '--max-time' => 55,
            '--tries' => 3,
            '--timeout' => 90,
        ])->everyMinute()->withoutOverlapping();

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
