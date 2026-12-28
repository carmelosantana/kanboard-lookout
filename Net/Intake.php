<?php

namespace Kanboard\Plugin\Lookout\Net;

use Kanboard\Core\Base;
use Kanboard\Plugin\Packet\Model\FormDefinition;
use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Model\SubmissionService;

/** Packet's part of a report: its form, its limits and its way to make a card. All that Lookout knows of Packet is here. */
class Intake extends Base
{
    /** The report's fields as Packet writes them down. They come out in the card in this order. */
    private const FIELDS = "service|What it is about|text|required\nwhat|What happened|textarea|required\nemail|Email|email|optional";

    /** @return ?string why reports can't be taken here */
    public function refusal(): ?string
    {
        return match (true) {
            !isset($this->container['pluginLoader'], $this->container['pluginLoader']->getPlugins()['Packet']) || !method_exists(SubmissionService::class, 'taskId') => e('Reports need the Packet plugin, version 1.5.0 or newer.'),
            $this->origin() === null => e('Reports need Kanboard\'s application URL to begin with https.'),
            default => null,
        };
    }

    /** A form that takes reports into this place on the board. @param array{swimlane_id?: int} $place @return string its id */
    public function open(int $project, string $name, array $place, string $known): string
    {
        $store = new FormStore($this->container);
        $input = [
            'project_id' => $project, 'name' => mb_strcut('Reports from ' . preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', '', $name), 0, 100), 'origin' => (string) $this->origin(), 'fields' => self::FIELDS,
            'swimlane_id' => $place['swimlane_id'] ?? $this->swimlaneModel->getFirstActiveSwimlaneId($project), 'column_id' => $this->columnModel->getFirstColumnId($project),
        ];
        if ($known !== '' && $store->find($known) !== null) {
            $store->disable($known);
            $store->updateDraft($known, $input);
        } else {
            $known = $store->create($input, false);
        }
        $store->enable($known);

        return $known;
    }

    public function close(string $form): void
    {
        if (class_exists(FormStore::class)) {
            (new FormStore($this->container))->disable($form);
        }
    }

    /** @param array<string, string> $fields @return array{status: int, task: int} */
    public function hand(string $form, array $fields, string $ip): array
    {
        if ($this->refusal() !== null) {
            return ['status' => 503, 'task' => 0];
        }
        $service = new SubmissionService($this->container);
        $answer = $service->handle($form, (string) $this->origin(), 'application/x-www-form-urlencoded', $ip, static fn (): string => http_build_query(array_filter($fields, static fn (string $f): bool => $f !== '')));

        return ['status' => $answer['status'], 'task' => $service->taskId()];
    }

    /** Packet wants the origin of the website a form is on. Ours is handed in by this server, so it is Kanboard's own. Packet decides which are good. */
    private function origin(): ?string
    {
        $url = (string) $this->configModel->get('application_url', '');

        return preg_match('~\A(https?://[^/?#]+)~i', $url, $origin) === 1 ? FormDefinition::origin((string) preg_replace('~//localhost(?=:|\z)~i', '//127.0.0.1', $origin[1])) : null;
    }
}
