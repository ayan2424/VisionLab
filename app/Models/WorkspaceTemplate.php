<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkspaceTemplate extends Model
{
    protected $fillable = [
        'name',
        'description',
        'git_url',
        'language',
        'start_command',
        'is_active',
        'nix_config',
        'bootstrap_script',
        'ui_parameters',
    ];

    public function launchTask(): ?array
    {
        if (blank($this->start_command)) return null;
        return ['version' => '2.0.0', 'tasks' => [[
            'label' => 'VisionLab: Start project', 'type' => 'shell',
            'command' => $this->start_command, 'problemMatcher' => [],
            'presentation' => ['reveal' => 'always', 'panel' => 'dedicated'],
        ]]];
    }

    public function appearance(): array
    {
        $ui = $this->ui_parameters;
        if (is_string($ui)) $ui = json_decode($ui, true);
        return [
            'icon' => is_string($ui['icon'] ?? null) ? $ui['icon'] : 'default',
            'theme' => ($ui['theme'] ?? '') === 'light' ? 'light' : 'dark',
        ];
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'ui_parameters' => 'array',
        ];
    }
}
