<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserSessionResource;
use App\Models\UserSession;
use App\Services\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

class SessionController extends Controller
{

    #[OA\Get(
        path: '/v1/me/sessions',
        summary: 'List my active sessions',
        tags: ['Me - Sessions'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AcceptLanguage')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'My active sessions',
                content: new OA\JsonContent(example: ['data' => [[
                    'id' => 12,
                    'ip_address' => '203.0.113.7',
                    'user_agent' => 'Mozilla/5.0',
                    'last_activity_at' => '2026-12-22T10:15:00Z',
                    'is_current' => true,
                ]]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
        ],
    )]




    public function index(Request $request)
    {
        Gate::authorize('viewAny', UserSession::class);

        $sessions = $request->user()->sessions()
            ->active()
            ->latest('last_activity_at')
            ->get();

        return UserSessionResource::collection($sessions);
    }



    #[OA\Delete(
        path: '/v1/me/sessions/{session}',
        summary: 'Revoke one of my sessions',
        tags: ['Me - Sessions'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'session', in: 'path', required: true, schema: new OA\Schema(type: 'integer'), example: 12),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Session revoked'),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
            new OA\Response(ref: '#/components/responses/NotFound', response: 404),
        ],
    )]




    public function destroy(Request $request, UserSession $session, SessionService $service)
    {
        Gate::authorize('revoke', $session);

        $service->revoke($session, $request->user(), 'logout');

        return response()->noContent();
    }


    #[OA\Delete(
        path: '/v1/me/sessions/others',
        summary: 'Revoke all my sessions except the current one',
        tags: ['Me - Sessions'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AcceptLanguage')],
        responses: [
            new OA\Response(response: 204, description: 'Other sessions revoked'),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
        ],
    )]


    public function destroyOthers(Request $request, SessionService $service)
    {
        Gate::authorize('revokeOthers', UserSession::class);

        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;
        $current = $user->sessions()
            ->where('personal_access_token_id', $currentTokenId)
            ->first();

        $service->revokeAllExcept($user, $current, $user, 'logout');

        return response()->noContent();
    }
}
