<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    /**
     * Ambil daftar notifikasi milik user yang sedang login
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $perPage = min(max((int) $request->query('per_page', 10), 5), 50);
        $filter = $request->query('filter', 'all');

        $query = match ($filter) {
            'unread' => $user->unreadNotifications(),
            'read'   => $user->readNotifications(),
            default  => $user->notifications(),
        };

        $notifications = $query->paginate($perPage);
        $unreadCount = $user->unreadNotifications()->count();
        $totalCount = $user->notifications()->count();

        return response()->json([
            'success'      => true,
            'unread_count' => $unreadCount,
            'total_count'  => $totalCount,
            'data'         => $notifications,
        ]);
    }

    /**
     * Tandai SATU notifikasi sebagai "sudah dibaca"
     */
    public function markAsRead(Request $request, $id)
    {
        $user = $request->user();

        $notification = $user->notifications()->where('id', $id)->first();

        if (! $notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notifikasi tidak ditemukan',
            ], 404);
        }

        $notification->markAsRead();

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi ditandai sudah dibaca',
        ]);
    }

    /**
     * Tandai SEMUA notifikasi user sebagai "sudah dibaca"
     */
    public function markAllAsRead(Request $request)
    {
        $user = $request->user();

        $user->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Semua notifikasi ditandai sudah dibaca',
        ]);
    }

    /**
     * Hapus SATU notifikasi milik user
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();

        $notification = $user->notifications()->where('id', $id)->first();

        if (! $notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notifikasi tidak ditemukan',
            ], 404);
        }

        $notification->delete();

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi berhasil dihapus',
        ]);
    }

    /**
     * Hapus SEMUA notifikasi milik user (atau hanya yang sudah dibaca jika ?only_read=1)
     */
    public function destroyAll(Request $request)
    {
        $user = $request->user();
        $onlyRead = filter_var($request->query('only_read', false), FILTER_VALIDATE_BOOLEAN);

        if ($onlyRead) {
            $deleted = $user->readNotifications()->delete();

            return response()->json([
                'success' => true,
                'message' => "{$deleted} notifikasi yang sudah dibaca berhasil dihapus",
            ]);
        }

        $deleted = $user->notifications()->delete();

        return response()->json([
            'success' => true,
            'message' => "{$deleted} notifikasi berhasil dihapus",
        ]);
    }
}
