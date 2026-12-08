<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->renderable(function (HttpException $exception, Request $request) {
            if ($exception->getPrevious() instanceof TokenMismatchException
                && $request->routeIs('login.store')
                && ! $request->expectsJson()) {
                return redirect()->route('login', [], 303)
                    ->withErrors(['login' => 'Your sign-in form expired. Enter your details again.']);
            }
        });
    }
}
