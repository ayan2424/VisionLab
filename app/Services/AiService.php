<?php

namespace App\Services;

use App\Models\AiActionsLog;
use App\Models\Workspace;
use Illuminate\Support\Facades\Log;
use App\Models\AiChatSession;

/**
 * AiService — Sovereign AI Agent orchestrator.
 *
 * Proxies LLM requests through the platform, enforces the HITL (Human-In-The-Loop)
 * patch approval protocol, and logs all AI activity for forensic auditing.
 *
 * Zero direct write access: All mutations transit through ai_pending_patches.
 */
class AiService
{
    private AiSandbox $sandbox;

    public function __construct(AiSandbox $sandbox)
    {
        $this->sandbox = $sandbox;
    }

    /**
     * Handle an OpenAI-compatible chat completion request and proxy to Anthropic.
     * Returns a generator that yields SSE strings.
     */
    public function handleChatCompletion(Workspace $workspace, array $messages, string $mode = 'CHAT', bool $stream = true, ?int $userId = null, ?string $requestedModel = null, ?AiChatSession $session = null)
    {
        $apiKey = config('visionlab.ai.api_key') ?: env('ANTHROPIC_API_KEY');

        if (!$workspace->permitsAi() || !$apiKey) {
            $message = $workspace->permitsAi() ? 'AI provider is not configured.' : 'AI is disabled for this assignment.';
            yield 'data: '.json_encode(['error' => ['message' => $message]])."\n\n";
            yield "data: [DONE]\n\n";
            return;
        }
        $accepted = \Illuminate\Support\Facades\DB::transaction(function () use ($workspace, $userId, $mode, $messages, &$session) {
            \App\Models\User::lockForUpdate()->findOrFail($userId);
            $count = AiActionsLog::where('user_id', $userId)->where('action_type', 'chat_completion')
                ->whereDate('created_at', today())->count();
            if ($count >= config('visionlab.ai.daily_limit', 100)) {
                return false;
            }
            $session ??= AiChatSession::create([
                'user_id' => $userId, 'workspace_id' => $workspace->id, 'workspace_ref' => 'ws-'.$workspace->id,
                'mode' => $mode, 'provider_metadata' => ['model' => config('visionlab.ai.model')],
            ]);
            $this->logAction($workspace, $userId, 'chat_completion', [
                'session_id' => $session->id,
                'mode' => $mode, 'message_count' => count($messages),
            ]);
            return true;
        });
        if (!$accepted) {
            yield "data: {\"error\":{\"message\":\"Daily AI limit reached.\"}}\n\ndata: [DONE]\n\n";
            return;
        }

        // Build Anthropic messages
        $systemPrompt = $this->getSystemPrompt($mode);
        $anthropicMessages = [];

        foreach ($messages as $msg) {
            if ($msg['role'] === 'system') {
                $systemPrompt .= "\n" . $msg['content'];
                continue;
            }
            $anthropicMessages[] = [
                'role'    => $msg['role'] === 'user' ? 'user' : 'assistant',
                'content' => $msg['content'],
            ];
        }

        // Define tools the AI can use
        $tools = array_values(array_filter($this->getToolDefinitions(),
            fn ($tool) => $mode === 'AGENT' || $tool['name'] !== 'propose_patch'));
        $model = $requestedModel ?? config('visionlab.ai.model');
        $maxTokens = config('visionlab.ai.max_tokens', 4096);

        $client = app(AnthropicTurn::class);
        $loopSafetyLimit = 10;
        $currentTurn = 0;

        while ($currentTurn < $loopSafetyLimit) {
            $currentTurn++;

            $requestData = [
                'model'      => $model,
                'max_tokens' => $maxTokens,
                'system'     => $systemPrompt,
                'messages'   => $anthropicMessages,
                'tools'      => $tools,
            ];

            try {
                $turn = $client->stream($requestData, $apiKey);
                foreach ($turn as $text) {
                    yield 'data: '.json_encode([
                        'id' => 'chatcmpl-vl-'.$session->id, 'object' => 'chat.completion.chunk',
                        'created' => time(), 'model' => $model,
                        'choices' => [['index' => 0, 'delta' => ['content' => $text], 'finish_reason' => null]],
                    ], JSON_THROW_ON_ERROR)."\n\n";
                }
                $body = $turn->getReturn();
                $session->increment('token_total', array_sum($body['usage']));
                $stopReason = $body['stop_reason'];
                $content = $body['content'];
                $anthropicMessages[] = ['role' => 'assistant', 'content' => $content];

                // If stop reason is not tool_use, we have reached the end of the chain
                if ($stopReason !== 'tool_use') {
                    $finish = $stopReason === 'max_tokens' ? 'length' : 'stop';
                    yield 'data: '.json_encode([
                        'id' => 'chatcmpl-vl-'.$session->id, 'object' => 'chat.completion.chunk',
                        'created' => time(), 'model' => $model,
                        'choices' => [['index' => 0, 'delta' => (object) [], 'finish_reason' => $finish]],
                    ])."\n\n";
                    yield "data: [DONE]\n\n";
                    return;
                }

                // Run tools sequentially
                $toolResults = [];
                foreach ($content as $block) {
                    if ($block['type'] === 'tool_use') {
                        $toolName = $block['name'];
                        $toolId   = $block['id'];
                        $input    = $block['input'];
                        if (!$workspace->fresh()?->permitsAi()) {
                            throw new \RuntimeException('Workspace policy changed.');
                        }

                        // Yield status updates to user
                        yield "data: " . json_encode([
                            'choices' => [[
                                'delta' => ['content' => "\n⚙️ *[Running tool: {$toolName}...]*\n"],
                                'finish_reason' => null
                            ]]
                        ]) . "\n\n";

                        $toolOutput = '';
                        try {
                            switch ($toolName) {
                                case 'read_file':
                                    $path = $input['path'] ?? '';
                                    $toolOutput = $this->sandbox->readFile($workspace, $path) ?? "Error: File not found or access denied: '{$path}'";
                                    break;
                                case 'list_directory':
                                    $path = $input['path'] ?? '';
                                    $items = $this->sandbox->listDirectory($workspace, $path);
                                    $toolOutput = json_encode($items, JSON_PRETTY_PRINT);
                                    break;
                                case 'search_codebase':
                                    $query = $input['query'] ?? '';
                                    $items = $this->sandbox->searchCodebase($workspace, $query);
                                    $toolOutput = json_encode($items, JSON_PRETTY_PRINT);
                                    break;
                                case 'propose_patch':
                                    if ($mode !== 'AGENT' || !$workspace->fresh()->permitsAi()) {
                                        $toolOutput = 'This session cannot propose edits.';
                                        break;
                                    }
                                    $filePath = $input['file_path'] ?? '';
                                    $search = $input['search_block'] ?? '';
                                    $replace = $input['replace_block'] ?? '';
                                    $res = $this->sandbox->preparePatch($workspace, $session->id, $filePath, $search, $replace);
                                    if (isset($res['error'])) {
                                        $toolOutput = "Error preparing patch: " . $res['error'];
                                    } else {
                                        $toolOutput = "Patch prepared successfully with ID " . $res['patch_id'] . ". User will review it via the diff viewer.";
                                        
                                        // Broadcast PatchProposed event for UI update
                                        event(new \App\Events\PatchProposed('ws-' . $workspace->id, [
                                            'patch_id'         => $res['patch_id'],
                                            'file_path'        => $filePath,
                                            'diff'             => $res['diff'],
                                            'original_content' => $search,
                                            'patched_content'  => $replace,
                                        ]));
                                    }
                                    break;
                                default:
                                    $toolOutput = "Error: Tool '{$toolName}' is not supported.";
                            }
                        } catch (\Throwable $err) {
                            $toolOutput = "Exception during tool execution: " . $err->getMessage();
                        }

                        $toolResults[] = [
                            'type'        => 'tool_result',
                            'tool_use_id' => $toolId,
                            'content'     => $toolOutput,
                        ];

                        yield "data: " . json_encode([
                            'choices' => [[
                                'delta' => ['content' => "✅ *[{$toolName} output captured]*\n\n"],
                                'finish_reason' => null
                            ]]
                        ]) . "\n\n";
                    }
                }

                // Add tool results as a user turn
                $anthropicMessages[] = [
                    'role'    => 'user',
                    'content' => $toolResults,
                ];

            } catch (\Throwable $e) {
                Log::warning('AI provider turn failed', ['session' => $session->id, 'exception' => get_class($e)]);
                yield "data: {\"error\":{\"message\":\"Provider request failed.\"}}\n\ndata: [DONE]\n\n";
                return;
            }
        }
        yield "data: {\"error\":{\"message\":\"Tool turn limit reached.\"}}\n\ndata: [DONE]\n\n";
    }

