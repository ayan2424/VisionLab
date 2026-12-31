<?php

namespace App\Jobs;

use App\Models\Webhook;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;
    public array $backoff = [30, 120, 600];

    public function __construct(public int $deliveryId) {}

    public static function record(string $event, int $id): void
    {
        foreach (Webhook::where('is_active', true)->whereJsonContains('events', $event)->get() as $hook) {
            $key = DB::table('webhook_deliveries')->insertGetId([
                'webhook_id' => $hook->id, 'event' => $event, 'destination' => $hook->url,
                'resource_id' => $id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            self::dispatch($key)->afterCommit();
        }
    }

    public function handle(): void
    {
        $query = DB::table('webhook_deliveries')->where('id', $this->deliveryId);
        $item = $query->first();
        if (!$item || $item->status === 'delivered') {
            return;
        }
        $hook = Webhook::find($item->webhook_id);
        if (!$hook?->is_active || $item->destination !== $hook->url || !in_array($item->event, $hook->events, true)) {
            $query->update(['status' => 'cancelled', 'updated_at' => now()]);
            return;
        }
        $query->increment('attempts', 1, ['updated_at' => now()]);
        $host = parse_url($hook->url, PHP_URL_HOST);
        $ip = $host ? gethostbyname($host) : null;
        if (parse_url($hook->url, PHP_URL_SCHEME) !== 'https' ||
            parse_url($hook->url, PHP_URL_USER) || (parse_url($hook->url, PHP_URL_PORT) ?? 443) !== 443 ||
            !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $query->update(['status' => 'blocked', 'updated_at' => now()]);
            return;
        }
        $body = json_encode(['delivery_id' => $item->id, 'event' => $item->event,
            'resource_id' => $item->resource_id, 'occurred_at' => $item->created_at], JSON_THROW_ON_ERROR);
        $headers = ['X-VisionLab-Delivery' => (string) $item->id];
        if ($hook->secret) {
            $headers['X-VisionLab-Signature'] = 'sha256='.hash_hmac('sha256', $body, $hook->secret);
        }
        try {
            $response = Http::timeout(8)->withoutRedirecting()->withOptions([
                'curl' => [CURLOPT_RESOLVE => ["{$host}:443:{$ip}"]],
            ])->withBody($body, 'application/json')->withHeaders($headers)->post($hook->url);
            $query->update(['response_code' => $response->status(), 'updated_at' => now()]);
            if ($response->successful()) {
                $query->update(['status' => 'delivered']);
                return;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        $query->update(['status' => 'retrying']);
        if (config('queue.default') === 'sync') {
            $this->failed();
            return;
        }
        throw new \RuntimeException('Webhook delivery failed.');
    }

    public function failed(?\Throwable $e = null): void
    {
        DB::table('webhook_deliveries')->where('id', $this->deliveryId)
            ->where('status', '!=', 'delivered')->update(['status' => 'failed', 'updated_at' => now()]);
    }
}
