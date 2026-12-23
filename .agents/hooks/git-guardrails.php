#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Antigravity PreToolUse hook blocking destructive git operations:
 * - Force-pushes (`git push --force`, `-f`, `--force-with-lease`, `+refspec`)
 * - Hard resets (`git reset --hard`)
 * - Direct commits on `main` or `master`
 */
$rawInput = stream_get_contents(STDIN);

if (! is_string($rawInput) || trim($rawInput) === '') {
    echo "{}\n";
    exit(0);
}

$payload = json_decode($rawInput, true);

if (! is_array($payload)) {
    echo "{}\n";
    exit(0);
}

$args = $payload['toolCall']['args'] ?? null;

if (! is_array($args)) {
    echo "{}\n";
    exit(0);
}

$commandLine = $args['CommandLine'] ?? $args['commandLine'] ?? $args['command'] ?? '';

if (! is_string($commandLine) || trim($commandLine) === '') {
    echo "{}\n";
    exit(0);
}

$defaultCwd = is_string($payload['cwd'] ?? null) && $payload['cwd'] !== ''
    ? $payload['cwd']
    : (is_string($payload['workspacePaths'][0] ?? null) ? $payload['workspacePaths'][0] : dirname(__DIR__, 2));

$decision = evaluateCommandLine($commandLine, $defaultCwd);

echo json_encode($decision, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT)."\n";
exit(0);

/**
 * @return array{decision?: string, reason?: string}
 */
function evaluateCommandLine(string $commandLine, string $defaultCwd): array
{
    $segments = splitShellSegments($commandLine);
    $switchedOffMain = false;
    $activeCwd = $defaultCwd;

    foreach ($segments as $segment) {
        $tokens = tokenizeShellSegment($segment);

        if (($tokens[0] ?? null) === 'cd' && isset($tokens[1]) && $tokens[1] !== '-') {
            $activeCwd = resolveGitCwd($activeCwd, $tokens[1]);

            continue;
        }

        $gitInvocation = parseGitInvocation($tokens);

        if ($gitInvocation === null) {
            continue;
        }

        $subcommand = $gitInvocation['subcommand'];
        $subArgs = $gitInvocation['args'];
        $gitCwd = resolveGitCwd($activeCwd, $gitInvocation['directory']);

        if ($subcommand === 'checkout' || $subcommand === 'switch') {
            $branchChange = detectBranchSwitch($subcommand, $subArgs);

            if ($branchChange === 'feature') {
                $switchedOffMain = true;
            } elseif ($branchChange === 'protected') {
                $switchedOffMain = false;
            }

            continue;
        }

        if ($subcommand === 'push' && isForcePush($subArgs)) {
            return [
                'decision' => 'deny',
                'reason' => 'Force-pushing is blocked by workspace git guardrails (.agents/hooks.json). Ask the user to run force-pushes manually if needed.',
            ];
        }

        if ($subcommand === 'reset' && isHardReset($subArgs)) {
            return [
                'decision' => 'deny',
                'reason' => 'git reset --hard is blocked by workspace git guardrails (.agents/hooks.json) because it permanently discards uncommitted changes.',
            ];
        }

        if ($subcommand === 'commit' && ! isDryRunOrHelp($subArgs) && ! $switchedOffMain) {
            $currentBranch = currentGitBranch($gitCwd);

            if ($currentBranch === 'main' || $currentBranch === 'master') {
                return [
                    'decision' => 'deny',
                    'reason' => "Direct commits on `{$currentBranch}` are blocked by project policy. Start a branch from fresh main first: `git checkout main && git pull && git checkout -b feature/<name>`.",
                ];
            }
        }
    }

    return [];
}

/**
 * Split a shell command line into individual command segments on unquoted separators.
 *
 * @return list<string>
 */
function splitShellSegments(string $commandLine): array
{
    $segments = [];
    $current = '';
    $inSingle = false;
    $inDouble = false;
    $escaped = false;
    $length = strlen($commandLine);

    for ($i = 0; $i < $length; $i++) {
        $ch = $commandLine[$i];

        if ($escaped) {
            $current .= $ch;
            $escaped = false;

            continue;
        }

        if ($ch === '\\' && ! $inSingle) {
            $current .= $ch;
            $escaped = true;

            continue;
        }

        if ($ch === "'" && ! $inDouble) {
            $inSingle = ! $inSingle;
            $current .= $ch;

            continue;
        }

        if ($ch === '"' && ! $inSingle) {
            $inDouble = ! $inDouble;
            $current .= $ch;

            continue;
        }

        if (! $inSingle && ! $inDouble) {
            $twoChar = substr($commandLine, $i, 2);

            if ($twoChar === '&&' || $twoChar === '||') {
                if (trim($current) !== '') {
                    $segments[] = trim($current);
                }
                $current = '';
                $i++;

                continue;
            }

            if ($ch === ';' || $ch === '|' || $ch === "\n") {
                if (trim($current) !== '') {
                    $segments[] = trim($current);
                }
                $current = '';

                continue;
            }
        }

        $current .= $ch;
    }

    if (trim($current) !== '') {
        $segments[] = trim($current);
    }

    return $segments;
}

/**
 * Tokenize a single shell command segment while respecting quotes and escapes.
 *
 * @return list<string>
 */
