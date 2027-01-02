<?php

use App\Models\Workspace;
use App\Models\WorkspaceTemplate;
use App\Services\NixEnvironment;
use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (!NixEnvironment::enabled()) {
    throw new RuntimeException('Configure vision-dev and VISIONLAB_NIX_VOLUME first.');
}
$docker = config('visionlab.docker_bin');
foreach (NixEnvironment::templates() as $recipe) {
    $language = $recipe['language'];
    $workspace = (new Workspace)->setRelation('template', new WorkspaceTemplate($recipe))->setRelation('assignment', null);
    $volume = 'vision_nix_test_'.bin2hex(random_bytes(8));
    (new Process([$docker, 'volume', 'create', $volume]))->mustRun();
    try {
        $env = NixEnvironment::provision($workspace, $docker, $volume, $language);
        $run = fn (string $cmd) => (new Process([
            $docker, 'run', '--rm', '--network', 'none', '--read-only', '--user', '1000:1000',
            '--tmpfs', '/tmp:rw,exec,size=256m', '-e', 'HOME=/tmp', '-v', $volume.':/project',
            '-w', '/project', ...NixEnvironment::mount($env['profile']), 'alpine', 'sh', '-ec', $cmd,
        ]))->setTimeout(120)->mustRun()->getOutput();
        $task = json_decode($run('cat .vscode/tasks.json'), true, flags: JSON_THROW_ON_ERROR)['tasks'][0];
        if ($task['label'] !== $env['task'] || $task['command'] !== $recipe['start_command']
            || !str_contains($run($task['command']), 'Hello, vision.dev!')) {
            throw new RuntimeException("Starter failed for $language.");
        }
        $file = escapeshellarg($env['file']);
        $run("echo edited > $file && echo custom > .vscode/tasks.json");
        $again = NixEnvironment::provision($workspace, $docker, $volume, $language);
        if (isset($again['task']) || trim($run("cat $file .vscode/tasks.json")) !== "edited\ncustom") {
            throw new RuntimeException("Restart failed for $language.");
        }
        echo $language.' OK — '.implode(', ', $env['tools']).PHP_EOL;
    } finally {
        (new Process([$docker, 'volume', 'rm', $volume]))->mustRun();
    }
}
