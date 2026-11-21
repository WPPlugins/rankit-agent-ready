<?php

declare(strict_types=1);

namespace RankitAgentReady\Vendor\League\HTMLToMarkdown;

if (!defined('ABSPATH')) exit; // Direct access protection

interface PreConverterInterface
{
    public function preConvert(ElementInterface $element): void;
}
