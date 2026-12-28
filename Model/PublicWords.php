<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Lookout\Model;

/** What the page says, in plain words. Made from the public view alone. Visitors read English until pages can have a language. */
final class PublicWords
{
    /** Seconds without a check, from here on, are a gap in a day and not a check that came a little late. */
    private const GAP = 900;

    /** @return 'ok'|'trouble'|'planned'|'unknown' */
    public static function state(array $view): string
    {
        $services = self::services($view);
        $states = array_column($services, 'state');

        return match (true) {
            array_any($view['open'], static fn (array $n): bool => $n['kind'] === 'outage'), in_array('down', $states, true) => 'trouble',
            $view['open'] !== [] => 'planned',
            !$view['checks']['stalled'] && in_array('up', $states, true) => 'ok',
            default => 'unknown',
        };
    }

    public static function sentence(array $view): string
    {
        $services = self::services($view);
        $states = array_unique(array_column($services, 'state'));
        $state = self::state($view);
        $lead = self::lead($view);
        if ($state === 'trouble') {
            if (($lead['kind'] ?? '') === 'outage' && $lead['title'] !== null) {
                $more = count(array_filter($view['open'], static fn (array $n): bool => $n['kind'] === 'outage')) - 1;

                return $more === 0 ? self::full($lead['title']) : rtrim($lead['title'], '.') . sprintf(', and %d more problem%s.', $more, $more === 1 ? '' : 's');
            }
            $down = array_column(array_filter($services, static fn (array $s): bool => $s['state'] === 'down'), 'name') ?: self::names($view, $lead['services'] ?? []);

            return self::list($down) . (count($down) === 1 ? ' does' : ' do') . ' not work.';
        }

        return match (true) {
            $state === 'planned' => 'Planned work: ' . self::full($lead['title']),
            $state === 'ok' && $states === ['up'] => count($services) === 1 ? $services[0]['name'] . ' works.' : 'Everything works.',
            $state === 'ok' => 'What we check works.',
            $states === ['new'] && !$view['checks']['stalled'] => 'We just started watching.',
            default => 'We can\'t tell right now.',
        };
    }

    /** The notice the page is about: an outage a person wrote about, before all one the checks still see, then any outage, then planned work. */
    public static function lead(array $view): ?array
    {
        $outages = array_values(array_filter($view['open'], static fn (array $n): bool => $n['kind'] === 'outage'));
        $written = array_values(array_filter($outages, static fn (array $n): bool => $n['title'] !== null));
        $down = array_column(array_filter(self::services($view), static fn (array $s): bool => $s['state'] === 'down'), 'key');

        return array_find($written, static fn (array $n): bool => array_intersect($n['services'], $down) !== []) ?? $written[0] ?? $outages[0] ?? $view['open'][0] ?? null;
    }

    /** Everything else that is open. @return list<array> */
    public static function others(array $view): array
    {
        $at = array_search(self::lead($view), $view['open'], true);

        return array_values(array_diff_key($view['open'], [$at => 0]));
    }

    /** What a visitor can still use while something is wrong. Empty when nobody can say so. */
    public static function still(array $view): string
    {
        $about = array_column($view['open'], 'services');
        if ($view['open'] === [] || $view['checks']['stalled'] || in_array([], $about, true)) {
            return '';
        }
        $names = array_values(array_column(array_filter(self::services($view), static fn (array $s): bool => $s['state'] === 'up' && !in_array($s['key'], array_merge(...$about), true)), 'name'));

        return $names === [] ? '' : self::list($names) . (count($names) === 1 ? ' still works.' : ' still work.');
    }

    /** @return 'empty'|'up'|'down'|'mixed'|'planned'|'unknown' */
    public static function day(array $day): string
    {
        if (!$day['known']) {
            return 'empty';
        }
        $gap = $day['unknown_s'] >= self::GAP || $day['up_s'] + $day['down_s'] + $day['planned_s'] === 0;

        return match (true) {
            $day['down_s'] > 0 => $gap ? 'mixed' : 'down',
            $gap => 'unknown',
            $day['planned_s'] > 0 => 'planned',
            default => 'up',
        };
    }

