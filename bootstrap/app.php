<?php

use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\EnsureMfaConfirmed;
use App\Http\Middleware\EnsureSessionIsValid;
use App\Http\Middleware\ResolveAccessScope;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();

        // R05-05: الوسطاء الموثوقون يُقرؤون من config/trustedproxy.php (env() هنا يسبق تحميل .env).
        $middleware->alias([
            'session.valid' => EnsureSessionIsValid::class,
            'mfa.confirmed' => EnsureMfaConfirmed::class,
            'scope.resolve' => ResolveAccessScope::class,
            // AUTH-09: مسجّل فقط — غير مفروض على أي مسار في هذه المرحلة.
            'verified.api' => EnsureEmailIsVerified::class,
        ]);

        // B4: كل طلب API يضبط نطاق الصلاحيات (العام افتراضيًا أو active_scope_id من الجلسة).
        // الأولوية تضمن تشغيله بعد auth:sanctum حتى يكون المستخدم معروفًا.
        $middleware->api(append: [ResolveAccessScope::class]);
        $middleware->append(SecurityHeaders::class);
        $middleware->appendToPriorityList(AuthenticatesRequests::class, ResolveAccessScope::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
