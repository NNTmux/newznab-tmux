<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Expected invitation rule failures with messages safe to show the sender. */
final class InvitationException extends RuntimeException
{
    public static function userMessage(Throwable $exception): string
    {
        if ($exception instanceof self) {
            return $exception->getMessage();
        }

        if ($exception instanceof ValidationException || $exception instanceof AuthorizationException
            || $exception instanceof ModelNotFoundException || $exception instanceof HttpExceptionInterface) {
            throw $exception;
        }

        Log::error('Invitation operation failed.', [
            'route' => request()->route()?->getName(),
            'user_id' => Auth::id(),
            'exception' => $exception::class,
        ]);

        return 'Unable to process the invitation. Please try again later.';
    }
}
