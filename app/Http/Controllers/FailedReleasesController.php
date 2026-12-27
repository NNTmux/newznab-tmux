<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Releases\AlternateReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class FailedReleasesController extends BasePageController
{
    public function failed(Request $request, AlternateReleaseService $alternates): Response|RedirectResponse
    {
        $guid = $request->input('guid');
        if (! is_string($guid) || trim($guid) === '') {
            return $this->failureResponse(400, 'Bad request, please supply all parameters!');
        }

        $user = $this->resolveUser($request);
        if ($user === null) {
            return $this->failureResponse(401, 'Unauthorised, wrong rss key!');
        }

        $alternateGuid = $alternates->reportAndFind($guid, $user->id);

        if ($alternateGuid === null) {
            return $this->failureResponse(404, 'No NZB found for alternate match!', 'No NZB found for alternate match.');
        }

        $locationParams = ['id' => $alternateGuid];
        if ($request->filled('api_token')) {
            $locationParams['r'] = $user->api_token;
        }

        // SABnzbd fetches this URL as an NZB. A 200 response would be parsed as the file.
        return redirect()->route('getnzb', $locationParams, 303, ['Cache-Control' => 'private, no-store']);
    }

    private function failureResponse(int $status, string $message, ?string $header = null): Response
    {
        return response($message, $status, [
            'Cache-Control' => 'private, no-store',
            'X-DNZB-RCode' => (string) $status,
            'X-DNZB-RText' => $header ?? $message,
        ]);
    }

    private function resolveUser(Request $request): ?User
    {
        if ($request->has('api_token')) {
            $token = $request->input('api_token');

            return is_string($token) && $token !== '' ? User::findVerifiedByApiToken($token) : null;
        }

        $sessionUser = $request->user();
        if ($request->isMethod('post') && $sessionUser instanceof User) {
            return $sessionUser;
        }

        return null;
    }
}
