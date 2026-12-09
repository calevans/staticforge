<?php

declare(strict_types=1);

namespace EICC\StaticForge\Shortcodes;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class WeatherShortcode extends BaseShortcode
{
    private const CACHE_DIR_PREFIX = 'staticforge-weather-';
    private const DEFAULT_TIMEOUT = 5;

    private ?HttpClientInterface $httpClient = null;

    public function getName(): string
    {
        return 'weather';
    }

    public function setHttpClient(HttpClientInterface $client): void
    {
        $this->httpClient = $client;
    }

    public function handle(array $attributes, string $content = ''): string
    {
        $zip = $attributes['zip'] ?? null;
        $country = $attributes['country'] ?? 'us';
        $lat = $attributes['lat'] ?? null;
        $long = $attributes['long'] ?? null;
        $scale = strtoupper($attributes['scale'] ?? 'C');

        if (!in_array($scale, ['C', 'F'])) {
            $scale = 'C';
        }

        if ($zip) {
            $coords = $this->getCoordinatesFromZip($zip, $country);
            if ($coords) {
                $lat = $coords['lat'];
                $long = $coords['lon'];
                $locationName = $coords['name'];
            }
        }

        if (!$this->isValidCoordinate($lat, -90, 90) || !$this->isValidCoordinate($long, -180, 180)) {
            return '<!-- Weather shortcode requires lat/long or valid zip -->';
        }

        $weather = $this->getWeather((string)$lat, (string)$long);

        if (!$weather) {
            return '<!-- Weather data unavailable -->';
        }

        $temperature = $weather['temperature'];
        $unit = '°C';

        if ($scale === 'F') {
            $temperature = ($temperature * 9 / 5) + 32;
            $temperature = round($temperature, 1);
            $unit = '°F';
        }

        return $this->render('shortcodes/weather.twig', [
            'location' => $locationName ?? "{$lat}, {$long}",
            'temperature' => $temperature,
            'windspeed' => $weather['windspeed'],
            'condition' => $this->getWeatherCondition($weather['weathercode']),
            'unit' => $unit
        ]);
    }

    private function isValidCoordinate(mixed $value, float $min, float $max): bool
    {
        return is_numeric($value) && (float) $value >= $min && (float) $value <= $max;
    }

    /**
     * @return array{lat: float, lon: float, name: string}|null
     */
    private function getCoordinatesFromZip(string $zip, string $country): ?array
    {
        $cacheKey = "geo_{$country}_{$zip}";
        $cached = $this->getFromCache($cacheKey);
        // The cache sits in the shared temp dir, so its contents are not trusted to have the expected shape.
        $data = null;
        if (
            is_array($cached)
            && is_numeric($cached['lat'] ?? null)
            && is_numeric($cached['lon'] ?? null)
            && is_string($cached['name'] ?? null)
        ) {
            $data = ['lat' => (float)$cached['lat'], 'lon' => (float)$cached['lon'], 'name' => $cached['name']];
        }

        if ($data === null) {
            $url = 'https://api.zippopotam.us/' . rawurlencode($country) . '/' . rawurlencode($zip);
            $json = $this->fetchJson($url);

            if (isset($json['places'][0])) {
                $place = $json['places'][0];
                $lat = $place['latitude'] ?? null;
                $lon = $place['longitude'] ?? null;
                $name = $place['place name'] ?? null;
                $region = $place['state abbreviation'] ?? null;

                if (is_numeric($lat) && is_numeric($lon) && is_string($name) && is_string($region)) {
                    $data = [
                        'lat' => (float)$lat,
                        'lon' => (float)$lon,
                        'name' => $name . ', ' . $region,
                    ];
                    $this->saveToCache($cacheKey, $data);
                }
            }
        }

        return $data;
    }

    /**
     * @return array{temperature: float, windspeed: float, weathercode: int}|null
     */
    private function getWeather(string $lat, string $long): ?array
    {
        $cacheKey = "weather_{$lat}_{$long}";
        $data = $this->toWeather($this->getFromCache($cacheKey, 3600)); // 1 hour cache

        if ($data === null) {
            $url = 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
                'latitude' => $lat,
                'longitude' => $long,
                'current_weather' => 'true',
            ]);
            $json = $this->fetchJson($url);

