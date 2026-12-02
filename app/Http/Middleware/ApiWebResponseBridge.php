<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;

class ApiWebResponseBridge
{
    /**
     * Menjembatani controller web (Inertia / Redirect flash / JSON raw) agar mengembalikan JSON API standar
     * termasuk menyelesaikan props Inertia::defer() pada request GET.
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

            if ($request->isMethod('GET') && !empty($payload['deferredProps']) && !empty($payload['component'])) {
                $deferredKeys = Arr::flatten($payload['deferredProps']);
                if (!empty($deferredKeys)) {
                    $partialReq = clone $request;
                    $partialReq->headers->set('X-Inertia', 'true');
                    $partialReq->headers->set('X-Inertia-Partial-Component', (string) $payload['component']);
                    $partialReq->headers->set('X-Inertia-Partial-Data', implode(',', $deferredKeys));
                    $partialResp = $next($partialReq);
                    if ($partialResp instanceof JsonResponse && $partialResp->headers->has('X-Inertia')) {
                        $partialPayload = $partialResp->getData(true);
                        $props = array_merge($props, $partialPayload['props'] ?? []);
                    }
                }
            }

            if (isset($props['errors']) && empty($props['errors'])) {
                unset($props['errors']);
            }

            return response()->json([
                'success' => true,
                'message' => 'Data berhasil diambil.',
                'data' => $props,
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
                    'errors' => $errors,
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

        if ($response instanceof JsonResponse) {
            $payload = $response->getData(true);
            if (is_array($payload) && !array_key_exists('success', $payload)) {
                $status = $response->getStatusCode();
                return response()->json([
                    'success' => $status >= 200 && $status < 300,
                    'message' => $status >= 200 && $status < 300 ? 'Data berhasil diambil.' : ($payload['message'] ?? 'Permintaan gagal.'),
                    'data' => $payload,
                ], $status);
            }
        }

        return $response;
    }
}
