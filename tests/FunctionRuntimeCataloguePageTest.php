<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime\Tests;

use JDecool\ScalewayRuntime\FunctionRuntimeCatalogue;
use JDecool\ScalewayRuntime\FunctionRuntimeCataloguePage;
use PHPUnit\Framework\TestCase;

final class FunctionRuntimeCataloguePageTest extends TestCase
{
    private \Dom\HTMLDocument $page;

    protected function setUp(): void
    {
        $this->page = \Dom\HTMLDocument::createFromString(new FunctionRuntimeCataloguePage(new FunctionRuntimeCatalogue([
            'php84' => ['measuredAt' => '2026-11-22T11:47:13Z', 'php' => '8.4.28', 'extensions' => ['ext-zip' => '1.22.4', 'ext-<b>' => '1.0', 'ext-apcu' => '5.1.24']],
            'php85' => ['measuredAt' => '2026-12-08T05:40:21Z', 'php' => '8.5.0', 'extensions' => ['ext-zip' => '1.22.6', 'ext-<b>' => '1.0']],
        ]))->render());
    }

    public function testHeadersNameEachFunctionRuntimeWithItsPhpVersionAndMeasurementDate(): void
    {
        self::assertSame(
            ['Extension', 'php84PHP 8.4.28measured 2026-11-22', 'php85PHP 8.5.0measured 2026-12-08'],
            $this->texts('thead th'),
        );
        self::assertSame('2026-12-08T05:40:21Z', $this->page->querySelector('thead th:last-child time')?->getAttribute('datetime'));
    }

    public function testExtensionsOfAllFunctionRuntimesAreListedAlphabetically(): void
    {
        self::assertSame(['ext-<b>', 'ext-apcu', 'ext-zip'], $this->texts('tbody th'));
    }

    public function testOnlyAnExtensionAbsentFromAFunctionRuntimeMarksItsRow(): void
    {
        self::assertSame(['ext-apcu'], $this->texts('tbody tr.partial th'));
        self::assertSame(['5.1.24'], $this->texts('tbody tr.partial td:nth-child(2):not(.absent)'));
        self::assertSame(['-'], $this->texts('tbody tr.partial td.absent:nth-child(3) [aria-hidden="true"]'));
        self::assertSame(['1.22.4', '1.22.6'], $this->texts('tbody tr:last-child td'));
    }

    public function testLinksTheJsonNextToItAndTheRepository(): void
    {
        self::assertSame(
            ['function-runtimes.json', 'https://github.com/jdecool/scaleway-runtime'],
            array_map(static fn (\Dom\Element $link): ?string => $link->getAttribute('href'), iterator_to_array($this->page->querySelectorAll('a'))),
        );
    }

    public function testTheFilterStaysHiddenUntilItsScriptShowsIt(): void
    {
        self::assertTrue($this->page->querySelector('label:has(#filter)')?->hasAttribute('hidden'));
    }

    public function testValuesAreEscaped(): void
    {
        self::assertNull($this->page->querySelector('tbody b'));
        self::assertStringContainsString('<th scope="row">ext-&lt;b&gt;</th>', $this->page->saveHtml());
    }

    /**
     * @return list<string>
     */
    private function texts(string $selector): array
    {
        return array_map(static fn (\Dom\Element $element): string => (string) $element->textContent, array_values(iterator_to_array($this->page->querySelectorAll($selector))));
    }
}
