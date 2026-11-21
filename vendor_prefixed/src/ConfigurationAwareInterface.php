<?php

declare(strict_types=1);

namespace RankitAgentReady\Vendor\League\HTMLToMarkdown;

if (!defined('ABSPATH')) exit; // Direct access protection

interface ConfigurationAwareInterface
{
    public function setConfig(Configuration $config): void;
}
