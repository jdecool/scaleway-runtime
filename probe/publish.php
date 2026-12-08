<?php

declare(strict_types=1);

/*
 * Writes the Function Runtime Catalogue published on GitHub Pages into the given directory: function-runtimes.json,
 * which applications download, and index.html, its human-readable summary. Both come from
 * resources/function-runtimes.php, which a test keeps generated from tests/Fixtures/FunctionRuntimes: see
 * docs/probe-results.md#function-runtime-catalogue.
 */

use JDecool\ScalewayRuntime\FunctionRuntimeCatalogue;
use JDecool\ScalewayRuntime\FunctionRuntimeCataloguePage;

require __DIR__.'/../vendor/autoload.php';

$dir = $argv[1] ?? null;
if (null === $dir || '' === $dir) {
    fwrite(\STDERR, "Usage: php probe/publish.php <output-directory>\n");
    exit(1);
}
if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
    fwrite(\STDERR, \sprintf("Cannot create \"%s\".\n", $dir));
    exit(1);
}

$catalogue = FunctionRuntimeCatalogue::load();
foreach ([basename(FunctionRuntimeCatalogue::URL) => $catalogue->toJson(), 'index.html' => new FunctionRuntimeCataloguePage($catalogue)->render()] as $file => $content) {
    if (false === file_put_contents($dir.'/'.$file, $content)) {
        fwrite(\STDERR, \sprintf("Cannot write \"%s/%s\".\n", $dir, $file));
        exit(1);
    }
}
