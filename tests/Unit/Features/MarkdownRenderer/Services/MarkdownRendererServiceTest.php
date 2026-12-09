<?php

declare(strict_types=1);

namespace EICC\StaticForge\Tests\Unit\Features\MarkdownRenderer\Services;

use EICC\StaticForge\Core\Events\RenderEvent;
use EICC\StaticForge\Core\EventManager;
use EICC\StaticForge\Features\MarkdownRenderer\ContentExtractor;
use EICC\StaticForge\Features\MarkdownRenderer\MarkdownProcessor;
use EICC\StaticForge\Features\MarkdownRenderer\Services\MarkdownRendererService;
use EICC\StaticForge\Services\TemplateRenderer;
use EICC\StaticForge\Tests\Unit\UnitTestCase;
use EICC\Utils\Container;
use EICC\Utils\Log;

class MarkdownRendererServiceTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Create a fresh container to avoid conflicts with bootstrapped services
        $this->container = new Container();
        $this->container->add('logger', $this->createStub(Log::class));
    }

    public function testProcessMarkdownFile(): void
    {
        $filePath = '/tmp/test.md';
        $content = '# Hello';
        $htmlContent = '<h1>Hello</h1>';
        $renderedContent = '<html><h1>Hello</h1></html>';
        $expectedContent = "<html>\n    <h1>\n        Hello\n    </h1>\n</html>";

        $markdownProcessor = $this->createMock(MarkdownProcessor::class);
        $contentExtractor = $this->createMock(ContentExtractor::class);
        $templateRenderer = $this->createMock(TemplateRenderer::class);
        $eventManager = $this->createMock(EventManager::class);

        $this->container->add(EventManager::class, $eventManager);

        $service = new MarkdownRendererService(
            $this->container->get('logger'),
            $markdownProcessor,
            $contentExtractor,
            $templateRenderer,
            $eventManager,
            $this->container
        );

        // Mock ContentExtractor
        $contentExtractor->expects($this->once())
            ->method('extractMarkdownContent')
            ->with($content)
            ->willReturn($content);

        // Mock MarkdownProcessor
        $markdownProcessor->expects($this->once())
            ->method('convert')
            ->with($content)
            ->willReturn($htmlContent);

        // Mock EventManager: mutate the sub-event's metadata as a real listener would
        $eventManager->expects($this->once())
            ->method('fire')
            ->with('MARKDOWN_CONVERTED', $this->isInstanceOf(RenderEvent::class))
            ->willReturnCallback(function (string $name, RenderEvent $event) {
                $event->metadata['title'] = 'Hello';
                return $event;
            });

        // Mock TemplateRenderer
        $templateRenderer->expects($this->once())
            ->method('render')
            ->willReturn($renderedContent);

        // Mock Container for output path generation
        $this->setContainerVariable('SOURCE_DIR', '/tmp');
        $this->setContainerVariable('OUTPUT_DIR', '/tmp/output');

        $event = new RenderEvent(
            name: 'RENDER',
            filePath: $filePath,
            fileUrl: '/test/',
            metadata: [],
            extra: ['file_content' => $content],
        );

        $service->processMarkdownFile($event);

        $this->assertSame($expectedContent, $event->renderedContent);
        $this->assertSame('/tmp/output/test.html', $event->outputPath);
    }
}
