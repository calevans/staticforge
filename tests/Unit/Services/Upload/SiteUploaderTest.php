<?php

declare(strict_types=1);

namespace EICC\StaticForge\Tests\Unit\Services\Upload;

use EICC\StaticForge\Core\FileProcessor;
use EICC\StaticForge\Services\Upload\SiteUploader;
use EICC\StaticForge\Services\Upload\SftpClient;
use EICC\StaticForge\Services\Upload\UploadCheckService;
use EICC\StaticForge\Core\Events\UploadCheckFileEvent;
use EICC\StaticForge\Core\EventManager;
use EICC\StaticForge\Tests\Unit\UnitTestCase;
use EICC\Utils\Log;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Component\Console\Output\BufferedOutput;

class SiteUploaderTest extends UnitTestCase
{
    private SiteUploader $uploader;
    private SftpClient&Stub $mockClient;
    private Log&Stub $mockLogger;
    private UploadCheckService&Stub $mockCheckService;
    private EventManager&Stub $mockEventManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockClient = $this->createStub(SftpClient::class);
        $this->mockLogger = $this->createStub(Log::class);
        $this->mockCheckService = $this->createStub(UploadCheckService::class);
        $this->mockEventManager = $this->createStub(EventManager::class);

        $this->uploader = $this->makeUploader($this->mockClient);
    }

    private function makeUploader(SftpClient $client): SiteUploader
    {
        return new SiteUploader(
            $client,
            $this->mockLogger,
            $this->mockCheckService,
            $this->mockEventManager
        );
    }

    public function testGetFilesToUpload(): void
    {
        // Create a temporary directory structure
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');
        mkdir($tmpDir . '/subdir');
        touch($tmpDir . '/subdir/file2.txt');

        try {
            $files = $this->uploader->getFilesToUpload($tmpDir);

            $this->assertCount(2, $files);
            $this->assertContains($tmpDir . '/file1.txt', $files);
            $this->assertContains($tmpDir . '/subdir/file2.txt', $files);
        } finally {
            // Cleanup
            @unlink($tmpDir . '/subdir/file2.txt');
            @rmdir($tmpDir . '/subdir');
            @unlink($tmpDir . '/file1.txt');
            @rmdir($tmpDir);
        }
    }

    public function testGetFilesToUploadExcludesBuildFingerprintFile(): void
    {
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');
        touch($tmpDir . '/' . FileProcessor::BUILD_FINGERPRINT_FILE);

        try {
            $files = $this->uploader->getFilesToUpload($tmpDir);

            $this->assertCount(1, $files);
            $this->assertContains($tmpDir . '/file1.txt', $files);
            $this->assertNotContains($tmpDir . '/' . FileProcessor::BUILD_FINGERPRINT_FILE, $files);
        } finally {
            @unlink($tmpDir . '/file1.txt');
            @unlink($tmpDir . '/' . FileProcessor::BUILD_FINGERPRINT_FILE);
            @rmdir($tmpDir);
        }
    }

    public function testUploadDryRun(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            // SftpClient should read manifest
            $client->method('readFile')->willReturn(null); // No manifest

            // Should NOT upload
            $client->expects($this->never())->method('uploadFile');

            // Hashes
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');

            // Event
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', true, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('[DRY RUN]', $display);
            $this->assertStringContainsString('file1.txt', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadSuccess(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $client->method('readFile')->willReturn(null); // No manifest
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');

            // Pass-through event
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->expects($this->once())
                ->method('uploadFile')
                ->with($tmpDir . '/file1.txt', '/remote/file1.txt')
                ->willReturn(true);

            // Manifest update
            $client->expects($this->atLeastOnce())
                ->method('putContent'); // For manifest and .htaccess

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Upload complete: 1 files uploaded, 0 errors', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadFailure(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $client->method('readFile')->willReturn(null);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->expects($this->once())
                ->method('uploadFile')
                ->willReturn(false);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(1, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Failed to upload: file1.txt', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadMigratesLegacyListFormatManifest(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();
            $output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);

            // Legacy manifest format: a flat JSON list of paths instead of a map
            $client->method('readFile')->willReturn(json_encode(['file1.txt', 'old-file.txt']));
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            // Since legacy manifest maps to null hashes, the file should be re-uploaded
            $client->method('deleteFile')->willReturn(true);
            $client->expects($this->once())
                ->method('uploadFile')
                ->willReturn(true);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Upgrading manifest from legacy list format', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadHandlesInvalidManifestJson(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            // Malformed JSON content for the manifest
            $client->method('readFile')->willReturn('{not valid json');
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->expects($this->once())
                ->method('uploadFile')
                ->willReturn(true);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Invalid manifest format', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testFailedUploadOfChangedFileNeverDeletesAnything(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/changed.html');

        try {
            $output = new BufferedOutput();

            // changed.html is in the old manifest with a different hash, so it is re-uploaded;
            // stale.html no longer exists locally. The re-upload fails.
            $client->method('readFile')->willReturn(json_encode([
                'changed.html' => 'oldhash',
                'stale.html' => 'oldhash',
            ]));
            $this->mockCheckService->method('calculateHash')->willReturn('newhash');
            $this->mockEventManager->method('fire')->willReturnArgument(1);
            $client->method('uploadFile')->willReturn(false);

            $client->expects($this->never())->method('deleteFile');
            $client->expects($this->never())->method('putContent');

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertSame(1, $errorCount);
            $this->assertStringContainsString('skipping remote deletions', $output->fetch());
        } finally {
            unlink($tmpDir . '/changed.html');
            rmdir($tmpDir);
        }
    }

    public function testFailedUploadOfNewFileAlsoSkipsDeletions(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/new.html');

        try {
            $client->method('readFile')->willReturn(json_encode(['stale.html' => 'oldhash']));
            $this->mockCheckService->method('calculateHash')->willReturn('hash');
            $this->mockEventManager->method('fire')->willReturnArgument(1);
            $client->method('uploadFile')->willReturn(false);

            $client->expects($this->never())->method('deleteFile');

            $this->assertSame(1, $this->uploader->upload($tmpDir, '/remote', false, new BufferedOutput()));
        } finally {
            unlink($tmpDir . '/new.html');
            rmdir($tmpDir);
        }
    }

    public function testDryRunNeverDeletesStaleFiles(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $client->method('readFile')->willReturn(json_encode([
                'file1.txt' => 'hash123',
                'stale.html' => 'oldhash',
            ]));
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->expects($this->never())->method('deleteFile');

            $this->uploader->upload($tmpDir, '/remote', true, new BufferedOutput());
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadIgnoresManifestEntriesOutsideRemotePath(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            // A tampered remote manifest: only old/stale.txt is a legitimate stale file. The rest
            // would delete outside /remote, the whole tree, or files this class manages itself.
            $client->method('readFile')->willReturn(json_encode([
                'file1.txt' => 'hash123',
                '../../etc/passwd' => 'x',
                '/etc/hosts' => 'x',
                'sub\\..\\..\\secret' => 'x',
                'C:/boot.ini' => 'x',
                '.' => 'x',
                './.' => 'x',
                '.htaccess' => 'x',
                'staticforge-manifest.json' => 'x',
                'old/stale.txt' => 'x',
            ]));
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->expects($this->once())
                ->method('deleteFile')
                ->with('/remote/old/stale.txt')
                ->willReturn(true);

            $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertSame(6, substr_count($output->fetch(), 'Ignoring unsafe manifest entry'));
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadCleansUpStaleRemoteFiles(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();
            $output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);

            // Old manifest has a file that no longer exists locally
            $client->method('readFile')->willReturn(json_encode([
                'file1.txt' => 'hash123',
                'stale-file.txt' => 'oldhash',
            ]));
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            // file1.txt is unchanged, so it should not be re-uploaded
            $client->expects($this->never())->method('uploadFile');

            // The stale file should be deleted from remote
            $client->expects($this->once())
                ->method('deleteFile')
                ->with('/remote/stale-file.txt')
                ->willReturn(true);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Cleaning up 1 stale files', $display);
            $this->assertStringContainsString('Deleted: stale-file.txt', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadReportsFailedStaleFileDeletion(): void
    {
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $this->mockClient->method('readFile')->willReturn(json_encode([
                'file1.txt' => 'hash123',
                'stale-file.txt' => 'oldhash',
            ]));
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $this->mockClient->method('deleteFile')->willReturn(false);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(1, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Failed to delete: stale-file.txt', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadDryRunDoesNotDeleteStaleFiles(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $client->method('readFile')->willReturn(json_encode([
                'file1.txt' => 'hash123',
                'stale-file.txt' => 'oldhash',
            ]));
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->expects($this->never())->method('deleteFile');

            $errorCount = $this->uploader->upload($tmpDir, '/remote', true, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('[DRY RUN] Would delete: stale-file.txt', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadRespectsPluginHandledFile(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $client->method('readFile')->willReturn(null);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');

            // Plugin (e.g. S3 feature) claims it handled the upload itself
            $this->mockEventManager->method('fire')->willReturnCallback(
                function (string $eventName, UploadCheckFileEvent $event) {
                    $event->handled = true;
                    return $event;
                }
            );

            // Since the plugin handled it, our own client should never be asked to upload
            $client->expects($this->never())->method('uploadFile');

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadRespectsPluginSkipUpload(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();
            $output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);

            $client->method('readFile')->willReturn(null);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');

            $this->mockEventManager->method('fire')->willReturnCallback(
                function (string $eventName, UploadCheckFileEvent $event) {
                    $event->skipUpload = true;
                    return $event;
                }
            );

            $client->expects($this->never())->method('uploadFile');

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('Skipped by plugin: file1.txt', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadWithNoFilesReportsNothingToUpload(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);

        try {
            $output = new BufferedOutput();

            $client->expects($this->never())->method('readFile');

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString('No files to upload', $display);
        } finally {
            rmdir($tmpDir);
        }
    }

    public function testUploadSkipsManifestUpdateWhenErrorsOccurred(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $client->method('readFile')->willReturn(null);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);

            $client->method('uploadFile')->willReturn(false);

            // Manifest must not be written when upload errors occurred,
            // so the failed file is retried on the next run.
            $client->expects($this->never())->method('putContent');

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(1, $errorCount);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadCreatesHtaccessToSecureManifestWhenNoneExists(): void
    {
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();
            $output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);

            $this->mockClient->method('readFile')->willReturn(null);
            $this->mockClient->method('fileExists')->willReturn(false);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);
            $this->mockClient->method('uploadFile')->willReturn(true);

            $htaccessWritten = false;
            $this->mockClient->method('putContent')->willReturnCallback(
                function (string $path, string $content) use (&$htaccessWritten) {
                    if (str_ends_with($path, '.htaccess')) {
                        $htaccessWritten = str_contains($content, 'Require all denied');
                    }
                    return true;
                }
            );

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $this->assertTrue($htaccessWritten, '.htaccess should have been written with the security block');
            $display = $output->fetch();
            $this->assertStringContainsString('Creating .htaccess to secure manifest', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadAppendsToExistingHtaccessWhenNotAlreadySecured(): void
    {
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();
            $output->setVerbosity(BufferedOutput::VERBOSITY_VERBOSE);

            $this->mockClient->method('readFile')->willReturnCallback(function (string $path) {
                if (str_ends_with($path, '.htaccess')) {
                    return "# existing rules\n";
                }
                return null; // No manifest yet
            });
            $this->mockClient->method('fileExists')->willReturn(true);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);
            $this->mockClient->method('uploadFile')->willReturn(true);

            $htaccessWritten = false;
            $this->mockClient->method('putContent')->willReturnCallback(
                function (string $path, string $content) use (&$htaccessWritten) {
                    if (str_ends_with($path, '.htaccess')) {
                        $htaccessWritten = str_contains($content, '# existing rules')
                            && str_contains($content, 'Require all denied');
                    }
                    return true;
                }
            );

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $this->assertTrue($htaccessWritten, '.htaccess should preserve existing rules and add the security block');
            $display = $output->fetch();
            $this->assertStringContainsString('Securing manifest in existing .htaccess', $display);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadSkipsHtaccessUpdateWhenAlreadySecured(): void
    {
        $client = $this->createMock(SftpClient::class);
        $this->uploader = $this->makeUploader($client);
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $client->method('readFile')->willReturnCallback(function (string $path) {
                if (str_ends_with($path, '.htaccess')) {
                    return "<Files \"staticforge-manifest.json\">\n    Require all denied\n</Files>\n";
                }
                return null;
            });
            $client->method('fileExists')->willReturn(true);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);
            $client->method('uploadFile')->willReturn(true);

            // putContent should only be called once, for the manifest itself,
            // not for the already-secured .htaccess
            $client->expects($this->once())
                ->method('putContent')
                ->with($this->stringContains('staticforge-manifest.json'))
                ->willReturn(true);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }

    public function testUploadWarnsWhenHtaccessExistsButCannotBeRead(): void
    {
        $tmpDir = sys_get_temp_dir() . '/staticforge_test_' . uniqid();
        mkdir($tmpDir);
        touch($tmpDir . '/file1.txt');

        try {
            $output = new BufferedOutput();

            $this->mockClient->method('readFile')->willReturnCallback(function (string $path) {
                if (str_ends_with($path, '.htaccess')) {
                    return null; // Exists but unreadable
                }
                return null;
            });
            $this->mockClient->method('fileExists')->willReturn(true);
            $this->mockCheckService->method('calculateHash')->willReturn('hash123');
            $this->mockEventManager->method('fire')->willReturnArgument(1);
            $this->mockClient->method('uploadFile')->willReturn(true);

            $errorCount = $this->uploader->upload($tmpDir, '/remote', false, $output);

            $this->assertEquals(0, $errorCount);
            $display = $output->fetch();
            $this->assertStringContainsString(
                '.htaccess exists but cannot be read. Skipping security update.',
                $display
            );
        } finally {
            unlink($tmpDir . '/file1.txt');
            rmdir($tmpDir);
        }
    }
}
