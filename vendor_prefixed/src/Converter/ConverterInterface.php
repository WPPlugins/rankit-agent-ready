<?php

declare(strict_types=1);

namespace RankitAgentReady\Vendor\League\HTMLToMarkdown\Converter;

if (!defined('ABSPATH')) exit; // Direct access protection

use RankitAgentReady\Vendor\League\HTMLToMarkdown\ElementInterface;

interface ConverterInterface
{
    public function convert(ElementInterface $element): string;

    /**
     * @return string[]
     */
    public function getSupportedTags(): array;
}
