<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Net\AddressGuard;
use Kanboard\Plugin\Lookout\Net\Probe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Net/AddressGuard.php';
require_once __DIR__ . '/../Net/Probe.php';

/** The rules of one check, without a network: what is asked, hop by hop, and what the answers mean. */
class ProbeTest extends TestCase
{
    private const NAMES = [
        'shop.example' => ['93.184.215.14'], 'www.shop.example' => ['93.184.215.15'], 'inside.example' => ['10.0.0.1'], 'meta.example' => ['169.254.169.254'],
    ];

    public function testTheRequestIsPinnedAndNothingIsLeftToCurl(): void
    {
        $options = $this->probe()->request();

        $this->assertSame('https://shop.example/', $options[CURLOPT_URL]);
        $this->assertSame(['shop.example:443:93.184.215.14'], $options[CURLOPT_RESOLVE]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame('', $options[CURLOPT_PROXY]);
        $this->assertSame('*', $options[CURLOPT_NOPROXY]);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertStringStartsWith('Lookout/', $options[CURLOPT_USERAGENT]);
    }

    public function testAnAnswerBelow400IsUp(): void
    {
        $result = $this->run1($this->probe(), $this->answer(200, 0.12, ['cert_until' => 1_800_000_000]));

        $this->assertTrue($result['ok']);
        $this->assertSame([200, 120, 1_800_000_000, null, []], [$result['status'], $result['ms'], $result['cert_until'], $result['error'], $result['hops']]);
    }

    /** @return iterable<string, array{array<string, mixed>, int, bool}> */
    public static function expectations(): iterable
    {
        yield 'below 400 takes 399' => [[], 399, true];
        yield 'below 400 refuses 400' => [[], 400, false];
        yield '2xx refuses 304' => [['expect' => '200-299'], 304, false];
        yield 'a listed 403' => [['expect' => '200-399,403'], 403, true];
        yield 'next to a listed 403' => [['expect' => '200-399,403'], 404, false];
    }

    #[DataProvider('expectations')]
    public function testCountsAsUp(array $spec, int $status, bool $ok): void
    {
        $result = $this->run1($this->probe($spec), $this->answer($status));

        $this->assertSame([$ok, $ok ? null : 'status'], [$result['ok'], $result['error']]);
    }

    public function testRefusedAddressesNeverReachTheNetwork(): void
    {
        foreach (['http://inside.example/' => 'private', 'http://meta.example/' => 'blocked', 'https://shop.example:22/' => 'port', 'https://gone.example/' => 'dns'] as $url => $why) {
            $probe = $this->probe(['url' => $url]);
            $this->assertNull($probe->request(), $url);
            $this->assertSame([false, $why], [$probe->result()['ok'], $probe->result()['error']]);
        }
    }

    public function testEachRedirectIsCheckedAndPinnedAgain(): void
    {
        $probe = $this->probe();
        $probe->request();
        $probe->answer($this->answer(301, 0.05, ['location' => 'https://www.shop.example/home?session=abc']));
        $options = $probe->request();

        $this->assertSame(['www.shop.example:443:93.184.215.15'], $options[CURLOPT_RESOLVE]);
        $result = $this->run1($probe, $this->answer(200, 0.1), false);
        $this->assertSame([true, 150], [$result['ok'], $result['ms']]);
        $this->assertSame([['status' => 301, 'to' => 'https://www.shop.example/home']], $result['hops']);
        $this->assertStringNotContainsString('session', json_encode($result));
    }

    public function testARedirectIntoAPrivateNetworkStopsAtThatHop(): void
    {
        foreach (['http://www.shop.example/' => 'downgrade', 'http://inside.example/' => 'private', 'https://inside.example/' => 'private', 'https://169.254.169.254/latest' => 'blocked', 'https://127.1/' => 'invalid', 'file:///etc/passwd' => 'invalid'] as $to => $why) {
            $probe = $this->probe();
            $probe->request();
            $probe->answer($this->answer(302, 0.01, ['location' => $to]));

            $this->assertNull($probe->request(), $to);
            $this->assertSame([false, $why, 302], [$probe->result()['ok'], $probe->result()['error'], $probe->result()['status']], $to);
        }
    }

    public function testHttpMayMoveToHttps(): void
    {
        $probe = $this->probe(['url' => 'http://shop.example/']);
        $probe->request();
        $probe->answer($this->answer(301, 0.01, ['location' => 'https://shop.example/']));

        $this->assertNotNull($probe->request());
    }

    /** @return iterable<array{string, string}> */
    public static function relative(): iterable
    {
        yield ['/login', 'https://shop.example/login'];
        yield ['next', 'https://shop.example/a/next'];
        yield ['?page=2', 'https://shop.example/a/b?page=2'];
        yield ['//www.shop.example/x', 'https://www.shop.example/x'];
        yield ['../up', 'https://shop.example/up'];
        yield ['/a b', 'https://shop.example/a%20b'];
    }

    #[DataProvider('relative')]
    public function testRelativeRedirects(string $location, string $url): void
    {
        $probe = $this->probe(['url' => 'https://shop.example/a/b']);
        $probe->request();
        $probe->answer($this->answer(302, 0.01, ['location' => $location]));

        $this->assertSame($url, $probe->request()[CURLOPT_URL]);
    }

    public function testStopsAfterFiveRedirects(): void
    {
        $probe = $this->probe();
        for ($i = 0; $i < 6; ++$i) {
            $this->assertNotNull($probe->request(), "request $i");
            $probe->answer($this->answer(302, 0.01, ['location' => "/$i"]));
        }

        $this->assertNull($probe->request());
        $this->assertSame('redirects', $probe->result()['error']);
        $this->assertCount(5, $probe->result()['hops']);
    }

    public function testHeadersStayOnTheirOwnSite(): void
    {
        $probe = $this->probe(['headers' => ['X-Key' => 'topsecret']]);
        $this->assertContains('X-Key: topsecret', $probe->request()[CURLOPT_HTTPHEADER]);
        $probe->answer($this->answer(302, 0.01, ['location' => '/same']));
        $this->assertContains('X-Key: topsecret', $probe->request()[CURLOPT_HTTPHEADER]);
        $probe->answer($this->answer(302, 0.01, ['location' => 'https://www.shop.example/']));
        $this->assertSame([], preg_grep('/topsecret/', $probe->request()[CURLOPT_HTTPHEADER]));
        $probe->answer($this->answer(302, 0.01, ['location' => 'https://shop.example/back']));
        $this->assertSame([], preg_grep('/topsecret/', $probe->request()[CURLOPT_HTTPHEADER]), 'not after leaving once');

        $this->assertStringNotContainsString('topsecret', json_encode($this->run1($probe, $this->answer(500), false)));
    }

    public function testTheTimeLimitCoversTheWholeCheck(): void
    {
        $probe = $this->probe(['timeout' => 10]);
        $this->assertSame(10_000, $probe->request()[CURLOPT_TIMEOUT_MS]);
        $probe->answer($this->answer(302, 7.5, ['location' => '/slow']));
        $this->assertSame(2_500, $probe->request()[CURLOPT_TIMEOUT_MS]);
        $probe->answer($this->answer(302, 2.5, ['location' => '/slower']));

        $this->assertNull($probe->request());
        $this->assertSame('timeout', $probe->result()['error']);
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function failures(): iterable
    {
        yield 'timeout' => [CURLE_OPERATION_TIMEDOUT, 0, 'timeout'];
        yield 'nobody listens' => [CURLE_COULDNT_CONNECT, 0, 'connect'];
        yield 'expired' => [CURLE_SSL_PEER_CERTIFICATE, 10, 'cert_expired'];
        yield 'wrong name' => [CURLE_SSL_PEER_CERTIFICATE, 62, 'cert_name'];
        yield 'untrusted' => [CURLE_SSL_PEER_CERTIFICATE, 18, 'cert'];
        yield 'no name match, no code' => [CURLE_SSL_PEER_CERTIFICATE, 0, 'cert'];
        yield 'handshake' => [CURLE_SSL_CONNECT_ERROR, 0, 'tls'];
        yield 'empty answer' => [CURLE_GOT_NOTHING, 0, 'dropped'];
        yield 'reset' => [CURLE_RECV_ERROR, 0, 'dropped'];
    }

    #[DataProvider('failures')]
    public function testFailuresBecomeAPlainReason(int $errno, int $verify, string $error): void
    {
        $result = $this->run1($this->probe(), ['errno' => $errno, 'verify' => $verify, 'message' => 'raw text with 10.0.0.9'] + $this->answer(0));

        $this->assertSame([false, $error], [$result['ok'], $result['error']]);
        $this->assertStringNotContainsString('raw text', json_encode($result));
    }

    public function testTextOnThePageAnswersOnlyYesOrNo(): void
    {
        $spec = ['text' => 'Add to basket'];
        $yes = $this->run1($this->probe($spec), $this->answer(200, 0.1, ['body' => '<h1>Secret plans</h1>Add to basket']));
        $no = $this->run1($this->probe($spec), $this->answer(200, 0.1, ['body' => '<h1>Secret plans</h1>']));

        $this->assertSame([true, null, false, 'text'], [$yes['ok'], $yes['error'], $no['ok'], $no['error']]);
        $this->assertStringNotContainsString('Secret', json_encode([$yes, $no]));
    }

    public function testATextIsNeverSoughtOnAPrivateAddress(): void
    {
        $guard = new AddressGuard(['10.0.0.0/8'], static fn (): array => ['10.0.0.1']);
        $probe = new Probe(['url' => 'http://inside.example/', 'text' => 'guess'], $guard);

        $this->assertNull($probe->request());
        $this->assertSame('text_private', $probe->result()['error']);
    }

    public function testTheTitleIsCleanedAndOnlyKeptWhenAsked(): void
    {
        $body = "<head><title>\n  Harvest &amp; Co \u{202e}evil\u{0007} " . str_repeat('x', 200) . '</title>';
        $this->assertArrayNotHasKey('title', $this->run1($this->probe(), $this->answer(200, 0.1, ['body' => $body])));
        $title = $this->run1($this->probe(['title' => true]), $this->answer(200, 0.1, ['body' => $body]))['title'];

        $this->assertStringStartsWith('Harvest & Co evil x', $title);
        $this->assertSame(80, mb_strlen($title));
        $this->assertSame('', $this->run1($this->probe(['title' => true]), $this->answer(200, 0.1, ['body' => "<title>\xff\xfe</title>"]))['title']);
    }

    public function testHeadAsksForNoBody(): void
    {
        $this->assertTrue($this->probe(['method' => 'HEAD'])->request()[CURLOPT_NOBODY]);
        $this->assertArrayNotHasKey(CURLOPT_NOBODY, $this->probe(['method' => 'HEAD', 'text' => 'x'])->request(), 'text needs a body');
    }

    private function probe(array $spec = []): Probe
    {
        return new Probe($spec + ['url' => 'https://shop.example/'], new AddressGuard([], static fn (string $h): array => self::NAMES[$h] ?? []));
    }

    private function run1(Probe $probe, array $answer, bool $ask = true): array
    {
        if ($ask) {
            $this->assertNotNull($probe->request());
        }
        $probe->answer($answer);
        $this->assertNull($probe->request());

        return $probe->result();
    }

    private function answer(int $status, float $seconds = 0.1, array $more = []): array
    {
        return $more + ['errno' => 0, 'verify' => 0, 'status' => $status, 'seconds' => $seconds, 'location' => '', 'body' => '', 'cert_until' => null];
    }
}
