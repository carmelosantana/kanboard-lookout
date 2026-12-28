<?php

namespace Kanboard\Plugin\Lookout\Test;

use Kanboard\Core\Base;

/** Porch as its README describes it, without its tables. */
final class PorchStub
{
    public array $pages = [];
    public array $forgotten = [];
    public string $agents = 'all';
    /** What somebody else does in the moment before the page is ours. */
    public ?\Closure $held = null;

    /** Porch locks the page until the end of the transaction. */
    public function hold(int $id): ?array
    {
        if ($this->held !== null) {
            ($this->held)();
        }

        return $this->find($id);
    }

    public function add(int $project, int $id, string $kind = 'uptime'): void
    {
        $this->pages[$id] = ['id' => $id, 'project_id' => $project, 'kind' => $kind, 'slug' => 'sunroom', 'title' => 'Sunroom', 'intro' => 'Houseplants and shelves.', 'home' => 'https://sunroom.example/', 'accent' => '', 'published_at' => null, 'stopped_at' => null, 'counts' => 1, 'indexed' => 1];
    }

    public function find(int $id): ?array
    {
        return $this->pages[$id] ?? null;
    }

    public function ofProject(int $project, ?string $kind = null): array
    {
        return array_values(array_filter($this->pages, static fn (array $p): bool => $p['project_id'] === $project && ($kind === null || $p['kind'] === $kind)));
    }

    public function forget(int $id): void
    {
        $this->forgotten[] = $id;
    }

    public function address(array $page): string
    {
        return 'https://kb.example/porch/' . $page['slug'];
    }

    public function agents(): string
    {
        return $this->agents;
    }
}

/** Packet's part: a form that is on or off, and a task for what is handed in. */
final class IntakeStub extends Base
{
    public ?string $refusal = null;
    public string $state = '';
    public int $status = 202;
    public int $handed = 0;
    private array $place = [];

    public function refusal(): ?string
    {
        return $this->refusal;
    }

    public function open(int $project, string $name, array $place, string $known): string
    {
        $this->state = 'on';
        $this->place = ['project_id' => $project] + $place;

        return $known !== '' ? $known : str_repeat('a', 32);
    }

    public function close(string $form): void
    {
        $this->state = 'off';
    }

    public function hand(string $form, array $fields, string $ip): array
    {
        if ($this->status !== 202) {
            return ['status' => $this->status, 'task' => 0];
        }
        ++$this->handed;

        return ['status' => 202, 'task' => (int) $this->taskCreationModel->create($this->place + ['title' => 'Form', 'description' => implode("\n", $fields)])];
    }
}
