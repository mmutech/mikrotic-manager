<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = (int) $request->integer('per_page', 20);
        $perPage = min(max($perPage, 1), 50);

        $notifications = $user->notifications()->latest()->paginate($perPage);

        $data = $notifications->getCollection()
            ->map(fn (DatabaseNotification $notification): array => $this->serialize($notification))
            ->all();

        return $this->json($data, meta: [
            'current_page' => $notifications->currentPage(),
            'last_page' => $notifications->lastPage(),
            'per_page' => $notifications->perPage(),
            'total' => $notifications->total(),
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->json(['count' => $user->unreadNotifications()->count()]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $user->forceFill(['notifications_enabled' => (bool) $validated['enabled']])->save();

        return $this->json(
            ['notifications_enabled' => (bool) $user->notifications_enabled],
            $user->notifications_enabled ? 'Notifications enabled.' : 'Notifications disabled.',
        );
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        /** @var DatabaseNotification $record */
        $record = $user->notifications()->whereKey($notification)->firstOrFail();
        $record->markAsRead();

        return $this->json($this->serialize($record->refresh()), 'Notification marked as read.');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $count = $user->unreadNotifications()->count();
        $user->unreadNotifications()->update(['read_at' => now()]);

        return $this->json(['updated' => $count], 'All notifications marked as read.', SymfonyResponse::HTTP_OK);
    }

    /** @return array<string, mixed> */
    private function serialize(DatabaseNotification $notification): array
    {
        $data = is_array($notification->data) ? $notification->data : [];

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $data['title'] ?? null,
            'body' => $data['body'] ?? null,
            'kind' => $data['kind'] ?? 'general',
            'screen' => $data['screen'] ?? null,
            'data' => $data,
            'read_at' => $notification->read_at?->toIso8601String(),
            'is_read' => $notification->read_at !== null,
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
