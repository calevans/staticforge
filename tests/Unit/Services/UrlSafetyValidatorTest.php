<?php

declare(strict_types=1);

namespace EICC\StaticForge\Tests\Unit\Services;

use EICC\StaticForge\Services\UrlSafetyValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UrlSafetyValidatorTest extends TestCase
{
    public function testAllowsPublicHttpsUrl(): void
    {
        $this->expectNotToPerformAssertions();
        UrlSafetyValidator::assertSafe('https://93.184.216.34/path');
    }

    public function testAllowsPublicHttpUrl(): void
    {
        $this->expectNotToPerformAssertions();
        UrlSafetyValidator::assertSafe('http://8.8.8.8/');
    }

    public function testRejectsFileScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/scheme must be http or https/');
        UrlSafetyValidator::assertSafe('file:///etc/passwd');
    }

    public function testRejectsGopherScheme(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UrlSafetyValidator::assertSafe('gopher://example.com/');
    }

    public function testRejectsMissingHost(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UrlSafetyValidator::assertSafe('https:///path-only');
    }

    public function testRejectsLoopbackIp(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/private, loopback, or reserved/');
        UrlSafetyValidator::assertSafe('http://127.0.0.1/');
    }

    public function testRejectsIpv6Loopback(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UrlSafetyValidator::assertSafe('http://[::1]/');
    }

    public function testRejectsPrivateRfc1918Address(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UrlSafetyValidator::assertSafe('http://10.0.0.5/');
    }

    public function testRejectsLinkLocalAddress(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UrlSafetyValidator::assertSafe('http://169.254.169.254/latest/meta-data/');
    }

    public function testRejectsUnresolvableHost(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Could not resolve host/');
        UrlSafetyValidator::assertSafe('https://this-host-does-not-exist.invalid/');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicIpProvider(): array
    {
        return [
            'public ipv4' => ['8.8.8.8'],
            'second public ipv4' => ['93.184.216.34'],
            'public ipv6' => ['2606:4700:4700::1111'],
            'just outside cgnat' => ['100.128.0.1'],
            'nat64 to public' => ['64:ff9b::808:808'],
            '6to4 to public' => ['2002:808:808::1'],
        ];
    }

    #[DataProvider('publicIpProvider')]
    public function testIsPublicIpAcceptsPublicAddresses(string $ip): void
    {
        $this->assertTrue(UrlSafetyValidator::isPublicIp($ip));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonPublicIpProvider(): array
    {
        return [
            'ipv4 loopback' => ['127.0.0.1'],
            'ipv6 loopback' => ['::1'],
            'private 10/8' => ['10.0.0.1'],
            'private 172.16/12' => ['172.16.5.4'],
            'private 192.168/16' => ['192.168.1.1'],
            'ipv6 unique local' => ['fd00::1'],
            'link-local metadata' => ['169.254.169.254'],
            'ipv6 link-local' => ['fe80::1'],
            'cgnat low' => ['100.64.0.1'],
            'cgnat metadata' => ['100.100.100.200'],
            'cgnat high' => ['100.127.255.254'],
            'benchmarking' => ['198.18.0.1'],
            'ietf protocol assignments' => ['192.0.0.8'],
            'documentation v4' => ['203.0.113.5'],
            'multicast v4' => ['224.0.0.1'],
            'broadcast' => ['255.255.255.255'],
            'multicast v6' => ['ff02::1'],
            'site-local v6' => ['fec0::1'],
            'documentation v6' => ['2001:db8::1'],
            'nat64 to loopback' => ['64:ff9b::7f00:1'],
            'nat64 to metadata' => ['64:ff9b::a9fe:a9fe'],
            'local-use nat64' => ['64:ff9b:1::1'],
            '6to4 to loopback' => ['2002:7f00:1::1'],
            'ipv4-mapped loopback' => ['::ffff:127.0.0.1'],
            'unspecified' => ['0.0.0.0'],
            'reserved class E' => ['240.0.0.1'],
            'not an ip' => ['not-an-ip'],
            'empty string' => [''],
        ];
    }

    #[DataProvider('nonPublicIpProvider')]
    public function testIsPublicIpRejectsNonPublicAddresses(string $ip): void
    {
        $this->assertFalse(UrlSafetyValidator::isPublicIp($ip));
    }
}
