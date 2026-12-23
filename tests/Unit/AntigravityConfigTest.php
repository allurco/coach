<?php

declare(strict_types=1);

/**
 * @param  array<string, mixed>|string  $payload
 * @return array{exitCode: int, stdout: string, decoded: mixed}
 */
function runAntigravityHook(string $script, array|string $payload): array
{
    $stdin = is_string($payload)
        ? $payload
        : (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $process = proc_open(
        [PHP_BINARY, "./hooks/{$script}"],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        base_path('.agents')
    );

    expect(is_resource($process))->toBeTrue();

    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);

    $stdout = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return [
        'exitCode' => $exitCode,
        'stdout' => trim($stdout),
        'decoded' => json_decode(trim($stdout), true),
    ];
}

function createTempGitRepoOnBranch(string $branch): string
{
    $dir = sys_get_temp_dir().'/coach-hook-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0755, true);

    $process = proc_open(
        ['git', 'init', '-q', '-b', $branch, $dir],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (is_resource($process)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }

    return $dir;
}

function removeDirectoryRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }

    @rmdir($dir);
}

it('keeps Boost guidelines synced between AGENTS.md and CLAUDE.md without duplicate GEMINI.md', function () {
    $boost = json_decode((string) file_get_contents(base_path('boost.json')), true);

    expect($boost['agents'])->toBe(['claude_code', 'antigravity'])
        ->and(file_exists(base_path('GEMINI.md')))->toBeFalse()
        ->and(is_dir(base_path('.junie')))->toBeFalse()
        ->and(file_exists(base_path('.ai/guidelines/coach.md')))->toBeTrue();

    $agents = (string) file_get_contents(base_path('AGENTS.md'));
    $claude = (string) file_get_contents(base_path('CLAUDE.md'));

    expect($agents)
        ->toBe($claude)
        ->toContain('=== .ai/coach rules ===')
        ->toContain('CONTEXT.md')
        ->toContain('docs/adr/')
        ->and(strlen($agents))->toBeLessThan(24000);
});

it('configures a portable coach-boost workspace MCP plugin', function () {
    $pluginDir = base_path('.agents/plugins/coach-boost');
    $plugin = json_decode((string) file_get_contents("{$pluginDir}/plugin.json"), true);
    $mcp = json_decode((string) file_get_contents("{$pluginDir}/mcp_config.json"), true);

    expect($plugin)
        ->toBeArray()
        ->and($plugin['name'])->toBe('coach-boost')
        ->and($mcp['mcpServers']['coach-boost'])->toMatchArray([
            'command' => 'php',
            'args' => ['artisan', 'boost:mcp'],
            'cwd' => '../../..',
        ])
        ->and(realpath("{$pluginDir}/{$mcp['mcpServers']['coach-boost']['cwd']}"))
        ->toBe(realpath(base_path()));
});

it('defines valid Antigravity hooks in .agents/hooks.json', function () {
    $hooks = json_decode((string) file_get_contents(base_path('.agents/hooks.json')), true);

    expect($hooks)
        ->toBeArray()
        ->toHaveKeys(['git-guardrails', 'pint-format'])
        ->and($hooks['git-guardrails']['PreToolUse'][0]['matcher'])->toBe('run_command')
        ->and($hooks['pint-format']['PostToolUse'][0]['matcher'])->toContain('edit_file')
        ->and($hooks['pint-format']['PostToolUse'][0]['matcher'])->toContain('write_file')
        ->and(is_file(base_path('.agents/hooks/git-guardrails.php')))->toBeTrue()
        ->and(is_file(base_path('.agents/hooks/pint-format.php')))->toBeTrue();
});

it('denies destructive force-push and hard-reset git commands', function (string $command) {
    $result = runAntigravityHook('git-guardrails.php', [
        'hookEventName' => 'PreToolUse',
        'cwd' => base_path(),
        'toolCall' => [
            'id' => 'toolu_1',
            'name' => 'run_command',
            'args' => ['CommandLine' => $command],
        ],
    ]);

    expect($result['exitCode'])->toBe(0)
        ->and($result['decoded'])->toBeArray()
        ->and($result['decoded']['decision'] ?? null)->toBe('deny')
        ->and($result['decoded']['reason'] ?? '')->not->toBeEmpty();
})->with([
    'long force push' => 'git push --force origin feature/test',
    'short force push' => 'git push -f origin main',
    'combined short flags force push' => 'git push -fu origin feature/test',
    'force with lease' => 'git push --force-with-lease origin feature/test',
    'plus refspec force push' => 'git push origin +HEAD:main',
    'chained force push' => 'git status && git push --force',
    'hard reset' => 'git reset --hard',
    'hard reset to commit' => 'git reset --hard HEAD~1',
]);

it('allows safe git commands and ignores blocked keywords inside quoted strings', function (string $command) {
    $repo = createTempGitRepoOnBranch('feature/safe-work');

    try {
        $result = runAntigravityHook('git-guardrails.php', [
            'hookEventName' => 'PreToolUse',
            'cwd' => $repo,
            'toolCall' => [
                'id' => 'toolu_2',
                'name' => 'run_command',
                'args' => ['CommandLine' => $command],
            ],
        ]);

        expect($result['exitCode'])->toBe(0)
            ->and($result['stdout'])->toBe('{}');
    } finally {
        removeDirectoryRecursive($repo);
    }
})->with([
    'normal push' => 'git push origin feature/safe-work',
    'push with follow-tags' => 'git push --follow-tags origin feature/safe-work',
    'push with push-option' => 'git push -o ci.skip origin feature/safe-work',
    'soft reset' => 'git reset --soft HEAD~1',
    'echo containing force push' => 'echo "git push --force && git reset --hard"',
    'commit on feature branch mentioning reset hard' => 'git commit -m "Document why git reset --hard is blocked"',
]);

