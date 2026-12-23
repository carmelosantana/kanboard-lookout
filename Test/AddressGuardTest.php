<?php

namespace Kanboard\Plugin\Lookout\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Lookout\Net\AddressGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Net/AddressGuard.php';

class AddressGuardTest extends TestCase
{
    public function testAPublicNameIsPinnedAndRebuilt(): void
    {
        $guard = $this->guard(['shop.example' => ['93.184.215.14', '2606:2800:21f:cb07::1']]);

        $this->assertSame(
            ['ok' => true, 'url' => 'https://shop.example/a?b=1', 'scheme' => 'https', 'host' => 'shop.example', 'port' => 443, 'ip' => '93.184.215.14', 'path' => '/a'],
            $guard->check('HTTPS://Shop.Example/a?b=1#part'),
        );
    }

    /** @return iterable<array{string, string}> */
    public static function refused(): iterable
    {
        foreach (['127.1', '0x7f.1', '2130706433', '0177.0.0.1', 'localhost', 'a.localhost', 'shop.example.', 'sh op.example', 'shop_', '-a.example'] as $host) {
            yield $host => ['http://' . $host . '/', $host === 'shop_' ? 'dns' : 'invalid'];
        }
        yield 'user part' => ['https://shop.example@evil.example/', 'invalid'];
        yield 'backslash' => ['https://shop.example\\@evil.example/', 'invalid'];
        yield 'line break' => ["https://shop.example/\r\nX: 1", 'invalid'];
        yield 'file' => ['file:///etc/passwd', 'invalid'];
        yield 'gopher' => ['gopher://shop.example/', 'invalid'];
        yield 'port' => ['https://shop.example:22/', 'port'];
        yield 'unknown name' => ['https://nothing.example/', 'dns'];
        foreach (['10.0.0.5', '172.31.0.1', '192.168.1.10', '100.64.0.1', '[fd12::1]'] as $host) {
            yield $host => ['http://' . $host . '/', 'private'];
        }
        foreach (['127.0.0.1', '127.8.8.8', '[::1]', '0.0.0.0', '169.254.169.254', '100.100.100.200', '168.63.129.16', '192.0.2.1', '203.0.113.9', '224.0.0.1', '255.255.255.255',
            '[::]', '[fe80::1]', '[fd00:ec2::254]', '[::ffff:169.254.169.254]', '[::ffff:10.0.0.1]', '[64:ff9b::a9fe:a9fe]', '[2002:7f00:1::]', '[2001:db8::1]'] as $host) {
            yield $host => ['http://' . $host . '/', 'blocked'];
        }
    }

    #[DataProvider('refused')]
    public function testRefuses(string $url, string $why): void
    {
        $this->assertSame(['ok' => false, 'why' => $why], $this->guard([])->check($url));
    }

    public function testOneBadAnswerRefusesTheName(): void
    {
        $guard = $this->guard(['mixed.example' => ['93.184.215.14', '10.0.0.1'], 'meta.example' => ['93.184.215.14', '169.254.169.254']]);

        $this->assertSame('private', $guard->check('https://mixed.example/')['why']);
        $this->assertSame('blocked', $guard->check('https://meta.example/')['why']);
    }

    public function testAnAdministratorOpensOnePrivateRangeAtATime(): void
    {
        $guard = $this->guard(['nas.example' => ['192.168.1.10'], 'meta.example' => ['169.254.169.254']], ['192.168.1.0/24']);

        $this->assertTrue($guard->check('http://nas.example/')['ok']);
        $this->assertTrue($guard->check('http://192.168.1.254/')['ok']);
        $this->assertSame('private', $guard->check('http://192.168.2.1/')['why']);
        $this->assertSame('private', $guard->check('http://10.0.0.1/')['why']);
        $this->assertSame('blocked', $guard->check('http://meta.example/')['why']);
    }

    /** @return iterable<array{string}> */
    public static function badRanges(): iterable
    {
        foreach (['127.0.0.0/8', '127.0.0.1/32', '::1/128', '169.254.0.0/16', '0.0.0.0/0', '10.0.0.0/7', '8.8.8.0/24', 'fd00:ec2::/64', '::/0', '192.168.1.0', '192.168.1.0/33', '192.168.1.0/x', 'nonsense/8', '100.100.0.0/16'] as $range) {
            yield $range => [$range];
        }
    }

    #[DataProvider('badRanges')]
    public function testARangeThatReachesFurtherIsRefused(string $range): void
    {
        $this->assertFalse(AddressGuard::isPrivateRange($range));
        $this->expectException(InvalidArgumentException::class);
        new AddressGuard([$range]);
    }

    public function testRangesInsidePrivateSpaceAreAccepted(): void
    {
        foreach (['10.0.0.0/8', '192.168.1.0/24', '192.168.1.10/32', 'fd12:3456::/32'] as $range) {
            $this->assertTrue(AddressGuard::isPrivateRange($range), $range);
        }
    }

    public function testTheServersOwnAddressesStayClosedInAnOpenRange(): void
    {
        $guard = new AddressGuard(['10.1.0.0/16', 'fd12::/16'], static fn (string $h): array => ['me.example' => ['10.1.0.7'], 'both.example' => ['10.1.0.8', 'fd12::7'], 'public.example' => ['93.184.215.14']][$h] ?? [], own: ['10.1.0.7', 'fd12::7', '93.184.215.14']);

        $this->assertTrue($guard->check('http://10.1.0.8/')['ok']);
        foreach (['http://10.1.0.7/', 'http://[fd12:0::7]/', 'https://me.example/', 'https://both.example/', 'https://public.example:8443/', 'http://93.184.215.14:8080/'] as $url) {
            $this->assertSame('blocked', $guard->check($url)['why'] ?? '', $url);
        }
        // A site on the same machine as Kanboard is asked where everyone else asks it.
        $this->assertTrue($guard->check('https://public.example/')['ok']);
        $this->assertTrue($guard->check('http://public.example/')['ok']);
    }

    public function testKnowsTheAddressesOfThisMachine(): void
    {
        $own = AddressGuard::ownAddresses();
        $this->assertContains('127.0.0.1', $own);
        foreach (array_filter($own, static fn (string $ip): bool => AddressGuard::isPrivateAddress($ip) && !str_starts_with($ip, '127.') && !str_contains($ip, ':')) as $ip) {
            $this->assertSame('blocked', (new AddressGuard([$ip . '/32']))->check("http://$ip/")['why'] ?? '', $ip);
        }
    }

    public function testPicksIpv6WhenThatIsAllThereIs(): void
    {
        $this->assertSame('2606:4700::1111', $this->guard(['six.example' => ['2606:4700::1111']])->check('https://six.example/')['ip']);
    }

    /** @param array<string, list<string>> $names @param list<string> $ranges */
    private function guard(array $names, array $ranges = []): AddressGuard
    {
        return new AddressGuard($ranges, static fn (string $host): array => $names[$host] ?? [], own: []);
    }
}
