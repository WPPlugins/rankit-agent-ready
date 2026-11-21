<?php

declare(strict_types=1);

namespace RankitAgentReady\Vendor\League\HTMLToMarkdown\Converter;

if (!defined('ABSPATH')) exit; // Direct access protection

use RankitAgentReady\Vendor\League\HTMLToMarkdown\Configuration;
use RankitAgentReady\Vendor\League\HTMLToMarkdown\ConfigurationAwareInterface;
use RankitAgentReady\Vendor\League\HTMLToMarkdown\ElementInterface;
use RankitAgentReady\Vendor\League\HTMLToMarkdown\RawHtml;

class DivConverter implements ConverterInterface, ConfigurationAwareInterface
{
    /** @var Configuration */
    protected $config;

    public function setConfig(Configuration $config): void
    {
        $this->config = $config;
    }

    public function convert(ElementInterface $element): string
    {
        if ($this->config->getOption('strip_tags', false)) {
            return $element->getValue() . "\n\n";
        }

        return RawHtml::fromElement($element);
    }

    /**
     * @return string[]
     */
    public function getSupportedTags(): array
    {
        return ['div'];
    }
}
