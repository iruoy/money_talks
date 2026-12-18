<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\AllowedIp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllowedIpTest extends TestCase
{
    #[DataProvider('validAddresses')]
    public function testCanonicalAddress(string $input, string $expected): void
    {
        $this->assertSame($expected, AllowedIp::normalize($input));
        $this->assertSame($expected, new AllowedIp($input)->getAddress());
        $this->assertSame($expected, AllowedIp::normalize($expected));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validAddresses(): iterable
    {
        yield 'IPv4 host with surrounding whitespace' => [" \t192.0.2.7\n", '192.0.2.7'];
        yield 'IPv4 full-length prefix' => ['192.0.2.7/32', '192.0.2.7'];
        yield 'IPv4 network' => ['192.0.2.7/024', '192.0.2.0/24'];
        yield 'IPv4 partial byte' => ['192.0.2.199/26', '192.0.2.192/26'];
        yield 'IPv4 zero prefix' => ['192.0.2.7/0', '0.0.0.0/0'];
        yield 'IPv6 host' => ['2001:0DB8:0000:0000:0000:0000:0000:0042', '2001:db8::42'];
        yield 'IPv6 full-length prefix' => ['2001:DB8::42/128', '2001:db8::42'];
        yield 'IPv6 partial byte' => ['2001:0DB8:ABCD:ffff:ffff::1/53', '2001:db8:abcd:f800::/53'];
        yield 'IPv6 zero prefix' => ['2001:db8::42/0', '::/0'];
        yield 'IPv4-mapped IPv6' => ['::FFFF:C000:0207', '::ffff:192.0.2.7'];
    }

    #[DataProvider('invalidAddresses')]
    public function testRejectsInvalidAddress(string $input): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AllowedIp($input);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'host name' => ['localhost'];
        yield 'invalid IPv4' => ['192.0.2.256'];
        yield 'invalid IPv6' => ['2001:db8:::1'];
        yield 'IPv4 with port' => ['192.0.2.7:443'];
        yield 'IPv6 with port' => ['[2001:db8::42]:443'];
        yield 'IPv6 scope' => ['fe80::1%eth0'];
        yield 'null byte' => ["::1\0"];
        yield 'empty prefix' => ['192.0.2.7/'];
        yield 'negative prefix' => ['192.0.2.7/-1'];
        yield 'decimal prefix' => ['192.0.2.7/24.0'];
        yield 'extra separator' => ['192.0.2.7/24/24'];
        yield 'IPv4 oversized prefix' => ['192.0.2.7/33'];
        yield 'IPv6 oversized prefix' => ['2001:db8::42/129'];
        yield 'overflowing prefix' => ['2001:db8::42/999999999999999999999999'];
    }
}
