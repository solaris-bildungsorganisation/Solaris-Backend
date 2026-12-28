<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AUTH-09 (FR-AUTH-011) — verified.api: يحمي المسارات التي تتطلب بريدًا مفعّلًا.
 *
 * ⚠️ جاهز فقط في هذه المرحلة: مسجّل باسم verified.api وغير مفروض على أي مسار.
 * قرار فرضه على مسارات قائمة يعود للفريق في مهمة لاحقة (لكي لا يكسر عملاء
 * التسجيل الحاليين قبل إتمام تفعيل البريد لديهم).
 */
class EnsureEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->email_verified_at === null) {
            return response()->json([
                'message' => 'هذه الميزة تتطلب حسابًا مفعّل البريد.',
            ], 403);
        }

        return $next($request);
    }
}
