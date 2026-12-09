<?php

declare(strict_types=1);

namespace EICC\StaticForge\Features\MenuBuilder\Services;

use EICC\Utils\Log;

class MenuScanner
{
    public function __construct(
        private MenuStructureBuilder $structureBuilder,
        private Log $logger
    ) {
    }

    /**
     * @param array<int, array{path: string, url: string, metadata: array<string, mixed>}> $discoveredFiles
     * @return array<int, array<int|string, mixed>>
     */
    public function scanFilesForMenus(array $discoveredFiles): array
    {
        $menuData = [];

        foreach ($discoveredFiles as $fileData) {
            $this->processFileForMenu($fileData, $menuData);
        }

        return $menuData;
    }

    /**
     * Process a single file to extract menu entries
     *
     * @param array{path: string, url: string, metadata: array<string, mixed>} $fileData File data from discovery
     * @param array<int, array<int|string, mixed>> $menuData Menu data structure passed by reference
     */
    private function processFileForMenu(array $fileData, array &$menuData): void
    {
        $metadata = $fileData['metadata'];

        // YAML reads `menu: 1` as an int and `menu: 1.2` as a float.
        if (isset($metadata['menu']) && is_scalar($metadata['menu'])) {
            $menuPositions = $this->structureBuilder->parseMenuValue((string)$metadata['menu']);

            foreach ($menuPositions as $position) {
                // YAML reads `title: 1984` as an int
                $title = is_scalar($metadata['title'] ?? null)
                    ? (string)$metadata['title']
                    : $this->extractTitleFromFile($fileData['path']);

                $this->structureBuilder->addMenuEntry($position, $fileData, $title, $menuData);
            }
        }
    }

    private function extractTitleFromFile(string $filePath): string
    {
        // The warning is replaced by the log entry below, which names the file and the fallback.
        $content = @file_get_contents($filePath);
        if ($content === false) {
            $this->logger->log(
                'WARNING',
                "MenuBuilder: could not read {$filePath}; using its file name as the menu title"
            );
            return ucfirst(pathinfo($filePath, PATHINFO_FILENAME));
        }

        $extension = pathinfo($filePath, PATHINFO_EXTENSION);

        if ($extension === 'md') {
            // Try to get title from frontmatter
            if (preg_match('/^---\s*\n(.*?)\n---\s*\n/s', $content, $matches)) {
                $frontmatter = $matches[1];
                if (preg_match('/^title:\s*(.+)$/m', $frontmatter, $titleMatches)) {
                    return trim($titleMatches[1]);
                }
            }

            // Fall back to first H1
            if (preg_match('/^#\s+(.+)$/m', $content, $matches)) {
                return trim($matches[1]);
            }
        } elseif ($extension === 'html') {
            // Try to get title from INI block
            if (preg_match('/<!--\s*INI\s*\n(.*?)\n-->/s', $content, $matches)) {
                $iniContent = $matches[1];
                if (preg_match('/^title:\s*(.+)$/m', $iniContent, $titleMatches)) {
                    return trim($titleMatches[1]);
                }
            }

            // Fall back to <title> tag or first <h1>
            if (preg_match('/<title[^>]*>([^<]+)<\/title>/i', $content, $matches)) {
                return trim($matches[1]);
            }
            if (preg_match('/<h1[^>]*>([^<]+)<\/h1>/i', $content, $matches)) {
                return trim(strip_tags($matches[1]));
            }
        }

        // Final fallback to filename
        return ucfirst(pathinfo($filePath, PATHINFO_FILENAME));
    }
}
