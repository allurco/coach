<?php

use Symfony\Component\Finder\Finder;

it('does not hardcode concrete Laravel\\Ai\\Enums\\Lab providers anywhere in app/', function () {
    $finder = Finder::create()
        ->files()
        ->in([
            base_path('app/Agent'),
            base_path('app/Console'),
            base_path('app/Domains'),
        ])
        ->name('*.php');

    $offenders = [];

    foreach ($finder as $file) {
        $contents = $file->getContents();

        if (preg_match('/\bLab::[A-Za-z]+\b/', $contents) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});
