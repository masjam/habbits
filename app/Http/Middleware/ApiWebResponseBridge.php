<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiWebResponseBridge
{
    /**
     * Menjembatani controller web (Inertia / Redirect flash) agar mengembalikan JSON API standar
     * tanpa menduplikasi logika bisnis controller yang sudah ada.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->hasSession()) {
            $session = app('session')->driver('array');
            $session->start();
            $request->setLaravelSession($session);
        }

        $request->headers->set('X-Inertia', 'true');

        /** @var Response $response */
        $response = $next($request);

        if ($response instanceof JsonResponse && $response->headers->has('X-Inertia')) {
            $payload = $response->getData(true);
            $props = is_array($payload) ? ($payload['props'] ?? []) : [];
            if (isset($props['errors']) && empty($props['errors'])) {
                unset($props['errors']);
            }

            return response()->json([
                'success' => true,
                'message' => 'Data berhasil diambil.',
                'data'    => $props,
            ], 200);
        }

        if ($response instanceof RedirectResponse) {
            $session = $request->session();

            if ($session->has('errors')) {
                $errors = $session->get('errors')->getBag('default')->toArray();
                $firstMessage = collect($errors)->flatten()->first() ?? 'Validasi gagal.';

                return response()->json([
                    'success' => false,
                    'message' => $firstMessage,
                    'errors'  => $errors,
                ], 422);
            }

            if ($session->has('error')) {
                return response()->json([
                    'success' => false,
                    'message' => $session->get('error'),
                ], 422);
            }

            $message = $session->get('success')
                ?? $session->get('warning')
                ?? $session->get('info')
                ?? 'Operasi berhasil.';

            return response()->json([
                'success' => true,
                'message' => $message,
            ], 200);
        }

        return $response;
    }
}