    public static function dayText(array $day): string
    {
        $kind = self::day($day);
        $parts = $kind === 'empty' ? ['not watched yet'] : array_filter([
            $day['down_s'] > 0 ? 'down for ' . self::span($day['down_s']) : '',
            $kind === 'unknown' || $kind === 'mixed' ? 'not checked' . ($day['unknown_s'] > 0 ? ' for ' . self::span($day['unknown_s']) : '') : '',
            $day['planned_s'] > 0 ? 'planned work for ' . self::span($day['planned_s']) : '',
        ]);

        return gmdate('j M', strtotime($day['day'] . ' UTC')) . ': ' . (implode(', ', $parts) ?: 'no problems');
    }

    /** Visitors who knew before we did. */
    public static function credit(array $notice): string
    {
        $first = $notice['told_first'];

        return match (true) {
            $first === null => '',
            $first['minutes'] === null => 'You told us. Our checks did not see it.',
            default => 'You told us first, ' . self::span($first['minutes'] * 60) . ' before our checks were sure.',
        };
    }

    /** @param ?array{kept: int, late: int} $promises */
    public static function record(?array $promises): string
    {
        $all = ($promises['kept'] ?? 0) + ($promises['late'] ?? 0);

        return match (true) {
            $all === 0 => '',
            $all === 1 => 'The update came ' . ($promises['kept'] === 1 ? 'by the time' : 'later than') . ' we promised.',
            default => ($promises['late'] === 0 ? 'All ' . $all : $promises['kept'] . ' of ' . $all) . ' updates came by the time we promised.',
        };
    }

    /** The promises of every notice on the page together. @return array{kept: int, late: int} */
    public static function kept(array $view): array
    {
        $all = array_filter(array_column([...$view['open'], ...$view['past']], 'promises'));

        return ['kept' => array_sum(array_column($all, 'kept')), 'late' => array_sum(array_column($all, 'late'))];
    }

    /** @param list<string> $keys @return list<string> */
    public static function names(array $view, array $keys): array
    {
        return array_values(array_column(array_filter(self::services($view), static fn (array $s): bool => in_array($s['key'], $keys, true)), 'name'));
    }

    /** @param list<string> $names */
    public static function list(array $names): string
    {
        $more = count($names) - 2;

        return match (true) {
            $names === [] => 'Something',
            $more === -1 => $names[0],
            $more === 0 => $names[0] . ' and ' . $names[1],
            $more === 1 => $names[0] . ', ' . $names[1] . ' and ' . $names[2],
            default => $names[0] . ', ' . $names[1] . ' and ' . $more . ' more',
        };
    }

    /** Changes when a page says something new, and not because a minute went by. @param array $about a view or one of its notices */
    public static function print(array $about): string
    {
        return substr(hash('sha256', (string) json_encode(isset($about['groups']) ? [self::sentence($about), $about['checks']['stalled'], array_column(self::services($about), 'state', 'key'), $about['open'], $about['upcoming']] : $about)), 0, 12);
    }

    public static function stage(?string $stage): string
    {
        return ['looking' => 'Looking for the cause', 'fixing' => 'Fixing it', 'watching' => 'Watching it', 'over' => 'Over', 'announced' => 'Planned', 'under_way' => 'Under way'][$stage] ?? 'Not looked at yet';
    }

    public static function span(int $seconds): string
    {
        $say = static fn (int $n, string $what): string => $n . ' ' . $what . ($n === 1 ? '' : 's');
        $minutes = intdiv(max(0, $seconds), 60);
        [$days, $hours, $rest] = [intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60];

        return match (true) {
            $minutes === 0 => 'less than a minute',
            $days >= 2 => $say($days, 'day'),
            $days === 1 => '1 day' . ($hours > 0 ? ' ' . $say($hours, 'hour') : ''),
            $hours > 0 => $say($hours, 'hour') . ($rest > 0 ? ' ' . $say($rest, 'minute') : ''),
            default => $say($minutes, 'minute'),
        };
    }

    /** @return list<array> */
    private static function services(array $view): array
    {
        return array_merge([], ...array_column($view['groups'], 'services'));
    }

    private static function full(string $title): string
    {
        return preg_match('/[.!?…]\z/u', $title) === 1 ? $title : $title . '.';
    }
}
