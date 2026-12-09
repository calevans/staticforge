<?php

declare(strict_types=1);

namespace EICC\StaticForge\Tests\Unit\Shortcodes;

use EICC\StaticForge\Shortcodes\WeatherShortcode;
use EICC\StaticForge\Services\TemplateRenderer;
use EICC\StaticForge\Services\TemplateVariableBuilder;
use EICC\StaticForge\Tests\Unit\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class WeatherShortcodeTest extends UnitTestCase
{
    private string $templateDir;

    /** @var list<string> */
    private array $isolatedTmpDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        // A real site:render renders content/examples/shortcodes.md, which warms
        // the shared /tmp weather cache. A warm cache makes handle() skip its
        // first HTTP call, so the MockHttpClient responses below get consumed
        // out of order. Clear on the way in as well as on the way out.
        $this->clearWeatherCache();

        $this->templateDir = sys_get_temp_dir() . '/staticforge_weather_templates_' . uniqid();
        mkdir($this->templateDir . '/test/shortcodes', 0755, true);

        $template = <<<'EOT'
Location: {{ location }}
Temp: {{ temperature }} {{ unit }}
Wind: {{ windspeed }}
Condition: {{ condition }}
EOT;

        file_put_contents($this->templateDir . '/test/shortcodes/weather.twig', $template);

        $this->setContainerVariable('TEMPLATE_DIR', $this->templateDir);
        $this->setContainerVariable('TEMPLATE', 'test');
        $this->setContainerVariable('SITE_BASE_URL', 'https://example.test');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->templateDir);
        foreach ($this->isolatedTmpDirs as $dir) {
            foreach (glob($dir . '/*', GLOB_NOSORT) ?: [] as $entry) {
                if (is_link($entry)) {
                    unlink($entry);
                }
            }
            $this->removeDirectory($dir);
        }
        $this->isolatedTmpDirs = [];
        $this->clearWeatherCache();
        parent::tearDown();
    }

    public function testWeatherShortcodeRendersFromZip(): void
    {
        $zipResponse = new MockResponse($this->jsonBody([
            'places' => [[
                'latitude' => '26.7',
                'longitude' => '-80.1',
                'place name' => 'West Palm Beach',
                'state abbreviation' => 'FL',
            ]],
        ]));

        $weatherResponse = new MockResponse($this->jsonBody([
            'current_weather' => [
                'temperature' => 20,
                'windspeed' => 5,
                'weathercode' => 1,
            ],
        ]));

        $client = new MockHttpClient([$zipResponse, $weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'zip' => '33409',
            'country' => 'us',
            'scale' => 'C',
        ]);

        $this->assertStringContainsString('Location: West Palm Beach, FL', $output);
        $this->assertStringContainsString('Temp: 20', $output);
    }

    public function testWeatherShortcodeReturnsErrorWhenNoLocation(): void
    {
        $shortcode = $this->createShortcodeWithRenderer();
        $output = $shortcode->handle(['scale' => 'C']);

        $this->assertStringContainsString('Weather shortcode requires lat/long', $output);
    }

    public function testWeatherShortcodeRendersFromLatLong(): void
    {
        $weatherResponse = new MockResponse($this->jsonBody([
            'current_weather' => [
                'temperature' => 15,
                'windspeed' => 10,
                'weathercode' => 0,
            ],
        ]));

        $client = new MockHttpClient([$weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'lat' => '40.7',
            'long' => '-74.0',
            'scale' => 'C',
        ]);

        $this->assertStringContainsString('Location: 40.7, -74.0', $output);
        $this->assertStringContainsString('Temp: 15', $output);
        $this->assertStringContainsString('Condition: Clear sky', $output);
    }

    public function testWeatherShortcodeConvertsToFahrenheit(): void
    {
        $weatherResponse = new MockResponse($this->jsonBody([
            'current_weather' => [
                'temperature' => 0,
                'windspeed' => 1,
                'weathercode' => 0,
            ],
        ]));

        $client = new MockHttpClient([$weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'lat' => '40.7',
            'long' => '-74.0',
            'scale' => 'F',
        ]);

        $this->assertStringContainsString('Temp: 32 °F', $output);
    }

    public function testWeatherShortcodeFallsBackToDefaultScaleWhenInvalid(): void
    {
        $weatherResponse = new MockResponse($this->jsonBody([
            'current_weather' => [
                'temperature' => 10,
                'windspeed' => 1,
                'weathercode' => 0,
            ],
        ]));

        $client = new MockHttpClient([$weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'lat' => '40.7',
            'long' => '-74.0',
            'scale' => 'kelvin',
        ]);

        $this->assertStringContainsString('°C', $output);
    }

    public function testWeatherShortcodeReturnsErrorWhenWeatherApiFails(): void
    {
        $weatherResponse = new MockResponse('', ['http_code' => 500]);
        $client = new MockHttpClient([$weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'lat' => '40.7',
            'long' => '-74.0',
        ]);

        $this->assertSame('<!-- Weather data unavailable -->', $output);
    }

    public function testWeatherShortcodeReturnsNoLocationCommentWhenZipLookupFails(): void
    {
        $zipResponse = new MockResponse('', ['http_code' => 404]);
        $client = new MockHttpClient([$zipResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'zip' => '00000',
            'country' => 'us',
        ]);

        $this->assertSame('<!-- Weather shortcode requires lat/long or valid zip -->', $output);
    }

    public function testWeatherShortcodeRejectsOutOfRangeLatitude(): void
    {
        $shortcode = $this->createShortcodeWithRenderer();

        $output = $shortcode->handle(['lat' => '95', 'long' => '-74.0']);

        $this->assertSame('<!-- Weather shortcode requires lat/long or valid zip -->', $output);
    }

    public function testWeatherShortcodeRejectsOutOfRangeLongitude(): void
    {
        $shortcode = $this->createShortcodeWithRenderer();

        $output = $shortcode->handle(['lat' => '40.7', 'long' => '-200']);

        $this->assertSame('<!-- Weather shortcode requires lat/long or valid zip -->', $output);
    }

    public function testWeatherShortcodeRejectsNonNumericCoordinates(): void
    {
        $shortcode = $this->createShortcodeWithRenderer();

        $output = $shortcode->handle(['lat' => 'not-a-number', 'long' => '-74.0']);

        $this->assertSame('<!-- Weather shortcode requires lat/long or valid zip -->', $output);
    }

    public function testWeatherShortcodeAcceptsZeroCoordinates(): void
    {
        // Regression: the previous `!$lat || !$long` check treated the string "0"
        // as falsy, incorrectly rejecting the equator/prime-meridian (0, 0).
        $weatherResponse = new MockResponse($this->jsonBody([
            'current_weather' => ['temperature' => 28, 'windspeed' => 3, 'weathercode' => 0],
        ]));
        $client = new MockHttpClient([$weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['lat' => '0', 'long' => '0']);

        $this->assertStringContainsString('Location: 0, 0', $output);
    }

    public function testWeatherShortcodeEncodesZipWithSpecialCharacters(): void
    {
        $zipResponse = new MockResponse($this->jsonBody([
            'places' => [[
                'latitude' => '51.5',
                'longitude' => '-0.1',
                'place name' => 'London',
                'state abbreviation' => 'LDN',
            ]],
        ]));
        $weatherResponse = new MockResponse($this->jsonBody([
            'current_weather' => ['temperature' => 10, 'windspeed' => 2, 'weathercode' => 0],
        ]));

        $requestedUrls = [];
        $responses = [$zipResponse, $weatherResponse];
        $client = new MockHttpClient(function (string $method, string $url) use (&$requestedUrls, &$responses) {
            $requestedUrls[] = $url;
            return array_shift($responses);
        });

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['zip' => 'SW1A 1AA', 'country' => 'gb']);

        $this->assertStringContainsString('Location: London, LDN', $output);
        $this->assertStringContainsString('SW1A%201AA', $requestedUrls[0]);
        $this->assertStringNotContainsString(' ', $requestedUrls[0]);
    }

    public function testWeatherShortcodeHandlesMalformedJsonGracefully(): void
    {
        $weatherResponse = new MockResponse('not valid json{{{');
        $client = new MockHttpClient([$weatherResponse]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle([
            'lat' => '40.7',
            'long' => '-74.0',
        ]);

        $this->assertSame('<!-- Weather data unavailable -->', $output);
    }

    public function testRenderCreatesPrivateCacheDirectoryHoldingJsonFiles(): void
    {
        $tmp = $this->useIsolatedTmpDir();
        $client = new MockHttpClient([new MockResponse($this->jsonBody($this->weatherPayload()))]);

        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);
        $shortcode->handle(['lat' => '40.7', 'long' => '-74.0']);

        $dir = $tmp . '/staticforge-weather-' . posix_geteuid();
        $this->assertDirectoryExists($dir);
        $this->assertSame(0700, fileperms($dir) & 0777);
        $files = glob($dir . '/*.json') ?: [];
        $this->assertCount(1, $files);
        $this->assertSame([], glob($tmp . '/*.json') ?: []);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedWeatherCacheProvider(): array
    {
        return [
            'not an array' => ['"just a string"'],
            'missing weathercode' => ['{"temperature":1,"windspeed":2}'],
            'wrong types' => ['{"temperature":"hot","windspeed":[],"weathercode":null}'],
            'empty object' => ['{}'],
        ];
    }

    #[DataProvider('malformedWeatherCacheProvider')]
    public function testMalformedWeatherCacheTriggersRefetchWithoutTypeError(string $planted): void
    {
        $tmp = $this->useIsolatedTmpDir();
        $dir = $tmp . '/staticforge-weather-' . posix_geteuid();
        mkdir($dir, 0700);
        file_put_contents($dir . '/' . md5('weather_40.7_-74.0') . '.json', $planted);

        $client = new MockHttpClient([new MockResponse($this->jsonBody($this->weatherPayload(21)))]);
        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['lat' => '40.7', 'long' => '-74.0']);

        $this->assertSame(1, $client->getRequestsCount());
        $this->assertStringContainsString('Temp: 21', $output);
    }

    public function testMalformedGeoCacheTriggersRefetch(): void
    {
        $tmp = $this->useIsolatedTmpDir();
        $dir = $tmp . '/staticforge-weather-' . posix_geteuid();
        mkdir($dir, 0700);
        file_put_contents($dir . '/' . md5('geo_us_33409') . '.json', '{"lat":"x","name":5}');

        $client = new MockHttpClient([
            new MockResponse($this->jsonBody([
                'places' => [[
                    'latitude' => '26.7',
                    'longitude' => '-80.1',
                    'place name' => 'West Palm Beach',
                    'state abbreviation' => 'FL',
                ]],
            ])),
            new MockResponse($this->jsonBody($this->weatherPayload())),
        ]);
        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['zip' => '33409', 'country' => 'us']);

        $this->assertSame(2, $client->getRequestsCount());
        $this->assertStringContainsString('Location: West Palm Beach, FL', $output);
    }

    public function testValidCacheIsServedWithoutHttpRequest(): void
    {
        $tmp = $this->useIsolatedTmpDir();
        $dir = $tmp . '/staticforge-weather-' . posix_geteuid();
        mkdir($dir, 0700);
        file_put_contents(
            $dir . '/' . md5('weather_40.7_-74.0') . '.json',
            '{"temperature":7,"windspeed":3,"weathercode":0}'
        );

        $client = new MockHttpClient([]);
        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['lat' => '40.7', 'long' => '-74.0']);

        $this->assertSame(0, $client->getRequestsCount());
        $this->assertStringContainsString('Temp: 7', $output);
    }

    public function testApiResponseMissingWeathercodeReportsDataUnavailable(): void
    {
        $this->useIsolatedTmpDir();
        $client = new MockHttpClient([new MockResponse($this->jsonBody([
            'current_weather' => ['temperature' => 20, 'windspeed' => 5],
        ]))]);
        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['lat' => '40.7', 'long' => '-74.0']);

        $this->assertSame('<!-- Weather data unavailable -->', $output);
    }

    public function testGroupOrWorldWritableCacheDirectoryDisablesCachingButStillRenders(): void
    {
        $tmp = $this->useIsolatedTmpDir();
        $dir = $tmp . '/staticforge-weather-' . posix_geteuid();
        mkdir($dir, 0700);
        chmod($dir, 0777);
        // A planted entry in the untrusted directory must be ignored.
        file_put_contents(
            $dir . '/' . md5('weather_40.7_-74.0') . '.json',
            '{"temperature":99,"windspeed":3,"weathercode":0}'
        );

        $client = new MockHttpClient([new MockResponse($this->jsonBody($this->weatherPayload(12)))]);
        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);

        $output = $shortcode->handle(['lat' => '40.7', 'long' => '-74.0']);

        $this->assertSame(1, $client->getRequestsCount());
        $this->assertStringContainsString('Temp: 12', $output);
        $this->assertStringNotContainsString('Temp: 99', $output);
        $this->assertSame(
            '{"temperature":99,"windspeed":3,"weathercode":0}',
            file_get_contents($dir . '/' . md5('weather_40.7_-74.0') . '.json')
        );
    }

    public function testSymlinkedCacheDirectoryDisablesCaching(): void
    {
        $tmp = $this->useIsolatedTmpDir();
        $target = $tmp . '/elsewhere';
        mkdir($target, 0700);
        symlink($target, $tmp . '/staticforge-weather-' . posix_geteuid());

        $client = new MockHttpClient([new MockResponse($this->jsonBody($this->weatherPayload()))]);
        $shortcode = $this->createShortcodeWithRenderer();
        $shortcode->setHttpClient($client);
        $shortcode->handle(['lat' => '40.7', 'long' => '-74.0']);

        $this->assertSame([], glob($target . '/*.json') ?: []);
    }

    /**
     * @return array<string, mixed>
     */
    private function weatherPayload(int $temperature = 20): array
    {
        return ['current_weather' => ['temperature' => $temperature, 'windspeed' => 5, 'weathercode' => 1]];
    }

    private function useIsolatedTmpDir(): string
    {
        $tmp = sys_get_temp_dir() . '/staticforge_weather_tmp_' . uniqid();
        mkdir($tmp, 0755, true);
        $this->isolatedTmpDirs[] = $tmp;
        $this->setContainerVariable('TMP_DIR', $tmp);

        return $tmp;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonBody(array $data): string
    {
        $encoded = json_encode($data);
        $this->assertNotFalse($encoded, 'Failed to encode mock JSON response body');
        return $encoded;
    }

    private function createShortcodeWithRenderer(): WeatherShortcode
    {
        $logger = $this->container->get('logger');
        $renderer = new TemplateRenderer(new TemplateVariableBuilder(), $logger, null);

        $shortcode = new WeatherShortcode();
        $shortcode->setTemplateRenderer($renderer);
        $shortcode->setContainer($this->container);

        return $shortcode;
    }

    private function clearWeatherCache(): void
    {
        $pattern = sys_get_temp_dir() . '/staticforge-weather-*/*.json';
        foreach (glob($pattern) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}
