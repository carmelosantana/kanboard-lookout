<?php

namespace Kanboard\Plugin\Lookout;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize(): void
    {
    }

    public function getPluginName(): string
    {
        return 'Lookout';
    }

    public function getPluginDescription(): string
    {
        return t('Watches your sites and jobs from your own Kanboard, and tells the project when one goes down.');
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion(): string
    {
        return '1.0.0';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-lookout';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
