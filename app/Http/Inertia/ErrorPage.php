<?php

declare(strict_types=1);

namespace App\Http\Inertia;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ErrorPage
{
    public static function render(Request $request, int $status): Response
    {
        return Inertia::render('Error', ['status' => $status])
            ->toResponse($request)
            ->setStatusCode($status);
    }

    public static function respond(Response $response, Throwable $exception, Request $request): Response
    {
        // Preserve API bodies, validation errors, redirects and the liveness probe.
        if ($request->expectsJson() || $request->is('api/*', 'up', 'healthz')
            || (! $response->isClientError() && ! $response->isServerError())
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return $response;
        }

        try {
            $page = self::render($request, $response->getStatusCode());
        } catch (Throwable) {
            // A broken asset manifest or application boot must not recurse into Inertia.
            return response('VisionLab is temporarily unavailable.', $response->getStatusCode(), [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        foreach (['Retry-After', 'Allow', 'WWW-Authenticate', 'X-RateLimit-Limit', 'X-RateLimit-Remaining'] as $header) {
            if ($response->headers->has($header)) {
                $page->headers->set($header, $response->headers->get($header));
            }
        }

        return $page;
    }
}
