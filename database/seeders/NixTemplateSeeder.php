<?php

namespace Database\Seeders;

use App\Models\WorkspaceTemplate;
use App\Services\NixEnvironment;
use Illuminate\Database\Seeder;

class NixTemplateSeeder extends Seeder
{
    public function run(): void
    {
        foreach (NixEnvironment::templates() as $recipe) {
            WorkspaceTemplate::firstOrCreate(['name' => $recipe['name']], $recipe);
        }
    }
}
