<?php

declare(strict_types=1);

namespace App\Services\Api\V2;

use Illuminate\Http\JsonResponse;

final class ApiV2Errors
{
    /** Add machine-readable fields without replacing the original error message. */
    public static function decorate(JsonResponse $response): void
    {
        $data = $response->getData(true);
        $status = $response->getStatusCode();
        $message = $data['error'] ?? $data['message'] ?? 'Request failed';
        $code = match ($status) {
            400 => match (true) {
                str_contains(strtolower($message), 'cursor') => 'invalid_cursor',
                str_starts_with($message, 'Missing parameter'), str_starts_with($message, 'Specify ') => 'missing_parameter',
                default => 'invalid_parameter',
            },
            401 => 'invalid_credentials',
            403 => $message === 'Account suspended' ? 'account_disabled' : 'insufficient_privileges',
            404 => str_contains(strtolower($message), 'nzb') ? 'nzb_not_found' : 'release_not_found',
            409 => 'duplicate_nzb',
            413 => 'request_too_large',
            415 => 'unsupported_media_type',
            429 => match (true) {
                $response->headers->has('X-RateLimit-Remaining') && isset($data['retry_after']) => 'rate_limit_exceeded',
                str_contains(strtolower($message), 'download') => 'download_limit_reached',
                str_contains($message, 'concurrent') => 'concurrent_requests',
                default => 'request_limit_reached',
            },
            503 => 'search_unavailable',
            default => 'request_failed',
        };
        $data += ['error' => $message, 'status' => $status, 'code' => $code, 'retryable' => in_array($status, [429, 503], true)];
        // The shared throttle also serves v1 and emits retry_after.
        unset($data['retry_after']);
        if ($response->headers->has('Retry-After')) {
            $data['retryAfter'] = (int) $response->headers->get('Retry-After');
        }
        $response->setData($data);
    }
}
