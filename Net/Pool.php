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
    /** Where the text a check looks for has to be. The rest of a page is never downloaded. */
    public const BODY_LIMIT = 65_536;
    /** One check with all its redirects: bytes from the network, and bytes after unpacking. */
    private const DOWNLOAD_LIMIT = 4 * self::BODY_LIMIT;
    private const UNPACKED_LIMIT = 4 * self::BODY_LIMIT;
    private const HEADER_LIMIT = self::BODY_LIMIT;

    /**
     * @param ?Closure(): bool $stopped the kill switch, read before every request
     * @param ?Closure(array-key): bool $skip whether this one may no longer be asked, read before every request
     * @param array<int, mixed> $extra more curl options, for a test's own server
     * @param ?Resolver $names looks names up while other checks go on. The probes' guard has to use the same one.
     */
    public function __construct(private readonly ?Closure $stopped = null, private readonly ?Closure $skip = null, private readonly array $extra = [], private readonly ?Resolver $names = null)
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
        $named = []; // [key, probe, whether it has asked before], while its name is looked up
        $ready = []; // [key, probe, options, address, whether it has asked before]
        $results = $used = [];

        while (true) {
            foreach ($named as $i => [$key, $probe, $began]) {
                if (!$began && $deadline !== null && microtime(true) >= $deadline) {
                    unset($named[$i]);
                } elseif ($this->names->ready($probe->name())) {
                    unset($named[$i]);
                    $this->queue($key, $probe, $began, $deadline, $ready, $results);
                }
            }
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
                        $probes = $ready = $named = [];
                        break;
                    }
                    if ($this->skip !== null && ($this->skip)($next[0])) {
                        continue;
                    }
                    if (!$next[4] && $deadline !== null && microtime(true) >= $deadline) {
                        $probes = [];
                        $ready = array_filter($ready, static fn (array $r): bool => $r[4]);
                        continue;
                    }
                    [$key, $probe, $options, $address] = $next;
                    $busy[$address] = ($busy[$address] ?? 0) + 1;
                    $used[$key] ??= (object) ['headers' => 0, 'download' => 0, 'unpacked' => 0];
                    $answer = (object) ['location' => '', 'body' => '', 'full' => false, 'download' => 0];
                    $running[self::start($multi, $this->extra + $options, $answer, $used[$key])] = [$key, $probe, $address, $answer];
                } elseif ($probes !== [] && count($ready) + count($named) < self::AHEAD && ($deadline === null || microtime(true) < $deadline)) {
                    $key = array_key_first($probes);
                    if ($this->mustWait($probes[$key])) {
                        $named[] = [$key, $probes[$key], false];
                    } else {
                        $this->queue($key, $probes[$key], false, $deadline, $ready, $results);
                    }
                    unset($probes[$key]);
                } else {
                    break;
                }
            }
            if (count($running) === 0) {
                if ($named === []) {
                    break;
                }
                $this->names->wait(0.2);
                continue;
            }

            curl_multi_exec($multi, $active);
            while ($info = curl_multi_info_read($multi)) {
                $handle = $info['handle'];
                [$key, $probe, $address, $answer] = $running[$handle];
                unset($running[$handle]);
                --$busy[$address];
                $probe->answer(self::read($handle, $info['result'], $answer));
                curl_multi_remove_handle($multi, $handle);
                if ($this->mustWait($probe)) {
                    $named[] = [$key, $probe, true];
                } else {
                    $this->queue($key, $probe, true, $deadline, $ready, $results);
                }
            }
            if (count($running) > 0 && curl_multi_select($multi, $named === [] ? 0.2 : 0.02) === -1) {
                usleep(5_000);
            }
            if ($named !== []) {
                $this->names->wait(0);
            }
        }

        ksort($results);

        return $results;
    }

    private function mustWait(Probe $probe): bool
    {
        $name = $this->names === null ? null : $probe->name();

        return $name !== null && !$this->names->ready($name);
    }

    /** Asks the probe for its next request, which goes to the front so a check that began ends soon. */
    private function queue(int|string $key, Probe $probe, bool $began, ?float $deadline, array &$ready, array &$results): void
    {
        $options = $probe->request();
        if ($options === null) {
            $result = $probe->result();
            // When the time was up, a missing name says nothing about the site.
            if ($result['error'] !== 'dns' || $deadline === null || microtime(true) < $deadline) {
                $results[$key] = $result;
            }
        } elseif ($began) {
            array_unshift($ready, [$key, $probe, $options, self::address($options), true]);
        } else {
            $ready[] = [$key, $probe, $options, self::address($options), false];
        }
    }

    private static function start(CurlMultiHandle $multi, array $options, object $kept, object $used): CurlHandle
    {
        $handle = curl_init();
        curl_setopt_array($handle, $options + [
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use ($kept, $used): int {
                $used->headers += strlen($line);
                if ($used->headers > self::HEADER_LIMIT) {
                    return 0; // ends it
                }
                if (stripos($line, 'location:') === 0) {
                    $kept->location = substr(trim(substr($line, 9)), 0, 2048);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($kept, $used): int {
                $used->unpacked += strlen($chunk);
                $kept->body .= substr($chunk, 0, self::BODY_LIMIT - strlen($kept->body));
                $kept->full = strlen($kept->body) >= self::BODY_LIMIT || $used->unpacked >= self::UNPACKED_LIMIT;

                return $kept->full ? 0 : strlen($chunk); // 0 ends the download
            },
            // What was unpacked says nothing about what came in, so that is counted too.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function ($handle, int $size, int $now) use ($kept, $used): int {
                $used->download += max(0, $now - $kept->download);
                $kept->download = max($now, $kept->download);
                $kept->full = $kept->full || $used->download >= self::DOWNLOAD_LIMIT;

                return $used->download >= self::DOWNLOAD_LIMIT ? 1 : 0; // 1 ends it
            },
        ]);
        curl_multi_add_handle($multi, $handle);

        return $handle;
    }

    private static function read(CurlHandle $handle, int $errno, object $answer): array
    {
        $until = strtotime((string) (curl_getinfo($handle, CURLINFO_CERTINFO)[0]['Expire date'] ?? ''));

        return [
            'errno' => in_array($errno, [CURLE_WRITE_ERROR, CURLE_ABORTED_BY_CALLBACK], true) && $answer->full ? 0 : $errno,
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
