<?php

namespace App\Modules\Admin\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Services\JwtAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function __construct(
        private readonly JwtAuthService $authService,
    ) {}

    public function index(): JsonResponse
    {
        $users = User::with('roles:id,name')->orderByDesc('id')->paginate(25);

        return response()->json($users);
    }

    /**
     * Update a user's roles and immediately revoke all active refresh/access tokens.
     */
    public function syncRoles(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'roles' => ['required', 'array'],
            'roles.*' => ['string'],
        ]);

        $user = User::findOrFail($userId);
        $user->syncRoles($validated['roles']);

        // Instant security cutoff: demoted/modified user must re-authenticate with fresh claims
        $this->authService->revokeAllUserSessions($user);

        return response()->json([
            'message' => 'Roles updated and all active sessions revoked immediately.',
            'user' => $this->authService->formatUser($user->fresh()),
        ]);
    }

    /**
     * Ban or unban a user with immediate Redis/DB session revocation.
     */
    public function setBanned(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'is_banned' => ['required', 'boolean'],
        ]);

        $user = User::findOrFail($userId);
        $user->update(['is_banned' => (bool) $validated['is_banned']]);

        $this->authService->revokeAllUserSessions($user);

        return response()->json([
            'message' => $user->is_banned ? 'User banned and all sessions revoked.' : 'User unbanned.',
            'user' => $this->authService->formatUser($user->fresh()),
        ]);
    }
}
