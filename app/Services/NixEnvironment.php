<?php

namespace App\Services;

use App\Models\Workspace;
use App\Models\WorkspaceTemplate;
use Symfony\Component\Process\Process;

final class NixEnvironment
{
    private const TASK = 'vision.dev: Run starter';

    // Each entry selects a pre-built output, never a package expression supplied
    // by a browser or an untrusted project. The start task is always manual.
    private const RECIPES = [
        'javascript' => ['Node.js', 'node', 'main.js', 'node main.js', 'Build a JavaScript program with Node.js and npm.'],
        'typescript' => ['TypeScript', 'node', 'main.ts', 'node --experimental-strip-types main.ts', 'Run typed JavaScript using Node’s native type stripping.'],
        'python' => ['Python', 'python', 'main.py', 'python3 main.py', 'Write a Python program and explore data with SQLite.'],
        'sql' => ['SQLite', 'python', 'main.sql', 'sqlite3 lab.db < main.sql', 'Create tables and query a persistent local database.'],
        'php' => ['PHP', 'php', 'main.php', 'php main.php', 'Run PHP scripts from the integrated terminal.'],
        'go' => ['Go', 'go', 'main.go', 'go run main.go', 'Compile and run a Go command-line program.'],
    ];

    public static function enabled(): bool
    {
        return config('visionlab.ide_engine') === 'vision-dev' && filled(config('visionlab.nix_volume'));
    }

    public static function templates(): array
    {
        $templates = [];
        foreach (self::RECIPES as $language => [$name, $profile, $file, $command, $description]) {
            $templates[] = [
                'name' => 'vision.dev · '.$name, 'language' => $language,
                'description' => $description, 'start_command' => $command,
                'ui_parameters' => ['icon' => $language, 'theme' => 'dark'], 'is_active' => true,
            ];
        }

        return $templates;
    }

    public static function describe(string $language, ?WorkspaceTemplate $template): ?array
    {
        if (!isset(self::RECIPES[$language]) || filled($template?->git_url) ||
            filled($template?->bootstrap_script) || filled($template?->nix_config)) {
            return null;
        }
        [$name, $profile, $file, $command] = self::RECIPES[$language];
        return [
            'name' => $name, 'profile' => $profile, 'file' => $file,
            'command' => filled($template?->start_command) ? $template->start_command : $command,
            'task' => self::TASK,
        ];
    }

    public static function starter(string $language): string
    {
        return match ($language) {
            'javascript' => "const greet = name => `Hello, \${name}!`;\nconsole.log(greet('vision.dev'));\n",
            'typescript' => "function greet(name: string): string {\n    return `Hello, \${name}!`;\n}\nconsole.log(greet('vision.dev'));\n",
            'python' => "def greet(name: str) -> str:\n    return f'Hello, {name}!'\n\n\nif __name__ == '__main__':\n    print(greet('vision.dev'))\n",
            'php' => "<?php\n\ndeclare(strict_types=1);\n\necho 'Hello, vision.dev!', PHP_EOL;\n",
            'go' => "package main\n\nimport \"fmt\"\n\nfunc main() {\n\tfmt.Println(\"Hello, vision.dev!\")\n}\n",
            'sql' => "CREATE TABLE IF NOT EXISTS lessons (id INTEGER PRIMARY KEY, title TEXT NOT NULL);\nINSERT OR IGNORE INTO lessons VALUES (1, 'Hello, vision.dev!');\nSELECT * FROM lessons ORDER BY id;\n",
        };
    }

    public static function mount(string $profile, string $project = '/project'): array
    {
        $volume = config('visionlab.nix_volume');
        if (!is_string($volume) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $volume)
            || !in_array($profile, array_column(self::RECIPES, 1), true)) {
            throw new \RuntimeException('Invalid Nix store or profile.');
        }

        $login = base_path('ide/nix/profile.sh');
        if (!is_readable($login)) {
            throw new \RuntimeException('Missing IDE shell profile.');
        }

        return ['-v', $volume.':/nix:ro',
            '--mount', 'type=bind,src='.$login.',dst=/etc/profile.d/vision-dev.sh,readonly',
            // Go executes temporary binaries. Keep /tmp non-executable.
            ...($profile === 'go' ? ['-e', 'GOTMPDIR='.$project] : []), '-e', 'VISION_PROFILE='.$profile,
            '-e', 'LD_LIBRARY_PATH=/nix/vision/runtime/lib',
            '-e', 'PATH=/nix/vision/'.$profile.'/bin:/usr/local/bin:/usr/bin:/bin',
            '-e', 'GOTOOLCHAIN=local', '-e', 'CGO_ENABLED=0'];
    }

    /** Probe binaries inside a network-free initializer before marking a profile ready. */
    public static function provision(Workspace $workspace, string $docker, string $volume, string $language): array
    {
        $env = self::describe($language, $workspace->template);
        if (!$env) {
            throw new \RuntimeException('This template requires a separate environment build.');
        }
        $source = $workspace->assignment?->starter_code;
        $task = json_encode(['version' => '2.0.0', 'tasks' => [[
            'label' => self::TASK, 'type' => 'shell', 'command' => $env['command'],
            'problemMatcher' => [], 'presentation' => ['reveal' => 'always', 'panel' => 'dedicated'],
        ]]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $process = new Process([$docker, 'run', '--rm', '-i', '--network', 'none', '--read-only',
            '-v', $volume.':/project', ...self::mount($env['profile']), 'alpine', 'sh', '-ec', <<<'SH'
bin=/nix/vision/$VISION_PROFILE/bin
"$bin/git" --version
case "$VISION_PROFILE" in
    node) "$bin/node" --version | sed 's/^/Node /'; "$bin/npm" --version | sed 's/^/npm /';;
    python) "$bin/python3" --version; "$bin/sqlite3" --version | awk '{print "SQLite " $1}';;
    php) "$bin/php" -r 'echo "PHP ", PHP_VERSION, PHP_EOL;';;
    go) "$bin/go" version;;
    *) exit 2;;
esac
cd /project
chown 1000:1000 .
IFS= read -r starter
IFS= read -r task
if [ -z "$(ls -A)" ]; then
    printf '%s' "$starter" | base64 -d > "$1"
    chown 1000:1000 "$1"
fi
# Never follow an existing project link or replace a hand-written task.
if [ ! -L .vscode ] && [ -f "$1" ] && [ ! -L "$1" ]; then
    if [ ! -e .vscode ]; then mkdir .vscode; chown 1000:1000 .vscode; fi
    if [ -d .vscode ] && [ ! -L .vscode/tasks.json ]; then
        if [ ! -e .vscode/tasks.json ]; then
            printf '%s' "$task" | base64 -d > .vscode/tasks.json
            chown 1000:1000 .vscode/tasks.json
        fi
        if [ -f .vscode/tasks.json ] && printf '%s' "$task" | base64 -d | cmp -s - .vscode/tasks.json; then
            echo TASK_INSTALLED
        fi
    fi
fi
SH, '--', $env['file']]);
        $process->setInput(base64_encode(filled($source) ? $source : self::starter($language))."\n".base64_encode($task)."\n");
        $process->mustRun();
        $tools = explode("\n", trim($process->getOutput()));
        if (end($tools) === 'TASK_INSTALLED') {
            array_pop($tools);
        } else {
            unset($env['task'], $env['command']);
        }
        if (count($tools) !== (in_array($env['profile'], ['node', 'python'], true) ? 3 : 2)) {
            throw new \RuntimeException('The selected Nix profile is incomplete.');
        }
        return $env + ['tools' => $tools];
    }
}
