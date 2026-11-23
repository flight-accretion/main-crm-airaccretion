<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class VerifyOperationsWhatCrmWebhook
{
    public function handle(Request $request, Closure $next)
    {
        $expected = trim((string) config(
            'operations_whatcrm.webhook_token'
        ));

        if ($expected === '') {
            return response()->json([
                'success' => false,
                'message' => 'Operations webhook unavailable.',
            ], 503);
        }

        $received = trim((string) (
            $request->header('token')
            ?: $request->header('X-WhatCRM-Token')
            ?: $request->bearerToken()
            ?: ''
        ));

        if (
            $received === ''
            || !hash_equals($expected, $received)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized webhook.',
            ], 401);
        }

        return $next($request);
    }
}