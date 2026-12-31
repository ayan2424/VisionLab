<?php

namespace App\Http\Controllers;

use App\Events\WorkspaceCallChanged;
use App\Models\{SystemConfig, Workspace};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jose\Component\Core\{AlgorithmManager, JWK};
use Jose\Component\Signature\Algorithm\HS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;

class WorkspaceCallController extends Controller
{
    public static function configured(): bool
    {
        $domain = config('visionlab.jitsi.domain');
        return $domain && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && filled(config('visionlab.jitsi.app_id')) && strlen((string) config('visionlab.jitsi.jwt_secret')) >= 32;
    }

    public static function enabled(Workspace $workspace): bool
    {
        return self::configured() && SystemConfig::getVal('flag_video_calls_enabled', false)
            && (!$workspace->assignment_id || ($workspace->assignment && !$workspace->assignment->is_locked
                && $workspace->assignment->mode !== 'exam'));
    }

    private function current(Workspace $workspace)
    {
        return DB::table('workspace_calls')->where('workspace_id', $workspace->id)
            ->whereNull('ended_at')->where('expires_at', '>', now());
    }

    public function status(Workspace $workspace): JsonResponse
    {
        $this->authorize('access', $workspace);
        $room = self::enabled($workspace) ? $this->current($workspace)->value('room') : null;
        return response()->json(['room_name' => $room])->header('Cache-Control', 'no-store');
    }

    public function start(Request $request, Workspace $workspace): JsonResponse
    {
        $this->authorize('access', $workspace);
        abort_unless(self::enabled($workspace), 403, 'Video calls are unavailable.');
        $user = $request->user();
        [$call, $created] = DB::transaction(function () use ($workspace, $user) {
            Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            if ($call = $this->current($workspace)->first()) return [$call, false];
            $id = DB::table('workspace_calls')->insertGetId([
                'workspace_id' => $workspace->id, 'starter_id' => $user->id,
                'room' => (string) Str::uuid(), 'expires_at' => now()->addHours(3),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return [DB::table('workspace_calls')->find($id), true];
        });

        $domain = config('visionlab.jitsi.domain');
        $claims = [
            'aud' => 'jitsi', 'iss' => config('visionlab.jitsi.app_id'), 'sub' => $domain,
            'room' => $call->room, 'iat' => time(), 'exp' => min(time() + 300, strtotime($call->expires_at)),
            'context' => ['user' => ['id' => (string) $user->id, 'name' => $user->name]],
        ];
        $key = new JWK(['kty' => 'oct', 'k' => rtrim(strtr(base64_encode(config('visionlab.jitsi.jwt_secret')), '+/', '-_'), '=')]);
        $token = (new JWSBuilder(new AlgorithmManager([new HS256()])))
            ->create()->withPayload(json_encode($claims, JSON_THROW_ON_ERROR))
            ->addSignature($key, ['alg' => 'HS256', 'typ' => 'JWT'])->build();
        if ($created) event(new WorkspaceCallChanged($workspace->id, $workspace->slug, $user->id, $user->name, true));
        return response()->json([
            'active' => true, 'room_name' => $call->room, 'jitsi_domain' => $domain,
            'can_end' => $call->starter_id == $user->id || !$user->isStudent(),
            'jwt' => (new CompactSerializer())->serialize($token, 0),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function end(Request $request, Workspace $workspace): JsonResponse
    {
        $this->authorize('access', $workspace);
        $user = $request->user();
        $query = $this->current($workspace)->where('room', $request->validate(['room_name' => 'required|uuid'])['room_name']);
        if ($user->isStudent()) $query->where('starter_id', $user->id);
        abort_unless($query->update(['ended_at' => now(), 'updated_at' => now()]), 404);
        event(new WorkspaceCallChanged($workspace->id, $workspace->slug, $user->id, $user->name, false));
        return response()->json(['active' => false]);
    }
}
