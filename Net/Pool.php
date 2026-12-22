<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Net;

use Closure;
use CurlHandle;
use CurlMultiHandle;
use SplObjectStorage;

/** Runs many checks side by side, so one slow site can't hold up the rest. */
final class Pool
{
    public const AT_ONCE = 20;
    public const PER_ADDRESS = 2;
    /** Checks looked up and ready to go, so many monitors on one busy address don't block the others. */
    private const AHEAD = 200;
    /** Enough for a page's title and the text a check looks for. The rest is never downloaded. */
    public const BODY_LIMIT = 65_536;

    /** @param ?Closure(): bool $stopped the kill switch, read before every request */
    public function __construct(private readonly ?Closure $stopped = null)
    {
    }

    /**
     * @param array<array-key, Probe> $probes
     * @param ?float $deadline start nothing new after this time
     * @return array<array-key, array> results under the same keys. A check that never started has none: it was not checked.
     */
    public function run(array $probes, ?float $deadline = null): array
    {
        $multi = curl_multi_init();
        $running = new SplObjectStorage();
        $busy = [];
        $ready = []; // [key, probe, options, address, whether it has asked before]
        $results = [];

        while (true) {
            while (count($running) < self::AT_ONCE) {
                $next = null;
                foreach ($ready as $i => $next) {
                    if (($busy[$next[3]] ?? 0) < self::PER_ADDRESS) {
                        break;
                    }
                    $next = null;
                }
                if ($next !== null) {
                    unset($ready[$i]);
                    if ($this->stopped !== null && ($this->stopped)()) {
                        $probes = $ready = [];
                        break;
                    }
                    if (!$next[4] && $deadline !== null && microtime(true) >= $deadline) {
                        $probes = [];
                        $ready = array_filter($ready, static fn (array $r): bool => $r[4]);
                        continue;
                    }
                    [$key, $probe, $options, $address] = $next;
                    $busy[$address] = ($busy[$address] ?? 0) + 1;
                    $answer = (object) ['location' => '', 'body' => '', 'full' => false];
                    $running[self::start($multi, $options, $answer)] = [$key, $probe, $address, $answer];
                } elseif ($probes !== [] && count($ready) < self::AHEAD && ($deadline === null || microtime(true) < $deadline)) {
                    $key = array_key_first($probes);
                    $this->queue($key, $probes[$key], false, $ready, $results);
                    unset($probes[$key]);
                } else {
                    break;
                }
            }
            if (count($running) === 0) {
                break;
            }

            curl_multi_exec($multi, $active);
            while ($info = curl_multi_info_read($multi)) {
                $handle = $info['handle'];
                [$key, $probe, $address, $answer] = $running[$handle];
                unset($running[$handle]);
                --$busy[$address];
                $probe->answer(self::read($handle, $info['result'], $answer));
                curl_multi_remove_handle($multi, $handle);
                $this->queue($key, $probe, true, $ready, $results);
            }
            if (count($running) > 0 && curl_multi_select($multi, 0.2) === -1) {
                usleep(5_000);
            }
        }

        ksort($results);

        return $results;
    }

    /** Asks the probe for its next request, which goes to the front so a check that began ends soon. */
    private function queue(int|string $key, Probe $probe, bool $began, array &$ready, array &$results): void
    {
        $options = $probe->request();
        if ($options === null) {
            $results[$key] = $probe->result();
        } elseif ($began) {
            array_unshift($ready, [$key, $probe, $options, self::address($options), true]);
        } else {
            $ready[] = [$key, $probe, $options, self::address($options), false];
        }
    }

    private static function start(CurlMultiHandle $multi, array $options, object $kept): CurlHandle
    {
        $handle = curl_init();
        curl_setopt_array($handle, $options + [
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($kept): int {
                if (stripos($line, 'location:') === 0) {
                    $kept->location = substr(trim(substr($line, 9)), 0, 2048);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($kept): int {
                $kept->body .= substr($chunk, 0, self::BODY_LIMIT - strlen($kept->body));
                $kept->full = strlen($kept->body) >= self::BODY_LIMIT;

                return $kept->full ? 0 : strlen($chunk); // 0 ends the download
            },
        ]);
        curl_multi_add_handle($multi, $handle);

        return $handle;
    }

    private static function read(CurlHandle $handle, int $errno, object $answer): array
    {
        $until = strtotime((string) (curl_getinfo($handle, CURLINFO_CERTINFO)[0]['Expire date'] ?? ''));

        return [
            'errno' => $errno === CURLE_WRITE_ERROR && $answer->full ? 0 : $errno,
            'verify' => (int) curl_getinfo($handle, CURLINFO_SSL_VERIFYRESULT),
            'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'seconds' => (float) curl_getinfo($handle, CURLINFO_TOTAL_TIME),
            'location' => $answer->location,
            'body' => $answer->body,
            'cert_until' => $until === false ? null : $until,
        ];
    }

    private static function address(array $options): string
    {
        return explode(':', $options[CURLOPT_RESOLVE][0], 3)[2];
    }
}
