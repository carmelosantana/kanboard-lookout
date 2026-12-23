<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Base;

/** Stands in for Harbor's `$this->dash`, with its arguments and its escaping. */
final class DashStub extends Base
{
    /** @var list<array> */
    public static array $charts = [];

    public function kpi(string $label, string $value, string $note = '', string $url = '', bool $current = false): string
    {
        return '<div class="kd-kpi">' . htmlspecialchars("$label=$value") . '</div>';
    }

    public function chart(array $chart): string
    {
        self::$charts[] = $chart;
        foreach (array_filter($chart['values'], is_numeric(...)) as $value) {
            $chart['format']($value);
            $chart['axis']($value);
        }

        return '<figure>' . htmlspecialchars($chart['name']) . '</figure>';
    }
}
