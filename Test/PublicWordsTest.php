<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Plugin\Lookout\Model\PublicWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The one sentence a visitor came for. It may never say more than anyone knows. */
final class PublicWordsTest extends TestCase
{
    private static function view(array $states = ['Shop' => 'up', 'Checkout' => 'up'], array $open = [], bool $stalled = false): array
    {
        $services = [];
        foreach ($states as $name => $state) {
            $services[] = ['key' => strtolower($name), 'name' => $name, 'state' => $state];
        }

        return ['checks' => ['stalled' => $stalled, 'last_at' => null], 'groups' => [['name' => '', 'services' => $services]], 'open' => $open];
    }

    private static function notice(array $over = []): array
    {
        return $over + ['key' => 'k', 'kind' => 'outage', 'title' => 'Checkout fails for some people', 'stage' => 'fixing', 'services' => ['checkout'], 'overdue' => false];
    }

    public static function sentences(): array
    {
        $bare = ['key' => null, 'title' => null, 'stage' => null];

        return [
            'good' => [self::view(), 'ok', 'Everything works.'],
            'one service' => [self::view(['Shop' => 'up']), 'ok', 'Shop works.'],
            'written' => [self::view(['Shop' => 'up', 'Checkout' => 'down'], [self::notice()]), 'trouble', 'Checkout fails for some people.'],
            'a title that is a sentence' => [self::view(open: [self::notice(['title' => 'Is it slow? Yes.'])]), 'trouble', 'Is it slow? Yes.'],
            'nobody wrote' => [self::view(['Shop' => 'up', 'Checkout' => 'down'], [self::notice($bare)]), 'trouble', 'Checkout does not work.'],
            'two, nobody wrote' => [self::view(['Shop' => 'down', 'Checkout' => 'down'], [self::notice($bare)]), 'trouble', 'Shop and Checkout do not work.'],
            'five down' => [self::view(['A' => 'down', 'B' => 'down', 'C' => 'down', 'D' => 'down', 'E' => 'up'], [self::notice($bare)]), 'trouble', 'A, B and 2 more do not work.'],
            'down again before the page knows a notice' => [self::view(['Shop' => 'down']), 'trouble', 'Shop does not work.'],
            'three down' => [self::view(['A' => 'down', 'B' => 'down', 'C' => 'down'], [self::notice($bare)]), 'trouble', 'A, B and C do not work.'],
            'reported while checks pass' => [self::view(open: [self::notice(['title' => 'Emails arrive late', 'services' => []])]), 'trouble', 'Emails arrive late.'],
            'two notices' => [self::view(open: [self::notice(), self::notice(['key' => 'l', 'title' => 'Emails arrive late'])]), 'trouble', 'Checkout fails for some people, and 1 more problem.'],
            'planned' => [self::view(['Shop' => 'planned', 'Checkout' => 'up'], [self::notice(['kind' => 'planned', 'title' => 'Moving the shop', 'stage' => 'under_way'])]), 'planned', 'Planned work: Moving the shop.'],
            'trouble beats planned' => [self::view(['Shop' => 'planned', 'Checkout' => 'down'], [self::notice(['kind' => 'planned', 'title' => 'Moving', 'stage' => 'under_way'])]), 'trouble', 'Checkout does not work.'],
            'stalled' => [self::view(['Shop' => 'unknown', 'Checkout' => 'unknown'], stalled: true), 'unknown', 'We can\'t tell right now.'],
            'stalled, but a person wrote' => [self::view(['Shop' => 'unknown'], [self::notice()], true), 'trouble', 'Checkout fails for some people.'],
            'new' => [self::view(['Shop' => 'new', 'Checkout' => 'new']), 'unknown', 'We just started watching.'],
            'some not checked' => [self::view(['Shop' => 'up', 'Checkout' => 'unknown']), 'ok', 'What we check works.'],
            'nothing checked' => [self::view(['Shop' => 'unknown', 'Checkout' => 'new']), 'unknown', 'We can\'t tell right now.'],
        ];
    }

    #[DataProvider('sentences')]
    public function testTheVerdict(array $view, string $state, string $sentence): void
    {
        $this->assertSame([$state, $sentence], [PublicWords::state($view), PublicWords::sentence($view)]);
    }

    public function testSpansAreWhatAPersonWouldSay(): void
    {
        $said = array_map(PublicWords::span(...), [0, 59, 60, 119, 3540, 3600, 5400, 7200, 86399, 86400, 90000, 3 * 86400 + 7200]);
        $this->assertSame(['less than a minute', 'less than a minute', '1 minute', '1 minute', '59 minutes', '1 hour', '1 hour 30 minutes', '2 hours', '23 hours 59 minutes', '1 day', '1 day 1 hour', '3 days'], $said);
    }

