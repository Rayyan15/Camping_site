<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The newest unread panel notification of the signed-in user, polled by the panel to ring a sound.
 * Each role only ever receives its own notifications, so the sound follows role access by itself.
 */
class NotificationPulseController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $latest = $request->user()->unreadNotifications()->latest()->first();

        return response()->json($latest === null ? null : [
            'id' => $latest->id,
            'title' => $latest->data['title'] ?? 'Notifikasi baru',
            'body' => strip_tags((string) ($latest->data['body'] ?? '')),
        ]);
    }
}
