<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function index(Request $request)
    {
        $rows = $request->user()->unreadNotifications();
        return response()->json([
            'count' => (clone $rows)->count(),
            'items' => $rows->limit(10)->get(['id', 'data', 'created_at']),
            'publicKey' => config('webpush.vapid.private_key') ? config('webpush.vapid.public_key') : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request, string $id)
    {
        $request->user()->notifications()->findOrFail($id)->markAsRead();
        return response()->noContent();
    }

    public function revoke(Request $request)
    {
        $request->validate(['endpoint' => 'required|string']);
        $request->user()->pushSubscriptions()->where('endpoint', $request->input('endpoint'))->update(['revoked_at' => now()]);
        return response()->noContent();
    }

    public function store(Request $request)
    {
        $request->validate([
            'endpoint' => ['required', 'url:https', 'max:2048', function ($attribute, $value, $fail) {
                $url = parse_url($value);
                $host = strtolower($url['host'] ?? '');
                if (isset($url['user']) || ($url['port'] ?? 443) !== 443 ||
                    !preg_match('/\A(?:fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|(?:[a-z0-9-]+\.)*push\.apple\.com|(?:[a-z0-9-]+\.)*notify\.windows\.com)\z/', $host)) {
                    $fail('Unsupported browser push endpoint.');
                }
            }],
            'contentEncoding' => 'sometimes|in:aesgcm,aes128gcm',
            'keys.p256dh' => ['required', 'string', 'regex:/^B[A-Za-z0-9_-]{86}=?$/'],
            'keys.auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}(==)?$/'],
        ]);

        $user = $request->user();

        $subscription = \App\Models\PushSubscription::updateOrCreate(
            ['endpoint' => $request->endpoint, 'user_id' => $user->id],
            [
                'user_id' => $user->id,
                'p256dh_key' => $request->input('keys.p256dh'),
                'auth_token' => $request->input('keys.auth'),
                'content_encoding' => $request->input('contentEncoding', 'aesgcm'),
                'browser_info' => ['agent' => $request->userAgent()],
                'revoked_at' => null,
            ]
        );

        return response()->json(['success' => true, 'id' => $subscription->id]);
    }
}
