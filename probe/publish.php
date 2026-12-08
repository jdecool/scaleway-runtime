<?php

declare(strict_types=1);

/*
 * Prints the Function Runtime Catalogue as the JSON published on GitHub Pages, from resources/function-runtimes.php,
 * which a test keeps generated from tests/Fixtures/FunctionRuntimes: see docs/probe-results.md#function-runtime-catalogue.
 */

use JDecool\ScalewayRuntime\FunctionRuntimeCatalogue;

require __DIR__.'/../vendor/autoload.php';

echo FunctionRuntimeCatalogue::load()->toJson();