it('blocks direct commits on main and master but allows branching first or dry runs', function () {
    foreach (['main', 'master'] as $protectedBranch) {
        $repo = createTempGitRepoOnBranch($protectedBranch);

        try {
            $blocked = runAntigravityHook('git-guardrails.php', [
                'hookEventName' => 'PreToolUse',
                'cwd' => $repo,
                'toolCall' => [
                    'id' => 'toolu_3',
                    'name' => 'run_command',
                    'args' => ['CommandLine' => 'git commit -m "direct commit"'],
                ],
            ]);

            expect($blocked['exitCode'])->toBe(0)
                ->and($blocked['decoded']['decision'] ?? null)->toBe('deny')
                ->and($blocked['decoded']['reason'] ?? '')->toContain($protectedBranch);

            $dryRun = runAntigravityHook('git-guardrails.php', [
                'hookEventName' => 'PreToolUse',
                'cwd' => $repo,
                'toolCall' => [
                    'id' => 'toolu_4',
                    'name' => 'run_command',
                    'args' => ['CommandLine' => 'git commit --dry-run -m "preview"'],
                ],
            ]);

            expect($dryRun['exitCode'])->toBe(0)
                ->and($dryRun['stdout'])->toBe('{}');

            $branchedFirst = runAntigravityHook('git-guardrails.php', [
                'hookEventName' => 'PreToolUse',
                'cwd' => $repo,
                'toolCall' => [
                    'id' => 'toolu_5',
                    'name' => 'run_command',
                    'args' => ['CommandLine' => 'git checkout -b feature/new-branch && git commit -m "safe"'],
                ],
            ]);

            expect($branchedFirst['exitCode'])->toBe(0)
                ->and($branchedFirst['stdout'])->toBe('{}');
        } finally {
            removeDirectoryRecursive($repo);
        }
    }
});

it('fails open cleanly on empty or malformed JSON in git guardrails hook', function (string $rawInput) {
    $result = runAntigravityHook('git-guardrails.php', $rawInput);

    expect($result['exitCode'])->toBe(0)
        ->and($result['stdout'])->toBe('{}');
})->with([
    'empty stdin' => '',
    'malformed json' => '{not valid json',
]);

it('formats edited PHP files with Pint and emits strict empty JSON on PostToolUse', function () {
    $tmpFile = base_path('tests/.tmp_pint_hook_'.bin2hex(random_bytes(4)).'.php');
    file_put_contents($tmpFile, "<?php\nfunction  unformatted( \$a,\$b ){return \$a+\$b;}\n");

    try {
        $result = runAntigravityHook('pint-format.php', [
            'hookEventName' => 'PostToolUse',
            'cwd' => base_path(),
            'workspacePaths' => [base_path()],
            'toolCall' => [
                'id' => 'toolu_6',
                'name' => 'edit_file',
                'args' => ['Path' => $tmpFile],
            ],
        ]);

        expect($result['exitCode'])->toBe(0)
            ->and($result['stdout'])->toBe('{}')
            ->and((string) file_get_contents($tmpFile))
            ->toContain('function unformatted($a, $b)');
    } finally {
        @unlink($tmpFile);
    }
});

it('skips Pint formatting for Blade files, errored tool calls, and files outside the repo', function () {
    $bladeFile = base_path('tests/.tmp_pint_hook_'.bin2hex(random_bytes(4)).'.blade.php');
    $outsideFile = sys_get_temp_dir().'/coach_outside_'.bin2hex(random_bytes(4)).'.php';
    $unformatted = "<?php\nfunction  keep_me( \$x ){return \$x;}\n";

    file_put_contents($bladeFile, $unformatted);
    file_put_contents($outsideFile, $unformatted);

    try {
        $bladeResult = runAntigravityHook('pint-format.php', [
            'hookEventName' => 'PostToolUse',
            'cwd' => base_path(),
            'toolCall' => [
                'id' => 'toolu_7',
                'name' => 'edit_file',
                'args' => ['Path' => $bladeFile],
            ],
        ]);

        $outsideResult = runAntigravityHook('pint-format.php', [
            'hookEventName' => 'PostToolUse',
            'cwd' => base_path(),
            'toolCall' => [
                'id' => 'toolu_8',
                'name' => 'edit_file',
                'args' => ['Path' => $outsideFile],
            ],
        ]);

        $errorResult = runAntigravityHook('pint-format.php', [
            'hookEventName' => 'PostToolUse',
            'cwd' => base_path(),
            'error' => 'edit failed',
            'toolCall' => [
                'id' => 'toolu_9',
                'name' => 'edit_file',
                'args' => ['Path' => $bladeFile],
            ],
        ]);

        expect($bladeResult['exitCode'])->toBe(0)
            ->and($bladeResult['stdout'])->toBe('{}')
            ->and(file_get_contents($bladeFile))->toBe($unformatted)
            ->and($outsideResult['exitCode'])->toBe(0)
            ->and($outsideResult['stdout'])->toBe('{}')
            ->and(file_get_contents($outsideFile))->toBe($unformatted)
            ->and($errorResult['exitCode'])->toBe(0)
            ->and($errorResult['stdout'])->toBe('{}');
    } finally {
        @unlink($bladeFile);
        @unlink($outsideFile);
    }
});
