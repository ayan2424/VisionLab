<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

final class ApiContract
{
    public static function export(): string
    {
        $paths = [];
        foreach (Route::getRoutes() as $route) {
            $path = '/'.$route->uri();
            $probe = in_array($path, ['/up', '/healthz', '/api/health'], true);
            if (!$probe && !in_array('auth:sanctum', $route->middleware(), true)) continue;
            if (!$probe && !str_starts_with($path, '/api/')) continue;
            $method = strtolower($route->methods()[0]);
            $operation = [
                'summary' => Str::headline($route->getName() ?: basename($path)),
                'security' => $probe ? [] : [['sanctum' => []]],
                'responses' => $probe ? [
                    '200' => ['description' => $path === '/up' ? 'Process live' : 'Required services operational'],
                    ($path === '/up' ? '500' : '503') => ['description' => 'Unavailable'],
                ] : ['default' => ['description' => 'Operation result or API error'], '401' => ['description' => 'Authentication required']],
            ];
            foreach ($route->parameterNames() as $key) {
                $operation['parameters'][] = self::parameter($key, 'path');
            }
            if (str_ends_with($path, '/read-file')) $operation['parameters'][] = self::parameter('path', 'query');
            if (str_ends_with($path, '/chat/completions') || str_ends_with($path, '/execute-plan')) {
                $operation['parameters'][] = self::parameter('X-Workspace-Id', 'header');
            }
            $fields = match (basename($path)) {
                'execute-plan' => ['plan' => 'string', 'approved' => 'boolean'],
                'end' => ['room_name' => 'string'],
                'write-file' => ['path' => 'string', 'content' => 'string'],
                'create-file', 'delete-file' => ['path' => 'string'],
                'rename-file' => ['old_path' => 'string', 'new_path' => 'string'],
                'completions' => ['messages' => 'array'],
                default => [],
            };
            if ($method === 'post' && str_ends_with($path, '/chat')) $fields = ['message' => 'string'];
            if ($fields) {
                $schema = ['type' => 'object', 'required' => array_keys($fields)];
                foreach ($fields as $field => $type) $schema['properties'][$field] = ['type' => $type];
                if (isset($fields['messages'])) {
                    $schema['properties']['messages']['items'] = ['type' => 'object', 'required' => ['role', 'content'],
                        'properties' => ['role' => ['type' => 'string', 'enum' => ['user', 'assistant', 'system']], 'content' => ['type' => 'string']]];
                    $schema['properties']['stream'] = ['type' => 'boolean', 'default' => true];
                }
                if (isset($fields['approved'])) $schema['properties']['approved']['enum'] = [true];
                $operation['requestBody'] = ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]];
            }
            if ($path === '/api/ai/execute') $operation['responses'] = ['403' => ['description' => 'Direct execution prohibited']];
            $paths[$path][$method] = $operation;
        }
        ksort($paths);
        return json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'VisionLab portal API', 'version' => '1.1.0',
                'description' => 'Health and Sanctum route inventory. Selected request schemas are included. Internal callbacks and web session actions are excluded.'],
            'servers' => [['url' => '/']],
            'components' => ['securitySchemes' => ['sanctum' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => $paths,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    private static function parameter(string $name, string $in): array
    {
        return compact('name', 'in') + ['required' => true, 'schema' => ['type' => 'string']];
    }
}
