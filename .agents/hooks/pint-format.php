#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Antigravity PostToolUse hook that auto-formats edited PHP files with Laravel Pint.
 */
$rawInput = stream_get_contents(STDIN);

if (! is_string($rawInput) || trim($rawInput) === '') {
    echo "{}\n";
    exit(0);
}

$payload = json_decode($rawInput, true);

if (! is_array($payload) || ! empty($payload['error'])) {
    echo "{}\n";
    exit(0);
}

$args = $payload['toolCall']['args'] ?? null;

if (! is_array($args)) {
    echo "{}\n";
    exit(0);
}

$filePath = $args['Path']
    ?? $args['path']
    ?? $args['TargetFile']
    ?? $args['targetFile']
    ?? $args['file_path']
    ?? $args['filePath']
    ?? '';

if (! is_string($filePath) || trim($filePath) === '') {
    echo "{}\n";
    exit(0);
}

$repoRoot = realpath(dirname(__DIR__, 2));

if ($repoRoot === false) {
    echo "{}\n";
    exit(0);
}

$cwd = is_string($payload['cwd'] ?? null) && $payload['cwd'] !== '' ? $payload['cwd'] : $repoRoot;
$candidatePath = str_starts_with($filePath, '/') ? $filePath : rtrim($cwd, '/').'/'.$filePath;
$resolvedFile = realpath($candidatePath);

if (
    $resolvedFile === false
    || ! is_file($resolvedFile)
    || ! str_ends_with($resolvedFile, '.php')
    || str_ends_with($resolvedFile, '.blade.php')
) {
    echo "{}\n";
    exit(0);
}

$repoPrefix = rtrim($repoRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

if (! str_starts_with($resolvedFile, $repoPrefix)) {
    echo "{}\n";
    exit(0);
}

$relativePath = substr($resolvedFile, strlen($repoPrefix));

if (
    str_starts_with($relativePath, 'vendor'.DIRECTORY_SEPARATOR)
    || str_starts_with($relativePath, 'storage'.DIRECTORY_SEPARATOR)
) {
    echo "{}\n";
    exit(0);
}

$pintBinary = $repoRoot.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pint';

if (! is_file($pintBinary)) {
    echo "{}\n";
    exit(0);
}

$process = proc_open(
    [PHP_BINARY, $pintBinary, $resolvedFile, '--quiet'],
    [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ],
    $pipes,
    $repoRoot
);

if (is_resource($process)) {
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
}

echo "{}\n";
exit(0);