    public function testAnOldTabCountsNothingBackwards(): void
    {
        $this->assertSame('less than a minute', PublicWords::span(-50));
    }

    public function testTheVerdictAndTheStoryAreAboutTheSameNotice(): void
    {
        $bare = self::notice(['key' => null, 'title' => null, 'stage' => null]);
        $work = self::notice(['key' => 'w', 'kind' => 'planned', 'title' => 'Moving']);
        $written = self::notice(['key' => 'a']);
        $lead = static fn (array ...$open): ?string => PublicWords::lead(self::view(open: $open))['key'] ?? null;
        $this->assertSame(['a', 'a', null, 'w', null], [$lead($work, $bare, $written), $lead($written, $bare), $lead($work, $bare), $lead($work), $lead()]);
        $mild = self::notice(['key' => 'm', 'title' => 'Emails arrive late', 'services' => ['shop']]);
        $this->assertSame(['m', 'a'], [$lead($mild, $written), PublicWords::lead(self::view(['Shop' => 'up', 'Checkout' => 'down'], [$mild, $written]))['key']], 'what the checks still see failing goes before what is newer');
        $this->assertSame(['w', null], array_column(PublicWords::others(self::view(open: [$work, $bare, $written])), 'key'), 'nothing that is open is left out');
    }

    public static function days(): array
    {
        $day = static fn (int $down = 0, int $unknown = 0, int $planned = 0, int $up = 86400): array => ['day' => '2027-01-04', 'known' => true, 'down_s' => $down, 'planned_s' => $planned, 'up_s' => $up, 'unknown_s' => $unknown];

        return [
            'before we watched' => [['day' => '2027-01-04', 'known' => false], 'empty', '4 Jan: not watched yet'],
            'good' => [$day(), 'up', '4 Jan: no problems'],
            'a check a little late is not a gap' => [$day(unknown: 899), 'up', '4 Jan: no problems'],
            'a gap' => [$day(unknown: 1200), 'unknown', '4 Jan: not checked for 20 minutes'],
            'down' => [$day(down: 30), 'down', '4 Jan: down for less than a minute'],
            'down and a gap' => [$day(down: 3600, unknown: 7200), 'mixed', '4 Jan: down for 1 hour, not checked for 2 hours'],
            'planned' => [$day(planned: 3600), 'planned', '4 Jan: planned work for 1 hour'],
            'nothing at all' => [$day(up: 0), 'unknown', '4 Jan: not checked'],
        ];
    }

    #[DataProvider('days')]
    public function testADayIsNeverBetterThanWhatWeKnow(array $day, string $kind, string $text): void
    {
        $this->assertSame([$kind, $text], [PublicWords::day($day), PublicWords::dayText($day)]);
    }

    public function testCreditAndRecord(): void
    {
        $credit = static fn (?array $first): string => PublicWords::credit(['told_first' => $first]);
        $this->assertSame(['', 'You told us first, 1 minute before our checks were sure.', 'You told us first, 12 minutes before our checks were sure.', 'You told us. Our checks did not see it.'], [$credit(null), $credit(['minutes' => 1]), $credit(['minutes' => 12]), $credit(['minutes' => null])]);
        $record = static fn (int $kept, int $late): string => PublicWords::record(['kept' => $kept, 'late' => $late]);
        $this->assertSame(['The update came by the time we promised.', 'The update came later than we promised.', 'All 3 updates came by the time we promised.', '3 of 4 updates came by the time we promised.'], [$record(1, 0), $record(0, 1), $record(3, 0), $record(3, 1)]);
        $this->assertSame(['', ['kept' => 4, 'late' => 1]], [PublicWords::record(null), PublicWords::kept(['past' => [['promises' => ['kept' => 3, 'late' => 1]], ['promises' => null]], 'open' => [['promises' => ['kept' => 1, 'late' => 0]]]])]);
    }

    public function testWhatStillWorksIsOnlyWhatPassesAndNobodyDoubts(): void
    {
        $view = self::view(['Shop' => 'up', 'Checkout' => 'down', 'Email' => 'up', 'Photos' => 'unknown'], [self::notice(), self::notice(['key' => 'm', 'title' => 'Emails arrive late', 'services' => ['email']])]);
        $this->assertSame('Shop still works.', PublicWords::still($view));
        $view['checks']['stalled'] = true;
        $this->assertSame('', PublicWords::still($view));
        $this->assertSame('', PublicWords::still(self::view(open: [])), 'only said when something else does not');
        $this->assertSame('Shop and Checkout still work.', PublicWords::still(self::view(open: [self::notice(['services' => ['email']])])));
        $this->assertSame('', PublicWords::still(self::view(open: [self::notice(['services' => []])])), 'a notice about nothing we name may touch anything');
    }
}