            $data = $this->toWeather($json['current_weather'] ?? null);
            if ($data !== null) {
                $this->saveToCache($cacheKey, $data);
            }
        }

        return $data;
    }

    /**
     * Both the shared temp-dir cache and the API response are untrusted, so check their shape.
     *
     * @return array{temperature: float, windspeed: float, weathercode: int}|null
     */
    private function toWeather(mixed $raw): ?array
    {
        if (
            !is_array($raw)
            || !is_numeric($raw['temperature'] ?? null)
            || !is_numeric($raw['windspeed'] ?? null)
            || !is_numeric($raw['weathercode'] ?? null)
        ) {
            return null;
        }

        return [
            'temperature' => (float)$raw['temperature'],
            'windspeed' => (float)$raw['windspeed'],
            'weathercode' => (int)$raw['weathercode'],
        ];
    }

    /**
     * @return mixed
     */
    private function getFromCache(string $key, int $ttl = 86400)
    {
        $dir = $this->cacheDir();
        if ($dir === null) {
            return null;
        }
        $file = $dir . '/' . md5($key) . '.json';
        if (file_exists($file)) {
            if (time() - filemtime($file) < $ttl) {
                $content = file_get_contents($file);
                if ($content !== false) {
                    $data = json_decode($content, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        return $data;
                    }
                }
            }
            unlink($file);
        }
        return null;
    }

    /**
     * @param mixed $data
     */
    private function saveToCache(string $key, $data): void
    {
        $dir = $this->cacheDir();
        $payload = json_encode($data);
        if ($dir !== null && $payload !== false) {
            file_put_contents($dir . '/' . md5($key) . '.json', $payload);
        }
    }

    /**
     * A private per-user directory, so other local users can neither plant cache entries
     * nor symlink a cache file name onto something we would then overwrite or delete.
     * Returns null (no caching) when the directory cannot be trusted.
     */
    private function cacheDir(): ?string
    {
        $base = $this->container?->getVariable('TMP_DIR');
        if (!is_string($base) || $base === '') {
            $base = sys_get_temp_dir();
        }
        // Without posix the directory's owner can't be verified, so don't cache at all.
        if (!function_exists('posix_geteuid')) {
            return null;
        }
        $uid = posix_geteuid();
        $dir = rtrim($base, '/') . '/' . self::CACHE_DIR_PREFIX . $uid;

        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            return null;
        }
        if (is_link($dir)) {
            return null;
        }
        if (fileowner($dir) !== $uid || (fileperms($dir) & 0077) !== 0) {
            return null;
        }

        return $dir;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchJson(string $url): ?array
    {
        try {
            $response = $this->getHttpClient()->request('GET', $url);
            $statusCode = $response->getStatusCode();
            if ($statusCode >= 400) {
                return null;
            }

            $content = $response->getContent(false);
            $data = json_decode($content, true);

            return is_array($data) ? $data : null;
        } catch (TransportExceptionInterface $e) {
            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getHttpClient(): HttpClientInterface
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        $this->httpClient = HttpClient::create([
            'timeout' => self::DEFAULT_TIMEOUT,
            'headers' => ['User-Agent' => 'StaticForge-Weather/1.0'],
        ]);

        return $this->httpClient;
    }

    private function getWeatherCondition(int $code): string
    {
        // WMO Weather interpretation codes (WW)
        // https://open-meteo.com/en/docs
        $codes = [
            0 => 'Clear sky',
            1 => 'Mainly clear', 2 => 'Partly cloudy', 3 => 'Overcast',
            45 => 'Fog', 48 => 'Depositing rime fog',
            51 => 'Drizzle: Light', 53 => 'Drizzle: Moderate', 55 => 'Drizzle: Dense',
            61 => 'Rain: Slight', 63 => 'Rain: Moderate', 65 => 'Rain: Heavy',
            71 => 'Snow: Slight', 73 => 'Snow: Moderate', 75 => 'Snow: Heavy',
            95 => 'Thunderstorm: Slight or moderate',
        ];

        return $codes[$code] ?? 'Unknown';
    }
}
