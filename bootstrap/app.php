<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Request;
use Stancl\Tenancy\Exceptions\TenantCouldNotBeIdentifiedByRequestDataException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        web: __DIR__.'/../routes/web.php',
        // universal API
        api: __DIR__.'/../routes/api.universal.php',
        apiPrefix: '',
        // per-instance (multi-tenant) API is loaded using TenancyServiceProvider.php
        //   basically, routes/tenant/api/v2/aula.php
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // run CORS before everything else
        $middleware->prepend(HandleCors::class);

        $middleware->trustProxies(at: [
            '172.0.0.0/8',
            '192.168.0.0/16',
            '10.0.0.0/8',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (TenantCouldNotBeIdentifiedByRequestDataException $e, Request $request) {
            return response()->json(['message' => 'Tenant not set'], 404);
        });
    })->create();
