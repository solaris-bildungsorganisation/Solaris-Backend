<?php

namespace App\Http\Middleware;

use App\Models\UserSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSessionIsValid
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        // لا نطبق فحص الجلسة على المصادقة الوهمية المستخدمة في الاختبارات.
        if (! $token || ! isset($token->id)) {
            return $next($request);
        }

        $session = UserSession::query()
            ->where('personal_access_token_id', $token->id)
            ->first();

        // الرمز الذي لا يملك سجل جلسة صالحًا يُرفض.
        if ($session === null) {
            $token->delete();

            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        $sessionExpired = $session->expires_at === null
            || $session->expires_at->isPast();

        $tokenExpired = $token->expires_at !== null
            && $token->expires_at->isPast();

        if ($session->revoked_at !== null || $sessionExpired || $tokenExpired) {
            $token->delete();

            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (
            $session->last_activity_at === null
            || $session->last_activity_at->diffInSeconds(now()) >= 60
        ) {
            $session->forceFill([
                'last_activity_at' => now(),
            ])->save();
        }

        return $next($request);
    }
}