<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolesAndUsersSeeder::class,
            ExtensionSeeder::class,
            CourseSeeder::class,
            WorkspaceTemplateSeeder::class,
            ...(\App\Services\NixEnvironment::enabled() ? [NixTemplateSeeder::class] : []),
            InstituteErpSeeder::class,
            ExtendedLmsErpSeeder::class,
            WorkspaceQuotaSeeder::class,
        ]);
    }
}