    public function collectCompletion(\Generator $chunks): array
    {
        $text = '';
        $last = [];
        foreach ($chunks as $chunk) {
            foreach (explode("\n", $chunk) as $line) {
                if (!str_starts_with($line, 'data: ') || $line === 'data: [DONE]') {
                    continue;
                }
                $item = json_decode(substr($line, 6), true, 64, JSON_THROW_ON_ERROR);
                if (isset($item['error'])) {
                    return $item;
                }
                $text .= $item['choices'][0]['delta']['content'] ?? '';
                $last = $item;
            }
        }
        return [
            'id' => $last['id'] ?? null, 'object' => 'chat.completion', 'model' => $last['model'] ?? null,
            'created' => time(), 'choices' => [['index' => 0,
                'message' => ['role' => 'assistant', 'content' => $text],
                'finish_reason' => $last['choices'][0]['finish_reason'] ?? 'stop',
            ]],
        ];
    }

    /**
     * Get a direct single-turn text completion from Anthropic's Claude API.
     */
    public function getDirectCompletion(string $systemPrompt, string $userPrompt, ?string $requestedModel = null): string
    {
        $apiKey = config('visionlab.ai.api_key');
        if (!$apiKey) {
            throw new \RuntimeException('AI provider is unavailable.');
        }
        $response = \Illuminate\Support\Facades\Http::timeout(35)->withHeaders([
            'x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01',
        ])->post('https://api.anthropic.com/v1/messages', [
            'model' => $requestedModel ?? config('visionlab.ai.model'),
            'max_tokens' => 1000, 'system' => $systemPrompt,
            'messages' => [['role' => 'user', 'content' => $userPrompt]],
        ])->throw();
        $text = collect($response->json('content'))->where('type', 'text')->pluck('text')->implode("\n");
        if (trim($text) === '') {
            throw new \RuntimeException('No answer returned.');
        }
        return $text;
    }

