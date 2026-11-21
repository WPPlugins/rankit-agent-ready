<?php

declare(strict_types=1);

namespace RankitAgentReady\Vendor\League\HTMLToMarkdown\Converter;

if (!defined('ABSPATH')) exit; // Direct access protection

use RankitAgentReady\Vendor\League\HTMLToMarkdown\Configuration;
use RankitAgentReady\Vendor\League\HTMLToMarkdown\ConfigurationAwareInterface;
use RankitAgentReady\Vendor\League\HTMLToMarkdown\ElementInterface;
use RankitAgentReady\Vendor\League\HTMLToMarkdown\RawHtml;

class DefaultConverter implements ConverterInterface, ConfigurationAwareInterface
{
    public const DEFAULT_CONVERTER = '_default';

    /** @var Configuration */
    protected $config;

    public function setConfig(Configuration $config): void
    {
        $this->config = $config;
    }

    public function convert(ElementInterface $element): string
    {
        // If strip_tags is false (the default), preserve tags that don't have Markdown equivalents,
        // such as <span> nodes on their own.
        if ($this->config->getOption('strip_tags', false)) {
            return $element->getValue();
        }

        $markdown = RawHtml::fromElement($element);

        // Tables are only handled here if TableConverter is not used
        if ($element->getTagName() === 'table') {
            $markdown .= "\n\n";
        }

        return $markdown;
    }

    /**
     * @return string[]
     */
    public function getSupportedTags(): array
    {
        return [self::DEFAULT_CONVERTER];
    }
}
