<?php
// A small picture for somebody's own site. Words as well as a colour, and never green while nobody knows.
use Kanboard\Plugin\Lookout\Model\PublicWords;

$x = static fn (mixed $text): string => htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$state = PublicWords::state($v);
[$word, $color] = ['ok' => ['Works', '#1f6f4a'], 'trouble' => ['Trouble', '#b3261e'], 'planned' => ['Planned work', '#2a4fae'], 'unknown' => ['Not known', '#5c5f66']][$state];
$width = 24 + (int) ceil(6.7 * strlen($word)) + 12;
$mark = ['ok' => 'M8 12.5l3 3 5.5-7', 'trouble' => 'M8.5 8.5l7 7m0-7l-7 7', 'planned' => 'M12 7.5v5l3.2 2', 'unknown' => 'M8 12h8'][$state];
?>
<svg xmlns="http://www.w3.org/2000/svg" width="<?= $width ?>" height="24" viewBox="0 0 <?= $width ?> 24" role="img" aria-label="<?= $x($v['page']['title'] . ': ' . $word) ?>"><title><?= $x($v['page']['title'] . ': ' . PublicWords::sentence($v)) ?></title><rect width="<?= $width ?>" height="24" rx="6" fill="<?= $color ?>"/><path d="<?= $mark ?>" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><text x="24" y="16" fill="#fff" font-family="system-ui,-apple-system,'Segoe UI',Roboto,sans-serif" font-size="12" font-weight="600"><?= $x($word) ?></text></svg>
