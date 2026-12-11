<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime\Tests;

use JDecool\ScalewayRuntime\FunctionRuntimeCatalogue;
use JDecool\ScalewayRuntime\ProjectPage;
use PHPUnit\Framework\TestCase;

final class ProjectPageTest extends TestCase
{
    private \Dom\HTMLDocument $page;

    protected function setUp(): void
    {
        $this->page = \Dom\HTMLDocument::createFromString(new ProjectPage(new FunctionRuntimeCatalogue([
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

    public function testPresentsTheProjectBeforeTheCatalogueSection(): void
    {
        self::assertSame(['Scaleway Runtime'], $this->texts('h1'));
        self::assertSame(['Function Runtime Catalogue'], $this->texts('h2#function-runtime-catalogue'));
        self::assertSame("composer require jdecool/scaleway-runtime\nvendor/bin/scaleway-init", $this->texts('pre code')[0]);
        self::assertNotNull($this->page->querySelector('h2#function-runtime-catalogue ~ .scroll table'));
    }

    public function testHeaderLinksTheProjectAndTheCatalogue(): void
    {
        self::assertSame(
            [
                'https://github.com/jdecool/scaleway-runtime/blob/main/docs/README.md',
                'https://github.com/jdecool/scaleway-runtime/tree/main/example',
                '#function-runtime-catalogue',
                'https://packagist.org/packages/jdecool/scaleway-runtime',
                'https://github.com/jdecool/scaleway-runtime',
            ],
            $this->hrefs('header nav a'),
        );
    }

    public function testInstallationLeadsToTheDocumentationThenTheReadme(): void
    {
        self::assertSame(
            ['https://github.com/jdecool/scaleway-runtime/blob/main/docs/README.md', 'https://github.com/jdecool/scaleway-runtime#readme'],
            $this->hrefs('.hero .command ~ ul a'),
        );
    }

    public function testShowsTheHandlerStubScalewayInitWrites(): void
    {
        self::assertSame(rtrim((string) file_get_contents(__DIR__.'/../resources/handler.php')), $this->texts('figure pre code')[0]);
    }

    public function testLinksTheJsonNextToThePage(): void
    {
        self::assertSame(['function-runtimes.json'], $this->hrefs('h2#function-runtime-catalogue ~ p a'));
    }

    /**
     * @return list<?string>
     */
    private function hrefs(string $selector): array
    {
        return array_map(static fn (\Dom\Element $link): ?string => $link->getAttribute('href'), array_values(iterator_to_array($this->page->querySelectorAll($selector))));
    }

    public function testDescribesItselfToSearchEnginesAndLinkPreviews(): void
    {
        $title = 'Scaleway Runtime - Symfony Runtime for Scaleway Serverless Functions';
        $url = 'https://jdecool.github.io/scaleway-runtime/';
        self::assertSame($title, $this->page->title);
        self::assertSame($url, $this->page->querySelector('link[rel="canonical"]')?->getAttribute('href'));
        $description = $this->page->querySelector('meta[name="description"]')?->getAttribute('content');
        self::assertStringStartsWith('A Symfony Runtime that runs unchanged Symfony and PHP applications', (string) $description);
        self::assertSame(
            ['og:type' => 'website', 'og:site_name' => 'Scaleway Runtime', 'og:title' => $title, 'og:description' => $description, 'og:url' => $url],
            array_column(array_map(static fn (\Dom\Element $meta): array => [$meta->getAttribute('property'), $meta->getAttribute('content')], iterator_to_array($this->page->querySelectorAll('meta[property]'))), 1, 0),
        );
        self::assertSame('summary', $this->page->querySelector('meta[name="twitter:card"]')?->getAttribute('content'));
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
