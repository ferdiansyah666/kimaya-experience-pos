<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '127.0.0.1');   // tunnel/nginx di mesin yang sama meneruskan HTTPS; bukan '*' supaya header palsu dari luar tidak dipercaya
        $middleware->web(append: [\App\Http\Middleware\HandleInertiaRequests::class, \App\Http\Middleware\EtalaseHost::class]);
        // harus jalan sebelum 'auth': di domain order halaman staf dijawab 404, bukan dialihkan ke /masuk
        $middleware->prependToPriorityList(before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, prepend: \App\Http\Middleware\EtalaseHost::class);
        $middleware->preventRequestForgery(except: ['moota/webhook']);   // dipanggil server Moota, disahkan lewat tanda tangan HMAC
        $middleware->alias(['akses' => \App\Http\Middleware\Akses::class, 'member' => \App\Http\Middleware\MemberLogin::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // abort(422, 'pesan') dari aksi Inertia (klik tombol): pesannya tampil di layar lewat errors.aksi, bukan halaman "Oops" mentah
        $exceptions->render(fn (HttpException $e, Request $request) => $request->header('X-Inertia') && $e->getStatusCode() === 422
            ? back()->withErrors(['aksi' => $e->getMessage()])
            : null);
    })->create();
