<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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
        $this->reportable(function (Throwable $e) {
            //
        });
    }

    public function render($request, Throwable $exception)
    {
        $response = parent::render($request, $exception);

        if ($response->getStatusCode() < 500) {
            return $response;
        }

        $reference = Str::upper(Str::random(10));

        Log::error('Request could not be completed.', [
            'reference' => $reference,
            'exception' => $exception::class,
            'path' => $request->path(),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'We could not complete that request. Please check your activity before trying again.',
                'reference' => $reference,
            ], $response->getStatusCode());
        }

        return response()->view('errors.unexpected', [
            'reference' => $reference,
        ], $response->getStatusCode());
    }
}
