<?php

use App\Http\Controllers\LeaveAccrualService;
use App\Http\Middleware\CheckLevel;
use App\Http\Middleware\EnsureApiPasswordChanged;
use App\Http\Middleware\ForceChangePassword;
use App\Http\Middleware\FrontendMenuAccessMiddleware;
use App\Http\Middleware\FullHrAccessMiddleware;
use App\Http\Middleware\PayrollAccessMiddleware;
use App\Http\Middleware\PermissionMiddleware;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'level' => CheckLevel::class,
            'force.password' => ForceChangePassword::class,
            'hr.full' => FullHrAccessMiddleware::class,
            'payroll.access' => PayrollAccessMiddleware::class,
            'frontend.menu' => FrontendMenuAccessMiddleware::class,
            'password.changed.api' => EnsureApiPasswordChanged::class,
        ]);
    })
    ->withCommands([
        \App\Console\Commands\AutoRejectExpiredLeave::class,
        \App\Console\Commands\CleanupCancelledAttendanceCorrections::class,
    ])
    ->withSchedule(function ($schedule) {
        $schedule->command('leave:auto-reject')
            ->dailyAt('00:05');
        $schedule->command('app:auto-reject-expired-public-holiday')
            ->dailyAt('00:05');
        $schedule->call(function () {
            $users = User::with('karyawan')->get();

            foreach ($users as $user) {
                app(LeaveAccrualService::class)->generateMonthly($user);
            }
        })->dailyAt('00:10');
    })
    // ->withSchedule(function ($schedule) {
    //     $schedule->command('leave:auto-reject')->everyMinute();
    // })

    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
