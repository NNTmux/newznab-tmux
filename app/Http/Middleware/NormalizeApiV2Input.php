<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\V2\ApiV2Contract;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class NormalizeApiV2Input
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if ($bearer !== null && $request->has('api_token') && $request->input('api_token') !== $bearer) {
            return apiJsonError(201, 'Conflicting credentials');
        }

        $endpoint = $request->segment(3);
        if (isset(ApiV2Contract::SEARCHES[$endpoint])) {
            $aliases = ['query' => 'id'];
            if ($endpoint === 'tv') {
                $aliases['episode'] = 'ep';
            }
            foreach ($aliases as $alias => $name) {
                if (! $request->has($alias)) {
                    continue;
                }
                $value = $request->input($alias);
                if ($request->has($name) && $value !== $request->input($name)) {
                    return apiJsonError(201, "Conflicting parameters ($alias and $name)");
                }
                $request->merge([$name => $value]);
                $request->offsetUnset($alias);
                $request->query->remove($alias);
            }
        }

        return $next($request);
    }
}
