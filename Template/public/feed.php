<?php
// Atom. One entry for each update, so a reader hears of every one. An outage nobody wrote about has one entry of its own.
use Kanboard\Plugin\Lookout\Model\PublicWords;

$x = static fn (mixed $text): string => htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$entries = [];
foreach ([...$v['open'], ...$v['upcoming'], ...$v['past']] as $n) {
    $names = PublicWords::names($v, $n['services']);
    $when = $n['kind'] === 'planned' ? 'Planned: ' . gmdate('j M Y, H:i', strtotime($n['started_at'])) . ' to ' . gmdate('j M Y, H:i', strtotime($n['ended_at'])) . ' UTC. ' : '';
    if ($n['key'] === null) {
        $entries[] = ['id' => 'fact ' . implode(' ', $n['services']) . $n['started_at'], 'at' => $n['ended_at'] ?? $n['started_at'], 'title' => PublicWords::list($names) . ($n['ended_at'] === null ? ' stopped working' : ' works again'), 'link' => $address . ($n['ended_at'] === null ? '' : '/history'),
            'text' => $n['ended_at'] === null ? 'Our checks saw it. Nobody has written about it yet.' : 'It did not work for ' . PublicWords::span(strtotime($n['ended_at']) - strtotime($n['started_at'])) . '.'];
    }
    foreach (array_filter($n['updates'], static fn (array $u): bool => $u['text'] !== '') as $u) {
        $entries[] = ['id' => $n['key'] . $u['at'], 'at' => $u['at'], 'title' => $n['title'], 'link' => $address . '/n/' . $n['key'], 'text' => PublicWords::stage($u['stage']) . '. ' . $when . $u['text']];
    }
}
usort($entries, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
$entries = array_slice($entries, 0, 50);
echo '<?xml version="1.0" encoding="utf-8"?>', "\n";
?>
<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="en">
<title><?= $x($v['page']['title']) ?></title>
<id>urn:lookout:<?= hash('sha256', 'feed ' . $v['page']['title'] . $base) ?></id>
<link rel="alternate" type="text/html" href="<?= $x($address) ?>/"/>
<link rel="self" type="application/atom+xml" href="<?= $x($address) ?>/feed.atom"/>
<updated><?= $x($entries[0]['at'] ?? $v['now']) ?></updated>
<author><name><?= $x($v['page']['title']) ?></name></author>
<?php foreach ($entries as $entry): ?><entry><title><?= $x($entry['title']) ?></title><id>urn:lookout:<?= hash('sha256', $entry['id']) ?></id><updated><?= $x($entry['at']) ?></updated><link href="<?= $x($entry['link']) ?>"/><content type="text"><?= $x($entry['text']) ?></content></entry>
<?php endforeach ?></feed>
