<?php

namespace Cosmira\Connect\Tests;

use Cosmira\Connect\Protocol\ProxyProtocol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProxyProtocolTest extends TestCase
{
    public function test_v1_tcp4_and_tcp6_headers_yield_the_client_address_and_remainder(): void
    {
        $v4 = new ProxyProtocol;
        $this->assertTrue($v4->feed("PROXY TCP4 198.51.100.7 192.0.2.1 51234 25\r\nEHLO"));
        $this->assertSame('198.51.100.7', $v4->address());
        $this->assertSame('EHLO', $v4->remainder());

        $v6 = new ProxyProtocol;
        $this->assertTrue($v6->feed("PROXY TCP6 2001:db8::7 2001:db8::1 51234 465\r\n"));
        $this->assertSame('2001:db8::7', $v6->address());
        $this->assertSame('', $v6->remainder());
    }

    public function test_v1_unknown_uses_the_real_peer(): void
    {
        $parser = new ProxyProtocol;
        $this->assertTrue($parser->feed("PROXY UNKNOWN\r\nHELO"));
        $this->assertNull($parser->address());
        $this->assertSame('HELO', $parser->remainder());
    }

    public function test_fragmented_headers_are_reassembled_across_chunks(): void
    {
        $complete = false;
        $parser = new ProxyProtocol;
        foreach (str_split("PROXY TCP4 198.51.100.7 192.0.2.1 51234 25\r\n", 3) as $chunk) {
            $complete = $parser->feed($chunk);
            if ($complete) {
                break;
            }
        }

        $this->assertTrue($complete);
        $this->assertSame('198.51.100.7', $parser->address());
        $this->assertSame('', $parser->remainder());
    }

    public function test_v2_ipv4_ipv6_local_and_tlvs(): void
    {
        $v4 = new ProxyProtocol;
        $header = self::v2(0x01, 0x11, inet_pton('203.0.113.9').inet_pton('192.0.2.1').pack('nn', 40000, 25), "TLS\0\0\0");
        $this->assertTrue($v4->feed($header.'QUIT'));
        $this->assertSame('203.0.113.9', $v4->address());
        $this->assertSame('QUIT', $v4->remainder());

        $v6 = new ProxyProtocol;
        $header = self::v2(0x01, 0x21, inet_pton('2001:db8::9').inet_pton('2001:db8::1').pack('nn', 40000, 465));
        $this->assertTrue($v6->feed($header));
        $this->assertSame('2001:db8::9', $v6->address());

        $local = new ProxyProtocol;
        $this->assertTrue($local->feed(self::v2(0x00, 0x00, '', "\x01\x02").'EHLO'));
        $this->assertNull($local->address());
        $this->assertSame('EHLO', $local->remainder());
    }

    public function test_v2_ipv4_mapped_ipv6_is_normalised_to_ipv4(): void
    {
        $source = inet_pton('::ffff:203.0.113.9');
        $parser = new ProxyProtocol;
        $this->assertNotFalse($source);
        $this->assertTrue($parser->feed(self::v2(0x01, 0x21, $source.inet_pton('::ffff:192.0.2.1').pack('nn', 40000, 25))));
        $this->assertSame('203.0.113.9', $parser->address());
    }

    public function test_v2_header_is_reassembled_and_ignores_declared_tlvs(): void
    {
        $header = self::v2(0x01, 0x11, inet_pton('203.0.113.9').inet_pton('192.0.2.1').pack('nn', 40000, 25), 'abc');
        $parser = new ProxyProtocol;
        $complete = false;

        foreach (str_split($header, 5) as $chunk) {
            if ($parser->feed($chunk)) {
                $complete = true;
                break;
            }
        }

        $this->assertTrue($complete);
        $this->assertSame('203.0.113.9', $parser->address());
        $this->assertSame('', $parser->remainder());
    }

    #[DataProvider('malformedHeaders')]
    public function test_malformed_headers_are_rejected(string $payload): void
    {
        $parser = new ProxyProtocol;
        $this->expectException(\InvalidArgumentException::class);
        $parser->feed($payload);
    }

    public static function malformedHeaders(): array
    {
        return [
            'not a proxy header'       => ["EHLO client.example\r\n"],
            'missing CRLF terminator'  => ["PROXY TCP4 198.51.100.7 192.0.2.1 51234 25\n"],
            'unknown protocol'         => ["PROXY TCP5 198.51.100.7 192.0.2.1 51234 25\r\n"],
            'missing token'            => ["PROXY TCP4 198.51.100.7 192.0.2.1 51234\r\n"],
            'wrong v4 family'          => ["PROXY TCP4 ::1 192.0.2.1 51234 25\r\n"],
            'invalid port'             => ["PROXY TCP4 198.51.100.7 192.0.2.1 65536 25\r\n"],
            'oversized header'         => ['PROXY '.str_repeat('x', 600)],
            'bad v2 signature'         => ["\r\n\r\n\x00\r\nQUITE\n".str_repeat("\x00", 16)],
            'bad v2 version'           => ["\r\n\r\n\x00\r\nQUIT\n\x10\x11\x00\x0c".str_repeat("\x00", 12)],
            'bad v2 command'           => ["\r\n\r\n\x00\r\nQUIT\n\x22\x11\x00\x0c".str_repeat("\x00", 12)],
            'unsupported v2 family'    => ["\r\n\r\n\x00\r\nQUIT\n\x21\x31\x00\x00"],
            'unsupported v2 transport' => ["\r\n\r\n\x00\r\nQUIT\n\x21\x12\x00\x0c".str_repeat("\x00", 12)],
            'short v2 address block'   => ["\r\n\r\n\x00\r\nQUIT\n\x21\x11\x00\x04".str_repeat("\x00", 4)],
            'oversized v2 payload'     => ["\r\n\r\n\x00\r\nQUIT\n\x21\x00\xff\xff"],
        ];
    }

    public function test_trust_matching_supports_exact_ips_cidrs_and_families(): void
    {
        $this->assertTrue(ProxyProtocol::trusts('127.0.0.1', ['127.0.0.1']));
        $this->assertTrue(ProxyProtocol::trusts('10.1.2.3', ['10.0.0.0/8']));
        $this->assertTrue(ProxyProtocol::trusts('192.0.2.129', ['192.0.2.128/25']));
        $this->assertFalse(ProxyProtocol::trusts('192.0.2.127', ['192.0.2.128/25']));
        $this->assertTrue(ProxyProtocol::trusts('2001:db8:1::5', ['2001:db8::/32']));
        $this->assertFalse(ProxyProtocol::trusts('2001:db9::1', ['2001:db8::/32']));
        $this->assertTrue(ProxyProtocol::trusts('203.0.113.5', ['0.0.0.0/0']));
        $this->assertFalse(ProxyProtocol::trusts('2001:db8::1', ['0.0.0.0/0']));
        $this->assertFalse(ProxyProtocol::trusts('not-an-ip', ['127.0.0.0/8']));
        $this->assertFalse(ProxyProtocol::trusts('127.0.0.1', []));
        $this->assertFalse(ProxyProtocol::trusts('127.0.0.1', ['10.0.0.0/33', 'bad']));
    }

    private static function v2(int $command, int $familyTransport, string $addressBlock, string $tlv = ''): string
    {
        $payload = $addressBlock.$tlv;

        return "\r\n\r\n\x00\r\nQUIT\n".chr(0x20 | $command).chr($familyTransport).pack('n', strlen($payload)).$payload;
    }
}
