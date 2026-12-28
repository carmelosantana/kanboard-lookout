<?php

namespace Kanboard\Plugin\Lookout\Net;

use Kanboard\Core\Base;
use Kanboard\Plugin\Lookout\Model\PublicWords;

/** Answers for a public page. Porch asks, without a session or a user, and keeps what may be kept. */
final class PublicPage extends Base
{
    /** Seconds an answer may be kept. A change drops it at once. */
    private const KEEP = 30;
    private const STYLES = ['plugins/Porch/Assets/css/public.css', 'plugins/Lookout/Assets/css/public.css'];

    /** @return ?array null: there is nothing at this path */
    public function answer(array $page, array $request): ?array
    {
        $path = $request['path'];
        if ($request['method'] === 'POST') {
            return $path === '/report' ? $this->report($page, $request) : null;
        }
        [$first, $second] = explode('/', substr($path, 1), 2) + ['', ''];

        return match (true) {
            $path === '/' => $this->html($page, $request, 'home', []),
            $path === '/history' => $this->html($page, $request, 'history', [], 'What happened'),
            $path === '/follow' => $this->html($page, $request, 'follow', [], 'Follow'),
            $path === '/report' => $this->form($page, $request, []),
            $first === 'n' => $this->notice($page, $request, $second),
            $first === 'r' => $this->receipt($page, $request, $second),
            $path === '/feed.atom' => ['type' => 'application/atom+xml; charset=utf-8', 'body' => $this->render('feed', $page, $request), 'cache' => self::KEEP],
            $path === '/status.json' => $this->json($page),
            $path === '/badge' => ['type' => 'image/svg+xml', 'body' => $this->render('badge', $page, $request), 'cache' => self::KEEP],
            $path === '/copy' => $this->copy($page, $request),
            default => null,
        };
    }

    /** @param ?array $view the small one, for pages that are not kept or about one thing */
    private function html(array $page, array $request, string $template, array $more, string $title = '', array $answer = [], ?array $view = null): array
    {
        $about = $view === null ? PublicWords::sentence($view = $this->lookoutPublic->view($page)) : '';

        return $answer + [
            'page' => [
                'title' => $title === '' ? $page['title'] : $title . ' · ' . $page['title'], 'about' => $about, 'css' => [self::STYLES[1]], 'js' => ['plugins/Lookout/Assets/js/public.js'],
                'feed' => '/feed.atom', 'foot' => 'Watched by Lookout', 'count' => $request['path'], 'body' => $this->render($template, $page, $request, $more, $view),
            ],
            'cache' => self::KEEP,
        ];
    }

    private function notice(array $page, array $request, string $key): ?array
    {
        $notice = $this->lookoutPublic->notice($page, $key);

        return $notice === null ? null : $this->html($page, $request, 'notice', ['notice' => $notice], $notice['title'], [], $this->lookoutPublic->small($page));
    }

    /** The form holds a word that is used once, so sending it twice is one report. */
    private function form(array $page, array $request, array $sent, array $wrong = [], int $status = 200): ?array
    {
        if (!$this->lookoutShown->settings((int) $page['id'])['reports']) {
            return null;
        }
        $about = $request['query']['about'] ?? '';

        return $this->html($page, $request, 'report', ['sent' => $sent + ['service' => $about, 'what' => '', 'email' => '', 'once' => self::secret()], 'wrong' => $wrong, 'status' => $status], 'Report a problem', ['status' => $status, 'private' => true], $this->lookoutPublic->small($page, true));
    }

    private function report(array $page, array $request): ?array
    {
        if (!$this->lookoutShown->settings((int) $page['id'])['reports']) {
            return null;
        }
        parse_str(($request['body'])(), $sent);
        $sent = array_map(static fn (string $v): string => mb_scrub($v), array_filter(array_intersect_key($sent, ['service' => 1, 'what' => 1, 'email' => 1, 'once' => 1]), is_string(...)));
        if (preg_match('/\A[A-Za-z0-9_-]{22}\z/', $sent['once'] ?? '') !== 1) {
            $sent['once'] = self::secret();
        }
        $result = $this->lookoutReports->send($page, $sent, $request['ip']);
        if ($result['status'] === 303) {
            return ['status' => 303, 'headers' => ['Location' => $request['base'] . '/r/' . $sent['once']], 'type' => 'text/plain; charset=utf-8', 'body' => '', 'private' => true];
        }

        return $this->form($page, $request, $sent, $result['fields'] ?? [], $result['status']);
    }

    private function receipt(array $page, array $request, string $secret): ?array
    {
        $receipt = preg_match('/\A[A-Za-z0-9_-]{22}\z/', $secret) === 1 ? $this->lookoutReports->receipt($page, $secret) : null;
        if ($receipt === null) {
            return null;
        }
        $answer = $this->html($page, $request, 'receipt', ['receipt' => $receipt, 'link' => rtrim($request['address'], '/') . '/r/' . $secret], 'Your report', ['private' => true], $this->lookoutPublic->small($page));
        $answer['page']['count'] = null; // the address is a secret

        return $answer;
    }

    /** For other programs. Any website may read it. */
    private function json(array $page): array
    {
        $view = $this->lookoutPublic->view($page);
        $services = [];
        foreach ($view['groups'] as $group) {
            foreach ($group['services'] as $service) {
                $services[] = array_diff_key($service, ['days' => 1, 'speed' => 1]) + ['group' => $group['name']];
            }
        }

        return [
            'type' => 'application/json; charset=utf-8', 'headers' => ['Access-Control-Allow-Origin' => '*'], 'cache' => self::KEEP,
            'body' => json_encode(['page' => ['title' => $view['page']['title'], 'address' => $view['page']['address']], 'made_at' => $view['now'], 'state' => PublicWords::state($view), 'sentence' => PublicWords::sentence($view), 'checks' => $view['checks'], 'services' => $services,
                'open' => $view['open'], 'upcoming' => $view['upcoming'], 'past' => array_slice($view['past'], 0, 20)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    /** The whole page in one file, for a host that stays up when this one does not. */
    private function copy(array $page, array $request): array
    {
        $css = implode("\n", array_map(static fn (string $path): string => (string) @file_get_contents(is_file(ROOT_DIR . '/' . $path) ? ROOT_DIR . '/' . $path : PLUGINS_DIR . '/' . substr($path, 8)), self::STYLES));
        if ($page['accent'] !== '') {
            $css .= ':root{--accent:' . $page['accent'] . '}';
        }

        return ['type' => 'text/html; charset=utf-8', 'body' => $this->render('copy', $page, $request, ['css' => $css]), 'styles' => [$css], 'cache' => self::KEEP];
    }

    private function render(string $template, array $page, array $request, array $more = [], ?array $view = null): string
    {
        return $this->template->render('Lookout:public/' . $template, $more + ['v' => $view ?? $this->lookoutPublic->view($page), 'base' => $request['base'], 'address' => rtrim($request['address'], '/'), 'copy' => $template === 'copy']);
    }

    private static function secret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }
}
