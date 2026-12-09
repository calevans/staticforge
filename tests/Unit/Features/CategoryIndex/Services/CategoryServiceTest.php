<?php

declare(strict_types=1);

namespace EICC\StaticForge\Tests\Unit\Features\CategoryIndex\Services;

use EICC\StaticForge\Core\Events\RenderEvent;
use EICC\StaticForge\Features\CategoryIndex\Services\CategoryService;
use EICC\StaticForge\Features\CategoryIndex\Services\ImageService;
use EICC\Utils\Log;
use EICC\StaticForge\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\MockObject\Stub;

class CategoryServiceTest extends UnitTestCase
{
    private CategoryService $service;
    private Log&Stub $logger;
    private ImageService&Stub $imageService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = $this->createStub(Log::class);
        $this->imageService = $this->createStub(ImageService::class);
        $this->service = new CategoryService($this->logger, $this->imageService, $this->container);
    }

    public function testScanCategories(): void
    {
        $discoveredFiles = [
            [
                'path' => '/path/to/tech.md',
                'metadata' => ['type' => 'category', 'title' => 'Technology']
            ],
            [
                'path' => '/path/to/other.md',
                'metadata' => ['title' => 'Other']
            ]
        ];

        $this->setContainerVariable('discovered_files', $discoveredFiles);

        $this->service->scanCategories();
        $categories = $this->service->getCategories();

        $this->assertArrayHasKey('tech', $categories);
        $this->assertEquals('Technology', $categories['tech']->title);
        $this->assertArrayNotHasKey('other', $categories);
    }

    public function testCollectFile(): void
    {
        $this->imageService->method('extractHeroImage')
            ->willReturn('/images/hero.jpg');

        $this->setContainerVariable('OUTPUT_DIR', '/output');

        $event = new RenderEvent(
            name: 'POST_RENDER',
            filePath: '/source/post1.md',
            fileUrl: '',
            metadata: ['title' => 'Post 1', 'category' => 'Tech'],
            renderedContent: '<html>...</html>',
            outputPath: '/output/tech/post1.html',
        );

        $this->service->collectFile($event);

        $category = $this->service->getCategory('tech');

        $this->assertNotNull($category);
        $this->assertNotEmpty($category->files);
        $this->assertEquals('Post 1', $category->files[0]->title);
        // The URL logic in service is simplified to /slug/filename
        // In test input output_path is /output/tech/post1.html, basename is post1.html
        // Service logic: '/' . $slug . '/' . basename($outputPath) -> /tech/post1.html
        $this->assertEquals('/tech/post1.html', $category->files[0]->url);
        $this->assertEquals('/images/hero.jpg', $category->files[0]->image);
    }
}