function tokenizeShellSegment(string $segment): array
{
    $tokens = [];
    $current = '';
    $hasToken = false;
    $inSingle = false;
    $inDouble = false;
    $escaped = false;
    $length = strlen($segment);

    for ($i = 0; $i < $length; $i++) {
        $ch = $segment[$i];

        if ($escaped) {
            $current .= $ch;
            $hasToken = true;
            $escaped = false;

            continue;
        }

        if ($ch === '\\' && ! $inSingle) {
            $escaped = true;

            continue;
        }

        if ($ch === "'" && ! $inDouble) {
            $inSingle = ! $inSingle;
            $hasToken = true;

            continue;
        }

        if ($ch === '"' && ! $inSingle) {
            $inDouble = ! $inDouble;
            $hasToken = true;

            continue;
        }

        if (! $inSingle && ! $inDouble && ctype_space($ch)) {
            if ($hasToken) {
                $tokens[] = $current;
                $current = '';
                $hasToken = false;
            }

            continue;
        }

        $current .= $ch;
        $hasToken = true;
    }

    if ($hasToken) {
        $tokens[] = $current;
    }

    return $tokens;
}

/**
 * Parse a git invocation from tokenized shell arguments.
 *
 * @param  list<string>  $tokens
 * @return array{subcommand: string, args: list<string>, directory: ?string}|null
 */
function parseGitInvocation(array $tokens): ?array
{
    $index = 0;
    $count = count($tokens);

    while ($index < $count) {
        $token = $tokens[$index];

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $token) === 1) {
            $index++;

            continue;
        }

        if (in_array($token, ['command', 'env', 'sudo', 'time'], true)) {
            $index++;

            continue;
        }

        break;
    }

    if ($index >= $count) {
        return null;
    }

    $executable = $tokens[$index];

    if ($executable !== 'git' && ! str_ends_with($executable, '/git')) {
        return null;
    }

    $index++;
    $directory = null;
    $optionsWithValue = ['-C', '-c', '--git-dir', '--work-tree', '--namespace', '--config-env', '--super-prefix'];

    while ($index < $count) {
        $token = $tokens[$index];

        if ($token === '--') {
            $index++;

            break;
        }

        if (in_array($token, $optionsWithValue, true)) {
            if ($token === '-C' && isset($tokens[$index + 1])) {
                $directory = $tokens[$index + 1];
            }
            $index += 2;

            continue;
        }

        if (str_starts_with($token, '-C') && strlen($token) > 2) {
            $directory = substr($token, 2);
            $index++;

            continue;
        }

        if (str_starts_with($token, '-')) {
            $index++;

            continue;
        }

        return [
            'subcommand' => $token,
            'args' => array_slice($tokens, $index + 1),
            'directory' => $directory,
        ];
    }

    return null;
}

/**
 * Detect whether a checkout/switch command moves to a feature branch or a protected branch.
 *
 * @param  list<string>  $subArgs
 * @return 'feature'|'protected'|null
 */
function detectBranchSwitch(string $subcommand, array $subArgs): ?string
{
    $count = count($subArgs);

    for ($i = 0; $i < $count; $i++) {
        $arg = $subArgs[$i];

        if ($arg === '--') {
            return null;
        }

        if (in_array($arg, ['-b', '-B', '-c', '-C', '--create', '--force-create'], true)) {
            $target = $subArgs[$i + 1] ?? '';

            if ($target === '') {
                return null;
            }

            return in_array($target, ['main', 'master'], true) ? 'protected' : 'feature';
        }
    }

    if ($subcommand === 'switch' || $subcommand === 'checkout') {
        foreach ($subArgs as $arg) {
            if ($arg === '--') {
                return null;
            }

            if (str_starts_with($arg, '-')) {
                continue;
            }

            if (in_array($arg, ['main', 'master'], true)) {
                return 'protected';
            }

            if ($subcommand === 'switch') {
                return 'feature';
            }

            return null;
        }
    }

    return null;
}

/**
 * @param  list<string>  $subArgs
 */
function isForcePush(array $subArgs): bool
{
    $positional = [];
    $afterDoubleDash = false;

    foreach ($subArgs as $arg) {
        if ($arg === '--') {
            $afterDoubleDash = true;

            continue;
        }

        if (! $afterDoubleDash && str_starts_with($arg, '-')) {
            if (str_starts_with($arg, '-o')) {
                continue;
            }

            if (
                $arg === '--force'
                || $arg === '--force-with-lease'
                || str_starts_with($arg, '--force-with-lease=')
                || $arg === '--force-if-includes'
                || preg_match('/^-[^-]*f/', $arg) === 1
            ) {
                return true;
            }

            continue;
        }

        $positional[] = $arg;
    }

    // Refspecs after the remote name starting with `+` perform a force push (e.g. `git push origin +HEAD:main`).
    foreach (array_slice($positional, 1) as $refspec) {
        if (str_starts_with($refspec, '+')) {
            return true;
        }
    }

    return false;
}

/**
 * @param  list<string>  $subArgs
 */
function isHardReset(array $subArgs): bool
{
    foreach ($subArgs as $arg) {
        if ($arg === '--') {
            return false;
        }

        if ($arg === '--hard') {
            return true;
        }
    }

    return false;
}

/**
 * @param  list<string>  $subArgs
 */
function isDryRunOrHelp(array $subArgs): bool
{
    foreach ($subArgs as $arg) {
        if ($arg === '--') {
            return false;
        }

        if (in_array($arg, ['--dry-run', '--help', '-h'], true)) {
            return true;
        }
    }

    return false;
}

function resolveGitCwd(string $defaultCwd, ?string $override): string
{
    if ($override === null || $override === '') {
        return $defaultCwd;
    }

    if (str_starts_with($override, '/')) {
        return $override;
    }

    return rtrim($defaultCwd, '/').'/'.$override;
}

function currentGitBranch(string $cwd): ?string
{
    if (! is_dir($cwd)) {
        return null;
    }

    $process = proc_open(
        ['git', '-C', $cwd, 'symbolic-ref', '--short', '-q', 'HEAD'],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (! is_resource($process)) {
        return null;
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0 || ! is_string($stdout)) {
        return null;
    }

    $branch = trim($stdout);

    return $branch !== '' ? $branch : null;
}
