<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;

/** Asks a controller the way the router would, and keeps what it answered. */
abstract class PagesTestCase extends LookoutTestCase
{
    /** @var array{0: string, 1: mixed, 2?: int} html, json, text, csv or redirect */
    protected array $answer = ['none', null];
    protected int $project = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['configModel']->save(['application_url' => 'https://kb.example/']);
        $response = $this->createMock(Response::class);
        foreach (['html', 'json', 'text', 'csv', 'redirect'] as $kind) {
            $response->method($kind)->willReturnCallback(function (mixed $data, mixed $more = null) use ($kind): void {
                $this->answer = [$kind, $data, $more];
            });
        }
        $this->container['response'] = $response;
        // Harbor draws the figures. Here it is enough that they get what it documents.
        $this->container['helper']->register('dash', DashStub::class);
        $this->project = $this->project();
        $this->member($this->project, $this->login('ana'), \Kanboard\Core\Security\Role::PROJECT_MANAGER);
    }

    protected function get(string $controller, string $action, array $query = [], bool $ajax = false): string
    {
        return $this->ask('GET', $controller, $action, $query, [], $ajax);
    }

    protected function post(string $controller, string $action, array $fields = [], bool $ajax = false, ?string $token = null, array $query = []): string
    {
        return $this->ask('POST', $controller, $action, $query, $fields + ['csrf_token' => $token ?? $this->container['token']->getReusableCSRFToken()], $ajax);
    }

    protected function ask(string $method, string $controller, string $action, array $query, array $post, bool $ajax): string
    {
        $this->answer = ['none', null];
        $this->container['memoryCache']->flush(); // lives for one request
        $text = static fn (array $values): array => array_map(static fn (mixed $v): mixed => is_int($v) ? (string) $v : $v, $values); // as a browser sends it
        $server = ['REQUEST_METHOD' => $method, 'PHP_SELF' => '/index.php', 'QUERY_STRING' => ''] + ($ajax ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        $this->container['request'] = new Request($this->container, $server, $text($query) + ['project_id' => (string) $this->project, 'controller' => $controller, 'action' => $action, 'plugin' => 'Lookout'], $text($post));
        $class = 'Kanboard\\Plugin\\Lookout\\Controller\\' . $controller;
        (new $class($this->container))->$action();
        $this->container['memoryCache']->flush();

        return is_string($this->answer[1]) ? $this->answer[1] : (string) json_encode($this->answer[1], JSON_UNESCAPED_SLASHES);
    }

    /** What the next page would say. */
    protected function flash(): string
    {
        return html_entity_decode($this->container['flash']->getMessage('success') . $this->container['flash']->getMessage('failure'), ENT_QUOTES);
    }
}