    // ══════════════════════════════════════════════════════════════════════
    // Tool Definitions
    // ══════════════════════════════════════════════════════════════════════

    private function getToolDefinitions(): array
    {
        return [
            [
                'name'         => 'read_file',
                'description'  => 'Read the contents of a file in the workspace.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Relative path to the file'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name'         => 'list_directory',
                'description'  => 'List contents of a directory in the workspace.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Relative path to directory'],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name'         => 'search_codebase',
                'description'  => 'Search the codebase using a text query.',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Text or regex to search'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name'         => 'propose_patch',
                'description'  => 'Propose a code modification. Creates a pending patch for human approval (HITL protocol).',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'file_path'     => ['type' => 'string', 'description' => 'Relative path to file'],
                        'search_block'  => ['type' => 'string', 'description' => 'The exact original text to replace'],
                        'replace_block' => ['type' => 'string', 'description' => 'The new text to insert'],
                    ],
                    'required' => ['file_path', 'search_block', 'replace_block'],
                ],
            ],
        ];
    }

    private function getSystemPrompt(string $mode): string
    {
        $base = "You are VisionLab, an elite coding assistant built into the IDE. You are part of the Aptech Vision 2026 platform.";

        return match ($mode) {
            'AGENT' => $base . " You are an autonomous coding agent. You can inspect files and propose patches for human review. Only a reviewer can apply changes. All writes must be confirmed by the user via a patch preview (use propose_patch). Never write directly to files.",
            'PLAN'  => $base . " You are a strategic coding planner. Analyze, outline steps, mention files, but do not write code modifications. At the very end of your plan, output: \n\n[🚀 Start Implementation](command:visioncode.startImplementation)",
            default => $base . " You are a helpful coding assistant. You can read and search the codebase but never modify files.",
        };
    }

    private function logAction(Workspace $workspace, ?int $userId, string $action, array $context): void
    {
        AiActionsLog::create([
            'user_id'       => $userId,
            'workspace_id' => $workspace->id,
            'workspace_ref' => 'ws-' . $workspace->id,
            'session_id' => $context['session_id'] ?? null,
            'action_type'   => substr($action, 0, 50),
            'diff_summary'  => json_encode($context),
            'mode'          => $context['mode'] ?? 'CHAT',
        ]);
    }
}
