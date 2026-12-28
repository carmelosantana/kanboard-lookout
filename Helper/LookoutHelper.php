<?php

namespace Kanboard\Plugin\Lookout\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Model\Words;

/** The small pieces the templates share. Every argument is plain text, escaped here once. */
final class LookoutHelper extends Base
{
    private const ICONS = [
        'pulse' => 'M1 12h5l4-10 5 20 3-10h5', 'next' => 'M9 6l6 6-6 6', 'arrow' => 'M4 12h16m-6-6 6 6-6 6',
        'person' => 'M4 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 4 1.5M15 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0M16 19l2 2 4-5',
        'globe' => 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M2 12h20M12 2q-9 10 0 20 9-10 0-20', 'search' => 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0M15 15l6 6',
        'down' => 'M12 4v16m-6-6 6 6 6-6', 'up' => 'M5 12l5 5L20 6', 'again' => 'M20 12a8 8 0 1 1-2.5-5.8M20 3v5h-5', 'paused' => 'M8 5v14M16 5v14',
        'unchecked' => 'M6 8a6 6 0 1 1 9 5q-3 1-3 3m0 4v.2', 'new' => 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M12 6v6l4 2', 'maintenance' => 'M14 6a5 5 0 0 0-6 6L3 17l4 4 5-5a5 5 0 0 0 6-6l-3 3-4-4Z',
    ];

    public function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function icon(string $name, int $size = 16): string
    {
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . self::ICONS[$name] . '"/></svg>';
    }

    public function state(string $status): string
    {
        $names = ['up' => t('Up'), 'down' => t('Down'), 'again' => t('Checking again'), 'unchecked' => t('Not checked'), 'new' => t('New'), 'paused' => t('Paused'), 'maintenance' => t('Maintenance')];

        return '<span class="lk-state ' . $status . '">' . $this->icon($status, 13) . $names[$status] . '</span>';
    }

    /** @return array<string, string> in the words of the team */
    public function stages(string $kind): array
    {
        return $kind === 'planned' ? ['announced' => e('Announced'), 'under_way' => e('Under way'), 'over' => e('Over')] : ['looking' => e('Looking for the cause'), 'fixing' => e('Fixing it'), 'watching' => e('Watching it'), 'over' => e('Over')];
    }

    /** The same for a login. */
    public function called(string $login): string
    {
        $user = $this->userCacheDecorator->getByUsername($login);

        return $this->e(empty($user['name']) ? $login : $user['name']);
    }

    /** Whether visitors read it, as a word and a colour. */
    public function shown(bool $shown): string
    {
        return '<span class="lk-state ' . ($shown ? 'up' : 'new') . '">' . $this->icon($shown ? 'globe' : 'person', 13) . ($shown ? t('On the page') : t('Only your team')) . '</span>';
    }

    /** @param list<array{at: int, kind: string, ms: ?int, height: int}> $beats */
    public function strip(array $beats): string
    {
        $names = $this->beatNames();
        $counts = array_count_values(array_column($beats, 'kind'));
        $said = implode(', ', array_map(static fn (string $kind, int $n): string => $names[$kind] . ' ' . $n, array_keys($counts), $counts));
        $bars = '';
        foreach ($beats as $b) {
            $bars .= '<i class="' . $b['kind'] . '"' . ($b['height'] > 0 ? ' style="--h:' . $b['height'] . '%"' : '') . ' title="' . $this->e($this->helper->dt->datetime($b['at']) . ' · ' . $names[$b['kind']] . ($b['ms'] === null ? '' : ' · ' . $this->speed($b['ms']))) . '"></i>';
        }

        return '<span class="lk-strip" role="img" aria-label="' . $this->e($said) . '">' . $bars . '</span>';
    }

    /** @return array<string, string> */
    public function beatNames(): array
    {
        return ['up' => e('Worked'), 'down' => e('Failed'), 'held' => e('Maintenance'), 'none' => e('Not checked')];
    }

    public function speed(int|string|null $ms): string
    {
        return $ms === null ? '–' : ((int) $ms < 1000 ? $ms . ' ms' : number_format($ms / 1000, 2) . ' s');
    }

    public function span(int $seconds): string
    {
        return Words::span($seconds);
    }

    public function every(int $seconds): string
    {
        return match (true) {
            $seconds === 60 => e('Every minute'),
            $seconds === 3600 => e('Every hour'),
            $seconds === 86400 => e('Every day'),
            default => e('Every %s', Words::span($seconds)),
        };
    }

    public function name(int $user): string
    {
        $row = $user === 0 ? null : $this->userModel->getById($user);

        return $row ? ($row['name'] ?: $row['username']) : e('Someone');
    }

    /** The hidden field of every form here. It can be sent more than once, because a page adds several sites. */
    public function token(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . $this->token->getReusableCSRFToken() . '">';
    }

    /** @param array<string, scalar|null> $params */
    public function to(string $controller, string $action, int $project, array $params = []): string
    {
        return $this->helper->url->href('Lookout' . $controller, $action, ['plugin' => 'Lookout', 'project_id' => $project] + $params);
    }

    /** A form that is only a button. @param array<string, scalar> $fields */
    public function button(string $label, string $controller, string $action, int $project, array $fields, string $class = 'kd-btn', string $data = ''): string
    {
        $hidden = '';
        foreach ($fields as $name => $value) {
            $hidden .= '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">';
        }

        return '<form method="post" class="lk-one" action="' . $this->to($controller, $action, $project) . '"' . $data . '>' . $this->token() . $hidden . '<button class="' . $class . '">' . $label . '</button></form>';
    }
}
