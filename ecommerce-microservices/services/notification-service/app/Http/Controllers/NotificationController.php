<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Shared\Exceptions\ServiceException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in person's own messages. Staff alerts (no user) never appear here. */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $userId = (int) $request->user()->id;

        $page = Notification::query()
            ->where('user_id', $userId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20), ['*'], 'page', (int) ($validated['page'] ?? 1));

        return response()->json([
            'data' => $page->getCollection()->map(fn (Notification $n) => $n->toApi())->values(),
            'unread_count' => $this->unreadCount($userId),
            'meta' => [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $notification = Notification::query()
            ->where('id', $id)
            ->where('user_id', (int) $request->user()->id)
            ->first() ?? throw ServiceException::notFound('Notification not found.');

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['data' => $notification->toApi()]);
    }

    public function readAll(Request $request): JsonResponse
    {
        Notification::query()
            ->where('user_id', (int) $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['unread_count' => 0]);
    }

    private function unreadCount(int $userId): int
    {
        return Notification::query()->where('user_id', $userId)->whereNull('read_at')->count();
    }
}
