<?php

namespace App\Services;

use Generator;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class AnthropicTurn
{
    /** Yield provider text as it arrives. Return the complete turn for tool execution. */
    public function stream(array $request, string $key): Generator
    {
        $response = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
            ->withOptions(['stream' => true, 'read_timeout' => 60])->timeout(120)
            ->post('https://api.anthropic.com/v1/messages', $request + ['stream' => true])->throw();
        $body = $response->toPsrResponse()->getBody();
        $blocks = $inputs = [];
        $usage = ['input_tokens' => 0, 'output_tokens' => 0];
        $reason = null;
        try {
            while (!$body->eof()) {
                $line = trim(\GuzzleHttp\Psr7\Utils::readLine($body, 2 * 1024 * 1024));
                if (!str_starts_with($line, 'data:')) {
                    continue;
                }
                $event = json_decode(substr($line, 5), true, 64, JSON_THROW_ON_ERROR);
                $index = $event['index'] ?? 0;
                switch ($event['type']) {
                    case 'message_start':
                        $usage['input_tokens'] = $event['message']['usage']['input_tokens'] ?? 0;
                        break;
                    case 'content_block_start':
                        $blocks[$index] = $event['content_block'];
                        break;
                    case 'content_block_delta':
                        $delta = $event['delta'];
                        if ($delta['type'] === 'text_delta') {
                            $blocks[$index]['text'] .= $delta['text'];
                            yield $delta['text'];
                        } elseif ($delta['type'] === 'input_json_delta') {
                            $inputs[$index] = ($inputs[$index] ?? '').$delta['partial_json'];
                        }
                        break;
                    case 'content_block_stop':
                        if (isset($inputs[$index])) {
                            $blocks[$index]['input'] = json_decode($inputs[$index], true, 64, JSON_THROW_ON_ERROR);
                        }
                        break;
                    case 'message_delta':
                        $reason = $event['delta']['stop_reason'] ?? $reason;
                        $usage['output_tokens'] = $event['usage']['output_tokens'] ?? 0;
                        break;
                    case 'error':
                        throw new RuntimeException('Provider reported a streaming error.');
                    case 'message_stop':
                        if (!$reason) {
                            throw new RuntimeException('Provider returned no stop reason.');
                        }
                        return ['content' => array_values($blocks), 'stop_reason' => $reason, 'usage' => $usage];
                }
            }
            throw new RuntimeException('Provider closed an incomplete stream.');
        } finally {
            $body->close();
        }
    }
}
