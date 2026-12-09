<?php

declare(strict_types=1);

namespace EICC\StaticForge\Tests\Unit\Features\Search;

use EICC\StaticForge\Core\Events\RenderEvent;
use EICC\StaticForge\Core\OutputWriter;
use EICC\StaticForge\Features\Search\Services\SearchIndexService;
use EICC\Utils\Container;
use EICC\Utils\Log;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

class SearchIndexServiceTest extends TestCase
{
    private SearchIndexService $service;
    private Container&Stub $container;
    private Log&Stub $logger;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/staticforge_search_test_' . uniqid();
        mkdir($this->tempDir);

        $this->logger = $this->createStub(Log::class);
        $this->container = $this->createStub(Container::class);

        // OutputWriter needs its own real container (just for OUTPUT_DIR),
        // separate from the mocked $this->container passed into the
        // service's constructor.
        $realContainer = new Container();
        $realContainer->setVariable('OUTPUT_DIR', $this->tempDir);
        $outputWriter = new OutputWriter($realContainer, $this->logger);

        $this->service = new SearchIndexService($this->logger, $outputWriter, $this->container);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $this->recursiveRemove($this->tempDir);
        }
    }

    private function recursiveRemove(string $dir): void
    {
        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            (is_dir("$dir/$file")) ? $this->recursiveRemove("$dir/$file") : unlink("$dir/$file");
        }
        rmdir($dir);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readSearchIndex(): array
    {
        $contents = file_get_contents($this->tempDir . '/search.json');
        $this->assertNotFalse($contents, 'Expected search.json to be readable');

        $json = json_decode($contents, true);
        $this->assertIsArray($json);

        return $json;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function makeEvent(?string $outputPath, string $renderedContent, array $metadata = []): RenderEvent
    {
        return new RenderEvent(
            name: 'POST_RENDER',
            filePath: '',
            fileUrl: '',
            metadata: $metadata,
            renderedContent: $renderedContent,
            outputPath: $outputPath,
        );
    }

    public function testSearchIndexIsWrittenCompactWithUnicodeAndSlashesUnescaped(): void
    {
        $this->container->method("getVariable")
            ->willReturnMap([
                ["site_config", []],
                ["OUTPUT_DIR", $this->tempDir],
                ["SITE_BASE_URL", "https://example.com"]
            ]);

        $this->service->collectPage($this->makeEvent(
            $this->tempDir . "/cafe.html",
            "<h1>Café 😀</h1><p>Naïve résumé.</p>",
            ["title" => "Café 😀"],
        ));
        $this->service->buildIndex();

        $raw = (string) file_get_contents($this->tempDir . "/search.json");

        $this->assertStringNotContainsString("\n", $raw, "Index must not be pretty printed");
        $this->assertStringNotContainsString("\\u00e9", $raw);
        $this->assertStringContainsString("Café", $raw);
        $this->assertStringContainsString("https://example.com/cafe.html", $raw);
        $this->assertStringNotContainsString("https:\\/\\/", $raw);
        $this->assertSame("Café 😀", $this->readSearchIndex()[0]["title"]);
    }

    public function testEmptyIndexIsValidJson(): void
    {
        $this->container->method("getVariable")
            ->willReturnMap([
                ["site_config", []],
                ["OUTPUT_DIR", $this->tempDir],
                ["SITE_BASE_URL", "https://example.com"],
            ]);

        $this->service->buildIndex();

        $this->assertSame("[]", file_get_contents($this->tempDir . "/search.json"));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function shippedSearchScripts(): array
    {
        $dir = dirname(__DIR__, 4) . "/src/Features/Search/assets/js";

        return ["minisearch" => [$dir . "/search.js"], "fuse" => [$dir . "/search-fuse.js"]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider("shippedSearchScripts")]
    public function testShippedSearchScriptsRenderResultsSafelyAndStayQuiet(string $path): void
    {
        $js = (string) file_get_contents($path);

        $this->assertStringNotContainsString("innerHTML", $js, "Results must be built with textContent");
        $this->assertStringNotContainsString("console.log", $js);
        $this->assertStringContainsString("textContent", $js);
    }

    public function testCollectPageAddsDocument(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/test.html',
            '<h1>Test Page</h1><p>This is content.</p>',
            ['title' => 'Test Page', 'tags' => ['foo', 'bar']],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $this->assertFileExists($this->tempDir . '/search.json');
        $json = $this->readSearchIndex();

        $this->assertCount(1, $json);
        $this->assertEquals('Test Page', $json[0]['title']);
        $this->assertEquals('Test Page', $json[0]['pageTitle']);
        $this->assertEquals('This is content.', $json[0]['text']);
        $this->assertEquals('https://example.com/test.html', $json[0]['url']);
        $this->assertEquals('foo bar', $json[0]['tags']);
    }

    public function testCollectPageStampsEveryHeadingSectionWithThePageTitle(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/nerd-herding.html',
            '<h2 id="speaking">Speaking</h2><p>Conference talks.</p>'
                . '<h2 id="invest">Invest in your Nerds</h2><p>More conference notes.</p>',
            ['title' => 'Nerd herding'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(2, $json);

        $this->assertSame('Speaking', $json[0]['title']);
        $this->assertSame('Nerd herding', $json[0]['pageTitle']);
        $this->assertSame('https://example.com/nerd-herding.html#speaking', $json[0]['url']);

        $this->assertSame('Invest in your Nerds', $json[1]['title']);
        $this->assertSame('Nerd herding', $json[1]['pageTitle']);
        $this->assertSame('https://example.com/nerd-herding.html#invest', $json[1]['url']);
    }

    public function testSkipsPageWithSearchIndexFalse(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/hidden.html',
            'Content',
            ['title' => 'Hidden Page', 'search_index' => false],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $this->assertFileExists($this->tempDir . '/search.json');
        $json = $this->readSearchIndex();

        $this->assertCount(0, $json);
    }

    public function testSkipsExcludedPaths(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', ['search' => ['exclude_paths' => ['/tags/']]]],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/tags/foo.html',
            'Content',
            ['title' => 'Tag Page'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(0, $json);
    }

    public function testSkipsExcludeContentInPaths(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', ['search' => ['exclude_content_in' => ['/drafts/']]]],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/drafts/foo.html',
            'Content',
            ['title' => 'Draft Page'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(0, $json);
    }

    public function testCollectPageSkipsWhenOutputPathIsNull(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(null, 'Content', ['title' => 'No Output']);

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(0, $json);
    }

    public function testCollectPageHandlesStringTags(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/csv.html',
            '<p>Some content here.</p>',
            ['title' => 'CSV Tags', 'tags' => 'foo, bar, baz'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(1, $json);
        $this->assertSame('foo bar baz', $json[0]['tags']);
    }

    public function testCollectPageSkipsEmptySections(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/headings.html',
            '<h2 id="empty-one"></h2><h2 id="empty-two"></h2>',
            ['title' => 'Headings Only'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(0, $json);
    }

    public function testCollectPageHandlesEmptyHtmlContent(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $event = $this->makeEvent($this->tempDir . '/empty.html', '', ['title' => 'Empty']);

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(0, $json);
    }

    public function testCollectPageWithMarkersExcludesTextOutsideTheMarkers(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        $fullPage = '<html><body><nav>Home | About | Contact</nav>'
            . '<!--sf:content--><p>Only this belongs in the index.</p><!--/sf:content-->'
            . '<footer>Site footer text</footer></body></html>';

        $event = $this->makeEvent(
            $this->tempDir . '/marked.html',
            $fullPage,
            ['title' => 'Marked Page'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(1, $json);
        $this->assertStringContainsString('Only this belongs in the index.', $json[0]['text']);
        $this->assertStringNotContainsString('Home | About | Contact', $json[0]['text']);
        $this->assertStringNotContainsString('Site footer text', $json[0]['text']);
    }

    public function testCollectPageWithoutMarkersExcludesNavAsideHeaderAndFooterChrome(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', 'https://example.com']
            ]);

        // No sf:content markers - the fallback chrome stripping must handle it.
        $unmarkedPage = '<html><body>'
            . '<header>Site Header</header>'
            . '<nav>Home | About | Contact</nav>'
            . '<aside>Sidebar widget text</aside>'
            . '<p>The real article body.</p>'
            . '<footer>Site footer text</footer>'
            . '</body></html>';

        $event = $this->makeEvent(
            $this->tempDir . '/unmarked.html',
            $unmarkedPage,
            ['title' => 'Unmarked Page'],
        );

        $this->service->collectPage($event);
        $this->service->buildIndex();

        $json = $this->readSearchIndex();
        $this->assertCount(1, $json);
        $this->assertStringContainsString('The real article body.', $json[0]['text']);
        $this->assertStringNotContainsString('Site Header', $json[0]['text']);
        $this->assertStringNotContainsString('Home | About | Contact', $json[0]['text']);
        $this->assertStringNotContainsString('Sidebar widget text', $json[0]['text']);
        $this->assertStringNotContainsString('Site footer text', $json[0]['text']);
    }

    public function testBuildIndexLogsErrorWhenOutputDirNotSet(): void
    {
        $this->container->method('getVariable')->willReturn(null);

        $logger = $this->createMock(Log::class);
        $logger->expects($this->once())
            ->method('log')
            ->with('ERROR', $this->stringContains('OUTPUT_DIR not set'));

        $realContainer = new Container();
        $realContainer->setVariable('OUTPUT_DIR', $this->tempDir);
        $service = new SearchIndexService($logger, new OutputWriter($realContainer, $logger), $this->container);

        $service->buildIndex();
    }

    public function testCollectPageThrowsWhenSiteBaseUrlNotSet(): void
    {
        $this->container->method('getVariable')
            ->willReturnMap([
                ['site_config', []],
                ['OUTPUT_DIR', $this->tempDir],
                ['SITE_BASE_URL', null],
            ]);

        $event = $this->makeEvent(
            $this->tempDir . '/test.html',
            '<p>Content</p>',
            ['title' => 'Test'],
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SITE_BASE_URL not set in container');

        $this->service->collectPage($event);
    }
}
