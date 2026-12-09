<?php

declare(strict_types=1);

namespace EICC\StaticForge\Commands\Audit;

use EICC\StaticForge\Services\Http\CurlHttpProbe;
use EICC\StaticForge\Services\Http\HttpProbeInterface;
use EICC\StaticForge\Services\UrlSafetyValidator;
use EICC\Utils\Container;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'audit:live',
    description: 'Audit a live deployed site for security and best practices'
)]
class LiveCommand extends Command
{
    protected Container $container;
    protected SymfonyStyle $io;
    protected bool $insecure = false;

    protected HttpProbeInterface $probe;

    public function __construct(Container $container, ?HttpProbeInterface $probe = null)
    {
        parent::__construct();
        $this->container = $container;
        $this->probe = $probe ?? new CurlHttpProbe();
    }

    protected function configure(): void
    {
        $this->setDescription('Audit a live deployed site for security and best practices')
            ->addOption('url', 'u', InputOption::VALUE_OPTIONAL, 'The live URL to audit (overrides UPLOAD_URL)', null)
            ->addOption(
                'insecure',
                null,
                InputOption::VALUE_NONE,
                'Disable TLS certificate verification (use only for local or self-signed certs)'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $this->io->title('Live Site Audit');

        $this->insecure = (bool)$input->getOption('insecure');

        $url = $input->getOption('url');

        if (!$url) {
            $envUrl = $this->container->getVariable('UPLOAD_URL');
            if ($envUrl && filter_var($envUrl, FILTER_VALIDATE_URL)) {
                $url = $envUrl;
            }
        }

        if (!$url) {
            $this->io->error("No URL provided. Use --url or ensure UPLOAD_URL is set in .env");
            return Command::FAILURE;
        }

        try {
            UrlSafetyValidator::assertSafe($url);
        } catch (\InvalidArgumentException $e) {
            $this->io->error($e->getMessage());
            return Command::FAILURE;
        }

        // Ensure trailing slash for consistency
        $url = rtrim($url, '/') . '/';

        $this->io->note("Auditing target: $url");

        if ($this->insecure) {
            $this->io->warning('TLS verification is disabled (--insecure). Results may be unreliable.');
        }

        if (!defined('CURLOPT_PREREQFUNCTION')) {
            $this->io->error("This command needs the PHP curl extension built against libcurl 7.80 or newer.");
            return Command::FAILURE;
        }

        $issues = [];

        // Run Checks
        $issues = array_merge($issues, $this->checkConnectivityAndSsl($url));
        // Only proceed if we could actually connect
        if (empty($issues) || $issues[0]['type'] !== 'error') {
            $issues = array_merge($issues, $this->checkSecurityHeaders($url));
            $issues = array_merge($issues, $this->checkPerformanceHeaders($url));
            $issues = array_merge($issues, $this->checkDeploymentIntegrity($url));
            $issues = array_merge($issues, $this->checkSoftNotFound($url));
        }

        // Output Results
        $errors = 0;
        $warnings = 0;
        $successes = 0;

        foreach ($issues as $issue) {
            if ($issue['type'] === 'error') {
                $errors++;
            } elseif ($issue['type'] === 'warning') {
                $warnings++;
            } elseif ($issue['type'] === 'success') {
                $successes++;
            }
        }

        if (empty($issues)) {
            $this->io->success("Site {$url} passed all live checks (but no checks were run?)");
            return Command::SUCCESS;
        }

        // Sort issues: Success > Warning > Error
        usort($issues, function ($a, $b) {
            $weights = ['success' => 1, 'warning' => 2, 'error' => 3];
            return ($weights[$a['type']] ?? 99) <=> ($weights[$b['type']] ?? 99);
        });

        $this->io->section('Live Audit Results');
        foreach ($issues as $issue) {
            $typeColor = match ($issue['type']) {
                'error' => 'red',
                'warning' => 'yellow',
                'success' => 'green',
                default => 'white'
            };

            $typeLabel = strtoupper($issue['type']);
            // Pad label for alignment
            $typeLabel = str_pad($typeLabel, 7, ' ', STR_PAD_BOTH);

            // Format: [TYPE] [Scope] Message
            $scope = isset($issue['scope']) ? "[{$issue['scope']}] " : '';
            $this->io->writeln("  <fg={$typeColor}>[{$typeLabel}]</> {$scope}{$issue['message']}");
        }
        $this->io->newLine();

        $this->io->section('Audit Summary');
        $this->io->text("Errors: $errors");
        $this->io->text("Warnings: $warnings");
        $this->io->text("Passed Checks: $successes");

        return $errors > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Helper to perform CURL requests and parse headers
     */
    /**
     * @param array<int, mixed> $curlOptions
     * @return array{
     *     success: bool,
     *     code: int,
     *     headers: array<string, string|array<int, string>>,
     *     body: string,
     *     error: string
     * }
     */
    protected function performRequest(string $url, array $curlOptions = []): array
    {
        $ch = curl_init();

        $defaults = $this->buildCurlDefaults($url);

        // Apply defaults overriding with passed options if any
        foreach ($defaults as $opt => $val) {
            if (!isset($curlOptions[$opt])) {
                curl_setopt($ch, $opt, $val);
            }
        }
        foreach ($curlOptions as $opt => $val) {
            curl_setopt($ch, $opt, $val);
        }

        $response = curl_exec($ch);

        $result = [
            'success' => false,
            'code' => 0,
            'headers' => [],
            'body' => '',
            'error' => ''
        ];

        if ($response === false || $response === true) {
            $result['error'] = curl_error($ch);
        } else {
            $result['success'] = true;
            $result['code'] = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $headerText = substr($response, 0, $headerSize);
            $result['body'] = substr($response, $headerSize);

            // Parse headers
            foreach (explode("\n", $headerText) as $line) {
                if (str_contains($line, ':')) {
                    $parts = explode(':', $line, 2);
                    $key = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    // Support multiple headers with same name? For now just overwrite or array?
                    // Simple overwrite usually enough for these checks (except Set-Cookie)
                    if (isset($result['headers'][$key])) {
                        if (is_array($result['headers'][$key])) {
                            $result['headers'][$key][] = $value;
                        } else {
                            $result['headers'][$key] = [$result['headers'][$key], $value];
                        }
                    } else {
                        $result['headers'][$key] = $value;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Build default cURL options for audit requests
     *
     * @return array<int, mixed>
     */
    protected function buildCurlDefaults(string $url): array
    {
        return [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => !$this->insecure,
            CURLOPT_SSL_VERIFYHOST => $this->insecure ? 0 : 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Through a proxy the IP check below would only ever see the proxy, so never use one.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            // The URL was vetted once; a redirect or DNS rebind could still land on an internal
            // address, so check the IP curl actually connects to on every hop.
            CURLOPT_PREREQFUNCTION => static fn(\CurlHandle $ch, string $primaryIp): int =>
                UrlSafetyValidator::isPublicIp($primaryIp) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT,
        ];
    }

    /**
     * @return array<int, array{type: string, scope: string, message: string}>
     */
    protected function checkConnectivityAndSsl(string $url): array
    {
        $issues = [];
        $this->io->text("  > Checking connectivity and SSL...");

        try {
            $urlParts = parse_url($url);
            if ($urlParts === false || !isset($urlParts['host'])) {
                $issues[] = ['type' => 'error', 'scope' => 'Connectivity', 'message' => "Could not parse URL: {$url}"];
                return $issues;
            }
            $host = $urlParts['host'];
            $isHttps = ($urlParts['scheme'] ?? '') === 'https';
            $port = $urlParts['port'] ?? ($isHttps ? 443 : 80);

            // Use native socket to get Cert info easily, HttpClient abstracts this heavily
            if ($isHttps) {
                // Verify chain and hostname first; an expiry date alone says nothing about
                // whether browsers will trust the certificate.
                [$client, $errstr] = $this->openTlsConnection($host, $port, !$this->insecure);

                if (!$client && !$this->insecure) {
                    // Reconnect unverified only to read the certificate for the report below
                    [$client] = $this->openTlsConnection($host, $port, false);
                    if ($client) {
                        $issues[] = [
                            'type' => 'error',
                            'scope' => 'SSL',
                            'message' => "SSL certificate failed verification (untrusted, self-signed, "
                                . "or not valid for {$host})" . ($errstr !== '' ? ": {$errstr}" : ''),
                        ];
                    }
                }

                if (!$client) {
                     $issues[] = [
                         'type' => 'error',
                         'scope' => 'Connectivity',
                         'message' => "Could not connect to {$host}: $errstr",
                     ];
                     return $issues;
                }

                $verified = empty($issues) && !$this->insecure;

                $params = stream_context_get_params($client);
                $cert = $params['options']['ssl']['peer_certificate'] ?? null;
                $certInfo = $cert !== null ? openssl_x509_parse($cert) : false;

                if ($certInfo === false || !isset($certInfo['validTo_time_t'])) {
                    $issues[] = ['type' => 'error', 'scope' => 'SSL', 'message' => "Could not parse SSL certificate."];
                    return $issues;
                }

                $validTo = $certInfo['validTo_time_t'];
                $daysUntilExpiry = round(($validTo - time()) / 86400);

                if ($daysUntilExpiry < 0) {
                     $issues[] = ['type' => 'error', 'scope' => 'SSL', 'message' => "SSL Certificate has expired!"];
                } elseif ($daysUntilExpiry < 14) {
                     $issues[] = [
                         'type' => 'warning',
                         'scope' => 'SSL',
                         'message' => "SSL Certificate expires soon ({$daysUntilExpiry} days).",
                     ];
                } elseif ($verified) {
                     $issues[] = [
                         'type' => 'success',
                         'scope' => 'SSL',
                         'message' => "SSL Certificate is valid for {$daysUntilExpiry} days.",
                     ];
                } else {
                     $issues[] = [
                        'type' => 'warning',
                        'scope' => 'SSL',
                        'message' => "SSL Certificate expires in {$daysUntilExpiry} days (not verified).",
                     ];
                }
            } else {
                 $issues[] = ['type' => 'warning', 'scope' => 'SSL', 'message' => "Site is not using HTTPS."];
            }
        } catch (\Exception $e) {
             $issues[] = [
                 'type' => 'error',
                 'scope' => 'Connectivity',
                 'message' => "Connection failed: " . $e->getMessage(),
             ];
        }

        return $issues;
    }

    /**
     * @return array{0: resource|false, 1: string}
     */
    protected function openTlsConnection(string $host, int $port, bool $verify): array
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                // parse_url() keeps IPv6 literals bracketed; certificates don't
                'peer_name' => trim($host, '[]'),
                'SNI_enabled' => true,
            ],
        ]);

        // Resolve and vet once, then connect to that IP, so a rebinding DNS answer can't
        // swap in an internal address after assertSafe() ran.
        $name = trim($host, '[]');
        $ip = filter_var($name, FILTER_VALIDATE_IP) !== false ? $name : gethostbyname($name);
        if ($ip === $name && filter_var($name, FILTER_VALIDATE_IP) === false) {
            return [false, "could not resolve {$name} to an IPv4 address"];
        }
        if (!UrlSafetyValidator::isPublicIp($ip)) {
            return [false, "{$name} does not resolve to a public address"];
        }
        $target = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        $client = @stream_socket_client(
            "ssl://{$target}:{$port}",
            $errno,
            $errstr,
            10,
            STREAM_CLIENT_CONNECT,
            $context
        );

        return [$client, (string) $errstr];
    }

    /**
     * @return array<int, array{type: string, scope: string, message: string}>
     */
    protected function checkSecurityHeaders(string $url): array
    {
        $issues = [];
        $this->io->text("  > Checking security headers...");

        // Use HEAD request for checking headers
        $result = $this->performRequest($url, [CURLOPT_NOBODY => true]);

        if (!$result['success']) {
            // Connectivity error already reported likely
            return $issues;
        }

        $headers = $result['headers'];

        // 1. HSTS
        if (!isset($headers['strict-transport-security'])) {
            if (str_starts_with($url, 'https')) {
                $issues[] = [
                    'type' => 'warning',
                    'scope' => 'Security',
                    'message' => "Missing 'Strict-Transport-Security' header.",
                ];
            }
        } else {
            $issues[] = [
                'type' => 'success',
                'scope' => 'Security',
                'message' => "'Strict-Transport-Security' header found.",
            ];
        }

        // 2. X-Content-Type-Options
        // Value might be array if duplicate headers, handle gracefully
        $val = $headers['x-content-type-options'] ?? null;
        if (is_array($val)) {
            $val = $val[0];
        }

        if (!$val || !str_contains(strtolower($val), 'nosniff')) {
            $issues[] = [
                'type' => 'warning',
                'scope' => 'Security',
                'message' => "Missing or invalid 'X-Content-Type-Options' header (should be 'nosniff').",
            ];
        } else {
            $issues[] = [
                'type' => 'success',
                'scope' => 'Security',
                'message' => "'X-Content-Type-Options: nosniff' header found.",
            ];
        }

        // 3. X-Frame-Options
        if (!isset($headers['x-frame-options'])) {
            $issues[] = ['type' => 'warning', 'scope' => 'Security', 'message' => "Missing 'X-Frame-Options' header."];
        } else {
            $issues[] = ['type' => 'success', 'scope' => 'Security', 'message' => "'X-Frame-Options' header found."];
        }


        return $issues;
    }

    /**
     * @return array<int, array{type: string, scope: string, message: string}>
     */
    protected function checkPerformanceHeaders(string $url): array
    {
        $issues = [];
        $this->io->text("  > Checking performance headers...");

        // Specifically ask for encoding
        $result = $this->performRequest($url, [
            CURLOPT_NOBODY => true,
            CURLOPT_HTTPHEADER => ['Accept-Encoding: gzip, deflate, br']
        ]);

        if (!$result['success']) {
            $issues[] = [
                'type' => 'warning',
                'scope' => 'Performance',
                'message' => "Performance check failed: " . $result['error'],
            ];
            return $issues;
        }

        $headers = $result['headers'];

        // Content-Encoding
        $encoding = $headers['content-encoding'] ?? null;
        if (is_array($encoding)) {
            $encoding = $encoding[0];
        }

        if ($encoding && preg_match('/(gzip|deflate|br)/i', $encoding, $matches)) {
            $issues[] = [
                'type' => 'success',
                'scope' => 'Performance',
                'message' => "Content-Encoding enabled ({$matches[1]}).",
            ];
        } else {
            // Some servers don't return Content-Encoding for HEAD requests if the body is empty,
            // but for a main page URL there is usually valid content.
            // Let's degrade to warning.
            $issues[] = [
                'type' => 'warning',
                'scope' => 'Performance',
                'message' => "Content-Encoding missing or not detected (gzip/brotli).",
            ];
        }

        // Cache-Control
        if (!isset($headers['cache-control'])) {
            $issues[] = ['type' => 'warning', 'scope' => 'Performance', 'message' => "Missing 'Cache-Control' header."];
        } else {
            $issues[] = ['type' => 'success', 'scope' => 'Performance', 'message' => "'Cache-Control' header found."];
        }

        // Cache Validation (ETag or Last-Modified)
        if (isset($headers['etag']) || isset($headers['last-modified'])) {
            $found = isset($headers['etag']) ? 'ETag' : 'Last-Modified';
            if (isset($headers['etag']) && isset($headers['last-modified'])) {
                $found = 'ETag and Last-Modified';
            }
            $issues[] = ['type' => 'success', 'scope' => 'Performance', 'message' => "Cache validator found ($found)."];
        } else {
            $issues[] = [
                'type' => 'warning',
                'scope' => 'Performance',
                'message' => "Missing Cache Validator (ETag or Last-Modified).",
            ];
        }

        return $issues;
    }

    /**
     * @return array<int, array{type: string, scope: string, message: string}>
     */
    protected function checkDeploymentIntegrity(string $url): array
    {
        $issues = [];
        $this->io->text("  > Checking deployment integrity...");

        // 1. Robots.txt
        $resRobots = $this->performRequest($url . 'robots.txt', [CURLOPT_NOBODY => true]);
        if ($resRobots['code'] !== 200) {
             $issues[] = [
                 'type' => 'warning',
                 'scope' => 'Integrity',
                 'message' => "robots.txt not found (Status: {$resRobots['code']}).",
             ];
        } else {
             $issues[] = ['type' => 'success', 'scope' => 'Integrity', 'message' => "robots.txt found."];
        }

        // 2. Sitemap.xml - Need body check or just content-type? Logic before was Content-Type
        $resSitemap = $this->performRequest($url . 'sitemap.xml', [CURLOPT_NOBODY => true]);
        if ($resSitemap['code'] !== 200) {
             $issues[] = [
                 'type' => 'warning',
                 'scope' => 'Integrity',
                 'message' => "sitemap.xml not found (Status: {$resSitemap['code']}).",
             ];
        } else {
            // Check content type
            $type = $resSitemap['headers']['content-type'] ?? '';
            if (is_array($type)) {
                $type = $type[0];
            }

            if (!str_contains($type, 'xml')) {
                 $issues[] = [
                     'type' => 'warning',
                     'scope' => 'Integrity',
                     'message' => "sitemap.xml has incorrect Content-Type: {$type}",
                 ];
            } else {
                 $issues[] = [
                     'type' => 'success',
                     'scope' => 'Integrity',
                     'message' => "sitemap.xml found and appears valid.",
                 ];
            }
        }

        return $issues;
    }

    /**
     * Unknown URLs must answer 404. Probes a random extensionless path and a random .html
     * path (servers often treat them differently). TLS verification follows --insecure
     * exactly like the other live checks; redirects are never followed.
     *
     * @return array<int, array{type: string, scope: string, message: string}>
     */
    protected function checkSoftNotFound(string $url): array
    {
        $this->io->text("  > Checking that unknown URLs return 404...");

        $token = 'staticforge-audit-' . bin2hex(random_bytes(8));

        foreach ([$token, $token . '.html'] as $path) {
            $result = $this->probe->probe($url . $path, !$this->insecure);
            $status = $result['status'];

            if ($status === 0) {
                return [[
                    'type' => 'warning',
                    'scope' => 'Soft-404',
                    'message' => "Could not check unknown-URL handling: " . $result['error'],
                ]];
            }

            if ($status >= 300 && $status < 400) {
                return [[
                    'type' => 'error',
                    'scope' => 'Soft-404',
                    'message' => "Unknown URLs redirect (/{$path} returned {$status}). Do not redirect unknown "
                        . "URLs to /404.html or the home page; serve the 404 page with status 404.",
                ]];
            }

            if ($status !== 404) {
                // 2xx is the classic soft 404; other 4xx/5xx (401/403/410/5xx) are a different problem
                $explanation = $status >= 200 && $status < 300
                    ? "An SPA-style rewrite or host setting is answering for pages that do not exist, which "
                        . "search engines treat as soft 404s."
                    : "A firewall, login wall or server error may be answering before the site does.";

                return [[
                    'type' => 'error',
                    'scope' => 'Soft-404',
                    'message' => "Unknown URL /{$path} returned {$status} instead of 404. " . $explanation,
                ]];
            }
        }

        return [['type' => 'success', 'scope' => 'Soft-404', 'message' => 'Unknown URLs return 404.']];
    }
}
