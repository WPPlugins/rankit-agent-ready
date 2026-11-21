<?php
/**
 * Rankit Agent Ready — Abilities API integration (WordPress 6.9+).
 *
 * Expose plugin functionality to AI agents (Claude Desktop, ChatGPT, Cursor,
 * etc.) via the WordPress Abilities API and the MCP Adapter.
 *
 * Registers a category `rankit-agent-ready` and 6 abilities under that category :
 *
 *  Read-only abilities (safe, no confirmation prompt) :
 *   1. get-readiness-score       — Current 12-point readiness score
 *   2. get-crawler-stats         — AI crawler hits over N days
 *   3. get-top-articles          — Top articles by AI bot traffic
 *   4. get-content-signal-status — Current Content-Signal config
 *
 *  Write abilities (require explicit user consent in MCP clients) :
 *   5. set-bot-policy            — Block/allow a specific AI bot
 *   6. regenerate-markdown       — Regenerate Markdown for a specific post
 *
 * @package RankitAgentReady
 * @since 0.8.0
 */

namespace RankitAgentReady;

if (!defined('ABSPATH')) exit;

/**
 * Standard meta block for read-only abilities (get-*).
 *
 * @since 0.8.1
 * @return array Meta block with annotations + MCP discovery + REST exposure.
 */
function ability_meta_readonly(): array
{
    return [
        'annotations' => [
            'readonly'    => true,
            'idempotent'  => true,
            'destructive' => false,
        ],
        'mcp' => [
            'public' => true,
            'type'   => 'tool',
        ],
        'show_in_rest' => true,
    ];
}

/**
 * Standard meta block for write/action abilities (set-*, regenerate-*).
 *
 * @since 0.8.1
 * @return array Meta block for write abilities.
 */
function ability_meta_write(): array
{
    return [
        'annotations' => [
            'readonly'    => false,
            'idempotent'  => false,
            'destructive' => false,
        ],
        'mcp' => [
            'public' => true,
            'type'   => 'tool',
        ],
        'show_in_rest' => true,
    ];
}

/**
 * Register the `rankit-agent-ready` ability category.
 *
 * @since 0.8.0
 */
add_action('wp_abilities_api_categories_init', function () {
    if (!function_exists('wp_register_ability_category')) return;

    wp_register_ability_category('rankit-agent-ready', [
        'label'       => __('Rankit Agent Ready', 'rankit-agent-ready'),
        'description' => __('Abilities exposed by the Rankit Agent Ready plugin: AI crawler analytics, agent-readiness score, Content-Signal policy, etc.', 'rankit-agent-ready'),
    ]);
});

/**
 * Register all Rankit Agent Ready abilities.
 *
 * @since 0.8.0
 */
add_action('wp_abilities_api_init', function () {
    if (!function_exists('wp_register_ability')) return;

    /* === Ability 1 — Get Agent-Readiness Score (read-only) === */
    /* v0.9.3 : suppression des champs level/level_name. Notre échelle interne
       1-5 prêtait à confusion avec l'échelle Cloudflare officielle (Level 1-5
       sur isitagentready.com). Un agent IA pouvait croire qu'un score plugin
       de "Level 5 / Agent-Native" équivalait au Level 5 Cloudflare, alors qu'on
       mesure des choses différentes. On ne retourne plus que score/total/percent
       et le détail des checks. */
    wp_register_ability('rankit-agent-ready/get-readiness-score', [
        'label'       => __('Get Agent-Readiness Score', 'rankit-agent-ready'),
        'description' => __('Returns the current Agent Ready score (e.g. 9/10 with percentage) and a breakdown of which configuration checks passed or failed. This is the plugin\'s own scoring, NOT comparable to Cloudflare isitagentready.com official audit. Read-only, safe to call without confirmation.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'                 => 'object',
            'properties'           => [],
            'additionalProperties' => false,
            'default'              => [],
        ],
        'output_schema' => [
            'type'        => 'object',
            'description' => __('The current Agent Ready score and its details.', 'rankit-agent-ready'),
            'properties'  => [
                'score'          => ['type' => 'integer'],
                'total'          => ['type' => 'integer'],
                'percent'        => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                'critical_done'  => ['type' => 'integer'],
                'critical_total' => ['type' => 'integer'],
                'checks'         => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'id'       => ['type' => 'string'],
                            'label'    => ['type' => 'string'],
                            'done'     => ['type' => 'boolean'],
                            'critical' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
            'required' => ['score', 'total', 'percent', 'critical_done', 'critical_total', 'checks'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_get_readiness_score',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 2 — Get Crawler Stats (read-only) === */
    wp_register_ability('rankit-agent-ready/get-crawler-stats', [
        'label'       => __('Get AI Crawler Statistics', 'rankit-agent-ready'),
        'description' => __('Returns AI crawler statistics for the site over the last N days (default 30): total hits, hits broken down by bot (e.g. GPTBot, ClaudeBot, PerplexityBot), and Markdown coverage rate. Read-only, safe to call.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'days' => [
                    'type'        => 'integer',
                    'description' => __('Number of days to include in the analysis (1-90, default 30).', 'rankit-agent-ready'),
                    'minimum'     => 1,
                    'maximum'     => 90,
                    'default'     => 30,
                ],
            ],
            'additionalProperties' => false,
            'default'              => ['days' => 30],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'days_analyzed' => ['type' => 'integer'],
                'total_hits'    => ['type' => 'integer'],
                'by_bot'        => [
                    'type'                 => 'object',
                    'description'          => __('Hits broken down by bot name.', 'rankit-agent-ready'),
                    'additionalProperties' => ['type' => 'integer'],
                ],
                'coverage' => [
                    'type'       => 'object',
                    'properties' => [
                        'covered'         => ['type' => 'integer'],
                        'total_published' => ['type' => 'integer'],
                        'percent'         => ['type' => 'number'],
                    ],
                ],
            ],
            'required' => ['days_analyzed', 'total_hits', 'by_bot', 'coverage'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_get_crawler_stats',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 3 — Get Top Articles (read-only) === */
    wp_register_ability('rankit-agent-ready/get-top-articles', [
        'label'       => __('Get Top Articles by AI Traffic', 'rankit-agent-ready'),
        'description' => __('Returns the top N articles attracting the most AI crawler traffic over the last N days, with breakdown by bot per article. Useful to identify content that performs well with AI engines.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'days'  => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'default' => 30],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10],
            ],
            'additionalProperties' => false,
            'default'              => ['days' => 30, 'limit' => 10],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'days_analyzed' => ['type' => 'integer'],
                'top_articles'  => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'post_id'  => ['type' => 'integer'],
                            'title'    => ['type' => 'string'],
                            'url'      => ['type' => 'string'],
                            'hits'     => ['type' => 'integer'],
                            'by_bot'   => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                            'excluded' => [
                                'type'        => 'boolean',
                                'description' => __('True if this article is excluded from Markdown exposure (by category, tag, author, role or CPT setting). Hits to its .md URL return 404 or the configured fallback behavior.', 'rankit-agent-ready'),
                            ],
                        ],
                    ],
                ],
            ],
            'required' => ['days_analyzed', 'top_articles'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_get_top_articles',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 4 — Get Content-Signal Status (read-only) === */
    wp_register_ability('rankit-agent-ready/get-content-signal-status', [
        'label'       => __('Get Content-Signal Configuration', 'rankit-agent-ready'),
        'description' => __('Returns the current Content-Signal configuration (Cloudflare standard) emitted in the robots.txt block: search policy, ai_train policy, and ai_input toggle. Useful to verify the site\'s declared policy regarding AI training and RAG-style retrieval.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'                 => 'object',
            'properties'           => [],
            'additionalProperties' => false,
            'default'              => [],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'mode'          => ['type' => 'string'],
                'search'        => ['type' => 'string', 'enum' => ['yes', 'no']],
                'ai_train'      => ['type' => 'string', 'enum' => ['yes', 'no']],
                'ai_input'      => ['type' => 'string', 'enum' => ['yes', 'no']],
                'block_preview' => ['type' => 'string'],
            ],
            'required' => ['mode', 'search', 'ai_train', 'ai_input', 'block_preview'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_get_content_signal_status',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 5 — Set Bot Policy (write) === */
    wp_register_ability('rankit-agent-ready/set-bot-policy', [
        'label'       => __('Set AI Bot Policy', 'rankit-agent-ready'),
        'description' => __('Block or unblock a specific AI bot in the robots.txt block. Accepts a bot name (e.g. "GPTBot", "ClaudeBot") and an action ("block" or "unblock"). The change is persistent until explicitly reverted. WARNING: this is a write action, the user should confirm before invocation.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'bot' => [
                    'type'        => 'string',
                    'description' => __('Bot name to target (e.g. "GPTBot", "ClaudeBot", "PerplexityBot").', 'rankit-agent-ready'),
                    'minLength'   => 1,
                    'maxLength'   => 100,
                ],
                'action' => [
                    'type'        => 'string',
                    'enum'        => ['block', 'unblock'],
                    'description' => __('"block" to add the bot to the blocked list, "unblock" to remove it.', 'rankit-agent-ready'),
                ],
            ],
            'required'             => ['bot', 'action'],
            'additionalProperties' => false,
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'      => ['type' => 'boolean'],
                'message'      => ['type' => 'string'],
                'bot'          => ['type' => 'string'],
                'action'       => ['type' => 'string'],
                'blocked_bots' => [
                    'type'  => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => ['success', 'message', 'bot', 'action', 'blocked_bots'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_set_bot_policy',
        'meta'                => ability_meta_write(),
    ]);

    /* === Ability 6 — Regenerate Markdown (action) === */
    wp_register_ability('rankit-agent-ready/regenerate-markdown', [
        'label'       => __('Regenerate Markdown File', 'rankit-agent-ready'),
        'description' => __('Regenerates the static Markdown file for a specific post (by ID). Useful after content changes that did not trigger automatic regeneration. WARNING: this is a write action, the user should confirm before invocation.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_id' => [
                    'type'        => 'integer',
                    'description' => __('ID of the post or page to regenerate the Markdown file for.', 'rankit-agent-ready'),
                    'minimum'     => 1,
                ],
            ],
            'required'             => ['post_id'],
            'additionalProperties' => false,
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'    => ['type' => 'boolean'],
                'message'    => ['type' => 'string'],
                'post_id'    => ['type' => 'integer'],
                'post_title' => ['type' => ['string', 'null']],
            ],
            'required' => ['success', 'message', 'post_id', 'post_title'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_regenerate_markdown',
        'meta'                => ability_meta_write(),
    ]);

    /* === Ability 7 — Get Bot Policy (read-only) === */
    wp_register_ability('rankit-agent-ready/get-bot-policy', [
        'label'       => __('Get Robots Policy Overview', 'rankit-agent-ready'),
        'description' => __('Returns the complete robots policy applied on the site: list of all 32+ recognized bots grouped by category (training, RAG, search, hybrid), with their effective policy (allowed, blocked, or citation-only). Includes the global access policy mode and the actual robots.txt block being emitted. Useful to answer questions like "Which AI bots are blocked?" or "Can Googlebot access my content?".', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'                 => 'object',
            'properties'           => [],
            'additionalProperties' => false,
            'default'              => [],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'policy_mode' => [
                    'type'        => 'string',
                    'description' => __('Global access policy mode (maximum, citation_only, custom...).', 'rankit-agent-ready'),
                ],
                'total_bots_known' => [
                    'type'        => 'integer',
                    'description' => __('Total number of bots in the plugin\'s registry.', 'rankit-agent-ready'),
                ],
                'summary' => [
                    'type'       => 'object',
                    'description' => __('Summary counts by effective access status.', 'rankit-agent-ready'),
                    'properties' => [
                        'allowed_count'      => ['type' => 'integer'],
                        'citation_only_count' => ['type' => 'integer'],
                        'blocked_count'      => ['type' => 'integer'],
                    ],
                ],
                'by_category' => [
                    'type'       => 'object',
                    'description' => __('Bots grouped by category (training, rag, search, hybrid).', 'rankit-agent-ready'),
                    'additionalProperties' => [
                        'type'  => 'array',
                        'items' => [
                            'type'       => 'object',
                            'properties' => [
                                'name'        => ['type' => 'string'],
                                'vendor'      => ['type' => 'string'],
                                'description' => ['type' => 'string'],
                                'access'      => ['type' => 'string', 'enum' => ['allowed', 'citation_only', 'blocked']],
                                'blocked'     => ['type' => 'boolean'],
                            ],
                        ],
                    ],
                ],
                'robots_txt_preview' => [
                    'type'        => 'string',
                    'description' => __('Preview of the actual robots.txt block emitted by the plugin.', 'rankit-agent-ready'),
                ],
            ],
            'required' => ['policy_mode', 'total_bots_known', 'summary', 'by_category', 'robots_txt_preview'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_get_bot_policy',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 8 — Is Bot Allowed (read-only) === */
    wp_register_ability('rankit-agent-ready/is-bot-allowed', [
        'label'       => __('Check If a Bot Is Allowed', 'rankit-agent-ready'),
        'description' => __('Checks the access status of a specific bot by name. Useful to answer targeted questions like "Is GPTBot allowed?" or "Can Googlebot crawl my site?". Returns whether the bot is recognized, its category, and its effective access status (allowed, citation-only, or blocked).', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'bot' => [
                    'type'        => 'string',
                    'description' => __('Bot name to check (e.g. "GPTBot", "Googlebot", "ClaudeBot").', 'rankit-agent-ready'),
                    'minLength'   => 1,
                    'maxLength'   => 100,
                ],
            ],
            'required'             => ['bot'],
            'additionalProperties' => false,
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'bot'         => ['type' => 'string'],
                'recognized'  => ['type' => 'boolean', 'description' => __('Whether the bot is in the plugin\'s registry.', 'rankit-agent-ready')],
                'category'    => ['type' => ['string', 'null']],
                'vendor'      => ['type' => ['string', 'null']],
                'description' => ['type' => ['string', 'null']],
                'access'      => ['type' => 'string', 'enum' => ['allowed', 'citation_only', 'blocked', 'unknown']],
                'blocked'     => ['type' => 'boolean'],
                'content_signal' => [
                    'type'       => ['object', 'null'],
                    'properties' => [
                        'search'   => ['type' => 'string', 'enum' => ['yes', 'no']],
                        'ai_train' => ['type' => 'string', 'enum' => ['yes', 'no']],
                    ],
                ],
            ],
            'required' => ['bot', 'recognized', 'category', 'access', 'blocked'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_is_bot_allowed',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 9 — Get Summarize Widget Config (readonly) ===
       v0.9.126 : expose la configuration du widget « Summarize with AI »
       (introduit en 0.9.125) aux agents MCP. Permet à un agent IA d'auditer
       la configuration GEO du site : quelles LLM sont proposées aux lecteurs,
       quel placement, quelle langue, quel prompt utilisé.

       Cas d'usage typique : « Claude, comment est configuré mon widget de
       partage IA ? » → Claude appelle cette ability et restitue la config. */
    wp_register_ability('rankit-agent-ready/get-summarize-config', [
        'label'       => __('Get Summarize Widget Configuration', 'rankit-agent-ready'),
        'description' => __('Returns the current configuration of the "Summarize with AI" widget (Stripe-style sharing card at the end of articles). Useful to audit which LLMs are exposed to readers (ChatGPT, Claude, Perplexity, Google AI Mode, Gemini, Le Chat), where the widget is placed (after_content / shortcode_only / disabled), which post types it applies to, the language of the prompt, and the currently effective prompt template.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'                 => 'object',
            'properties'           => [],
            'additionalProperties' => false,
            'default'              => [],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'enabled'              => ['type' => 'boolean', 'description' => __('Master switch state. False = widget hidden everywhere.', 'rankit-agent-ready')],
                'placement'            => ['type' => 'string', 'enum' => ['after_content', 'shortcode_only', 'disabled']],
                'language_setting'     => ['type' => 'string', 'enum' => ['auto', 'fr', 'en'], 'description' => __('Configured language preference. "auto" means it follows the WordPress locale.', 'rankit-agent-ready')],
                'language_effective'   => ['type' => 'string', 'enum' => ['fr', 'en'], 'description' => __('Language that will effectively be used right now, after auto-detection if applicable.', 'rankit-agent-ready')],
                'enabled_llms' => [
                    'type'  => 'array',
                    'items' => ['type' => 'string'],
                    'description' => __('List of LLM identifiers currently checked (e.g. "chatgpt", "claude", "perplexity", "google_ai", "gemini", "mistral").', 'rankit-agent-ready'),
                ],
                'available_llms' => [
                    'type'  => 'array',
                    'items' => ['type' => 'string'],
                    'description' => __('List of all LLM identifiers supported by the widget (so the agent knows what can be enabled).', 'rankit-agent-ready'),
                ],
                'post_types' => [
                    'type'  => 'array',
                    'items' => ['type' => 'string'],
                    'description' => __('Post types where the widget is allowed (e.g. ["post", "page"]).', 'rankit-agent-ready'),
                ],
                'show_branding'        => ['type' => 'boolean', 'description' => __('Whether the optional "Powered by Rankit Agent Ready" mention is shown below the widget (off by default; nothing is shown unless an administrator turns it on).', 'rankit-agent-ready')],
                'effective_prompt_preview' => ['type' => 'string', 'description' => __('The current prompt template that will be sent to LLMs (custom if set, otherwise the default for the effective language), truncated to a reasonable length.', 'rankit-agent-ready')],
                'has_custom_prompt_fr' => ['type' => 'boolean'],
                'has_custom_prompt_en' => ['type' => 'boolean'],
            ],
            'required' => ['enabled', 'placement', 'language_setting', 'language_effective', 'enabled_llms', 'available_llms', 'post_types', 'show_branding', 'effective_prompt_preview', 'has_custom_prompt_fr', 'has_custom_prompt_en'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_get_summarize_config',
        'meta'                => ability_meta_readonly(),
    ]);

    /* === Ability 10 — Update Summarize Widget Config (write) ===
       v0.9.126 : permet à un agent IA de modifier la configuration du widget
       Summarize. Tous les champs sont optionnels — l'agent ne passe QUE ce
       qu'il veut changer, le reste est préservé (merge avec la config actuelle).

       Sécurité : la fonction execute réutilise la même sanitize_callback que
       l'UI admin (sanitize_summarize_settings) pour garantir cohérence et
       defense-in-depth. Whitelist stricte sur les valeurs, refus silencieux
       des champs inconnus, capability manage_options requise.

       WARNING : c'est une write op, le client MCP DOIT demander confirmation
       à l'utilisateur avant invocation (cf. annotations 'destructive: false'
       mais 'readonly: false'). */
    wp_register_ability('rankit-agent-ready/update-summarize-config', [
        'label'       => __('Update Summarize Widget Configuration', 'rankit-agent-ready'),
        'description' => __('Update the configuration of the "Summarize with AI" widget. All fields are optional — only fields you pass will be updated, the rest is preserved. Useful for natural-language commands like "Disable the Summarize widget" or "Add Mistral to the proposed LLMs" or "Switch the widget prompt to English". WARNING: this is a write action, the user should confirm before invocation.', 'rankit-agent-ready'),
        'category'    => 'rankit-agent-ready',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'enabled' => [
                    'type'        => 'boolean',
                    'description' => __('Toggle the master switch. Pass true to enable the widget, false to hide it everywhere without losing other config.', 'rankit-agent-ready'),
                ],
                'placement' => [
                    'type'        => 'string',
                    'enum'        => ['after_content', 'shortcode_only', 'disabled'],
                    'description' => __('Where to render the widget. "after_content" = auto-injected at end of articles. "shortcode_only" = only via [rankagre_summarize_with_ai]. "disabled" = nowhere.', 'rankit-agent-ready'),
                ],
                'language' => [
                    'type'        => 'string',
                    'enum'        => ['auto', 'fr', 'en'],
                    'description' => __('Language for the prompt sent to LLMs. "auto" = follows WordPress locale, "fr"/"en" = forced.', 'rankit-agent-ready'),
                ],
                'enabled_llms' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'description' => __('Replace the list of LLMs checked. Unknown identifiers are silently dropped. Valid values are returned by get-summarize-config in "available_llms".', 'rankit-agent-ready'),
                ],
                'post_types' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'description' => __('Replace the list of post types where the widget appears. Only public post types are accepted. If the resulting list is empty, falls back to ["post"].', 'rankit-agent-ready'),
                ],
                'show_branding' => [
                    'type'        => 'boolean',
                    'description' => __('Show (true) or hide (false) the optional "Powered by Rankit Agent Ready" mention under the widget. Off by default.', 'rankit-agent-ready'),
                ],
                'custom_prompt_fr' => [
                    'type'        => 'string',
                    'maxLength'   => 4000,
                    'description' => __('Custom French prompt template. Pass empty string to revert to the default template. Placeholders supported: {TITLE}, {URL}, {EXCERPT}, {SITE_NAME}.', 'rankit-agent-ready'),
                ],
                'custom_prompt_en' => [
                    'type'        => 'string',
                    'maxLength'   => 4000,
                    'description' => __('Custom English prompt template. Pass empty string to revert to the default template. Same placeholders as the French one.', 'rankit-agent-ready'),
                ],
            ],
            'additionalProperties' => false,
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'        => ['type' => 'boolean'],
                'message'        => ['type' => 'string'],
                'changed_fields' => [
                    'type'  => 'array',
                    'items' => ['type' => 'string'],
                    'description' => __('List of field names that were effectively modified (excluding fields the caller passed but that already had the same value).', 'rankit-agent-ready'),
                ],
                'new_config' => [
                    'type'        => 'object',
                    'description' => __('Full configuration after update, same shape as get-summarize-config output.', 'rankit-agent-ready'),
                ],
            ],
            'required' => ['success', 'message', 'changed_fields', 'new_config'],
        ],
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'execute_callback'    => __NAMESPACE__ . '\\ability_update_summarize_config',
        'meta'                => ability_meta_write(),
    ]);
});

/* ============================================================================
 * EXECUTE CALLBACKS
 * ============================================================================
 */

/**
 * Execute callback for `rankit-agent-ready/get-readiness-score`.
 *
 * @since 0.8.0
 */
function ability_get_readiness_score($input = null): array
{
    if (!function_exists(__NAMESPACE__ . '\\compute_readiness_checklist')) {
        return [
            'score' => 0, 'total' => 0, 'percent' => 0,
            'critical_done' => 0, 'critical_total' => 0, 'checks' => [],
        ];
    }

    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) $settings = [];

    $checklist = compute_readiness_checklist($settings);

    $checks = [];
    foreach ($checklist['items'] as $item) {
        $checks[] = [
            'id'       => (string) ($item['id'] ?? ''),
            'label'    => (string) ($item['label'] ?? ''),
            'done'     => (bool) ($item['done'] ?? false),
            'critical' => (bool) ($item['critical'] ?? false),
        ];
    }

    // v0.9.3 : on ne retourne plus level/level_name pour éviter la confusion
    // avec l'échelle Cloudflare officielle (cf. commentaire dans wp_register_ability).
    return [
        'score'          => (int) $checklist['done'],
        'total'          => (int) $checklist['total'],
        'percent'        => (int) $checklist['percent'],
        'critical_done'  => (int) $checklist['critical_done'],
        'critical_total' => (int) $checklist['critical_total'],
        'checks'         => $checks,
    ];
}

/**
 * Execute callback for `rankit-agent-ready/get-crawler-stats`.
 *
 * @since 0.8.1
 */
function ability_get_crawler_stats($input = null): array
{
    $days = 30;
    if (is_array($input) && isset($input['days'])) {
        $days = max(1, min(90, (int) $input['days']));
    }

    if (!function_exists(__NAMESPACE__ . '\\get_analytics_data')) {
        return [
            'days_analyzed' => $days,
            'total_hits'    => 0,
            'by_bot'        => (object) [],
            'coverage'      => ['covered' => 0, 'total_published' => 0, 'percent' => 0],
        ];
    }

    $data = get_analytics_data($days);

    return [
        'days_analyzed' => $days,
        'total_hits'    => (int) ($data['total'] ?? 0),
        'by_bot'        => empty($data['by_bot']) ? (object) [] : (object) $data['by_bot'],
        'coverage'      => [
            'covered'         => (int) ($data['coverage']['covered'] ?? 0),
            'total_published' => (int) ($data['coverage']['total'] ?? 0),
            'percent'         => (float) ($data['coverage']['percent'] ?? 0),
        ],
    ];
}

/**
 * Execute callback for `rankit-agent-ready/get-top-articles`.
 *
 * @since 0.8.1
 */
function ability_get_top_articles($input = null): array
{
    $days  = 30;
    $limit = 10;
    if (is_array($input)) {
        if (isset($input['days']))  $days  = max(1, min(90, (int) $input['days']));
        if (isset($input['limit'])) $limit = max(1, min(50, (int) $input['limit']));
    }

    if (!function_exists(__NAMESPACE__ . '\\get_analytics_data')) {
        return ['days_analyzed' => $days, 'top_articles' => []];
    }

    $data = get_analytics_data($days);
    $top_posts = $data['top_posts'] ?? [];

    $articles = [];
    $count = 0;
    foreach ($top_posts as $post_data) {
        if ($count >= $limit) break;
        $post_id = (int) ($post_data['post_id'] ?? 0);
        if ($post_id <= 0) continue;

        /* v0.9.967 : flag d'exclusion pour informer l'admin que cet article a
           été retiré de l'exposition Markdown (par taxonomie / rôle / CPT).
           On ne RETIRE PAS l'article de la liste — l'admin a un intérêt
           légitime à voir si des IA continuent à tenter d'accéder à ses
           articles exclus (mesure d'efficacité de l'exclusion). */
        $post_obj = get_post($post_id);
        $is_excluded = false;
        if ($post_obj instanceof \WP_Post
            && function_exists(__NAMESPACE__ . '\\rankagre_should_expose_markdown')) {
            $is_excluded = !rankagre_should_expose_markdown($post_obj);
        }

        $articles[] = [
            'post_id'  => $post_id,
            'title'    => (string) (get_the_title($post_id) ?: __('(untitled)', 'rankit-agent-ready')),
            'url'      => (string) (get_permalink($post_id) ?: ''),
            'hits'     => (int) ($post_data['total_hits'] ?? $post_data['hits'] ?? 0),
            'by_bot'   => empty($post_data['by_bot']) ? (object) [] : (object) $post_data['by_bot'],
            'excluded' => $is_excluded,
        ];
        $count++;
    }

    return [
        'days_analyzed' => $days,
        'top_articles'  => $articles,
    ];
}

/**
 * Execute callback for `rankit-agent-ready/get-content-signal-status`.
 *
 * @since 0.8.1
 */
function ability_get_content_signal_status($input = null): array
{
    $mode = function_exists(__NAMESPACE__ . '\\get_plugin_setting')
        ? (string) get_plugin_setting('content_signal_mode', 'citation_only')
        : 'citation_only';
    $ai_input = function_exists(__NAMESPACE__ . '\\get_plugin_setting')
        ? (string) get_plugin_setting('content_signal_ai_input', 'yes')
        : 'yes';
    if (!in_array($ai_input, ['yes', 'no'], true)) $ai_input = 'yes';

    $policy = ['search' => 'yes', 'ai_train' => 'no'];
    if (function_exists(__NAMESPACE__ . '\\resolve_content_signal_for_bot')) {
        $resolved = resolve_content_signal_for_bot('__wildcard__');
        if (is_array($resolved)) {
            $policy['search']   = (string) ($resolved['search'] ?? 'yes');
            $policy['ai_train'] = (string) ($resolved['ai_train'] ?? 'no');
        }
    }

    $block_preview = '';
    if (function_exists(__NAMESPACE__ . '\\build_content_signal_block')) {
        $block_preview = (string) build_content_signal_block(false);
    }

    return [
        'mode'          => $mode,
        'search'        => $policy['search'],
        'ai_train'      => $policy['ai_train'],
        'ai_input'      => $ai_input,
        'block_preview' => $block_preview,
    ];
}

/**
 * Execute callback for `rankit-agent-ready/set-bot-policy`.
 *
 * @since 0.8.1
 */
function ability_set_bot_policy($input)
{
    if (!is_array($input) || empty($input['bot']) || empty($input['action'])) {
        return new \WP_Error(
            'rankagre_invalid_input',
            __('Missing required fields: bot, action.', 'rankit-agent-ready'),
            ['status' => 400]
        );
    }

    $bot    = trim((string) $input['bot']);
    $action = strtolower(trim((string) $input['action']));

    if (!in_array($action, ['block', 'unblock'], true)) {
        return new \WP_Error(
            'rankagre_invalid_action',
            __('Action must be "block" or "unblock".', 'rankit-agent-ready'),
            ['status' => 400]
        );
    }

    if (!function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')) {
        return new \WP_Error(
            'rankagre_unavailable',
            __('Plugin core functions unavailable.', 'rankit-agent-ready'),
            ['status' => 500]
        );
    }
    $known_bots = array_keys(ai_user_agents_categorized());
    if (!in_array($bot, $known_bots, true)) {
        return new \WP_Error(
            'rankagre_unknown_bot',
            sprintf(
                /* translators: %s: bot name */
                __('Unknown bot "%s". Use one of the known AI user-agents.', 'rankit-agent-ready'),
                $bot
            ),
            ['status' => 400, 'known_bots' => $known_bots]
        );
    }

    /* === v0.9.0 : Defense-in-depth Googlebot/Bingbot ===
       Bloquer Googlebot ou Bingbot supprimerait le SEO du site. Ces user-agents
       sont protégés en dur partout dans le plugin (sanitize, resolve, render).
       L'ability set-bot-policy le réplique également pour cohérence : une tentative
       de blocage explicite via MCP est rejetée avec un message clair. */
    $catalog = ai_user_agents_categorized();
    if (isset($catalog[$bot]) && ($catalog[$bot]['category'] ?? '') === 'search') {
        return new \WP_Error(
            'rankagre_protected_bot',
            sprintf(
                /* translators: %s: bot name */
                __('Bot "%s" is a search engine and is protected (cannot be blocked). Blocking it would destroy SEO.', 'rankit-agent-ready'),
                $bot
            ),
            ['status' => 403]
        );
    }

    $settings = get_option('rankagre_settings', []);
    if (!is_array($settings)) $settings = [];

    /* === v0.9.0 : nouvelle source de vérité bot_block_list ===
       Lit/écrit dans la liste plate v0.9.0 (et plus dans 'blocked_bots' string legacy).
       resolve_access_policy_bots() lit cette clé en priorité absolue. */
    $blocked = isset($settings['bot_block_list']) && is_array($settings['bot_block_list'])
        ? $settings['bot_block_list']
        : [];

    if ($action === 'block') {
        if (!in_array($bot, $blocked, true)) {
            $blocked[] = $bot;
        }
        $message = sprintf(
            /* translators: %s: bot name */
            __('Bot "%s" is now blocked.', 'rankit-agent-ready'),
            $bot
        );
    } else {
        $blocked = array_values(array_filter($blocked, function ($b) use ($bot) {
            return $b !== $bot;
        }));
        $message = sprintf(
            /* translators: %s: bot name */
            __('Bot "%s" is no longer blocked.', 'rankit-agent-ready'),
            $bot
        );
    }

    $settings['bot_block_list'] = array_values(array_unique($blocked));
    update_option('rankagre_settings', $settings);

    return [
        'success'      => true,
        'message'      => $message,
        'bot'          => $bot,
        'action'       => $action,
        'blocked_bots' => array_values($settings['bot_block_list']),
    ];
}

/**
 * Execute callback for `rankit-agent-ready/regenerate-markdown`.
 *
 * @since 0.8.1
 */
function ability_regenerate_markdown($input)
{
    if (!is_array($input) || empty($input['post_id'])) {
        return new \WP_Error(
            'rankagre_invalid_input',
            __('Missing required field: post_id.', 'rankit-agent-ready'),
            ['status' => 400]
        );
    }

    $post_id = (int) $input['post_id'];
    if ($post_id <= 0) {
        return new \WP_Error(
            'rankagre_invalid_post_id',
            __('post_id must be a positive integer.', 'rankit-agent-ready'),
            ['status' => 400]
        );
    }

    $post = get_post($post_id);
    if (!$post) {
        return new \WP_Error(
            'rankagre_post_not_found',
            sprintf(
                /* translators: %d: post ID */
                __('Post with ID %d not found.', 'rankit-agent-ready'),
                $post_id
            ),
            ['status' => 404]
        );
    }

    if (!function_exists(__NAMESPACE__ . '\\generate_md_for_post')) {
        return new \WP_Error(
            'rankagre_unavailable',
            __('Plugin Markdown generator unavailable.', 'rankit-agent-ready'),
            ['status' => 500]
        );
    }

    $success = generate_md_for_post($post_id);

    return [
        'success'    => (bool) $success,
        'message'    => $success
            ? sprintf(
                /* translators: %d: post ID */
                __('Markdown file regenerated successfully for post %d.', 'rankit-agent-ready'),
                $post_id
            )
            : sprintf(
                /* translators: %d: post ID */
                __('Failed to regenerate Markdown for post %d (post may be excluded, draft, or unsupported type).', 'rankit-agent-ready'),
                $post_id
            ),
        'post_id'    => $post_id,
        'post_title' => (string) ($post->post_title ?: ''),
    ];
}

/**
 * Execute callback for `rankit-agent-ready/get-bot-policy`.
 *
 * Returns the complete robots policy: list of all known bots grouped by category,
 * with effective access status, plus the actual robots.txt block emitted.
 *
 * @since 0.8.3
 *
 * @param mixed $input Empty input (this ability takes no parameters).
 * @return array Structured policy data.
 */
function ability_get_bot_policy($input = null): array
{
    // Defensive : si les fonctions internes ne sont pas disponibles, retourner safe defaults
    if (!function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')) {
        return [
            'policy_mode'        => 'unknown',
            'total_bots_known'   => 0,
            'summary'            => ['allowed_count' => 0, 'citation_only_count' => 0, 'blocked_count' => 0],
            'by_category'        => (object) [],
            'robots_txt_preview' => '',
        ];
    }

    // Récupère le mode courant
    $policy_mode = function_exists(__NAMESPACE__ . '\\get_plugin_setting')
        ? (string) get_plugin_setting('access_policy_mode', 'maximum')
        : 'maximum';

    // Liste des bots actuellement bloqués (selon le mode actif)
    $blocked_bots = function_exists(__NAMESPACE__ . '\\resolve_access_policy_bots')
        ? resolve_access_policy_bots($policy_mode)
        : [];
    if (!is_array($blocked_bots)) $blocked_bots = [];

    // Catalogue complet des bots reconnus
    $catalog = ai_user_agents_categorized();

    // Compteurs et regroupement
    $by_category = [];
    $count_allowed = 0;
    $count_citation = 0;
    $count_blocked = 0;

    foreach ($catalog as $bot_name => $meta) {
        $category    = (string) ($meta['category'] ?? 'other');
        $vendor      = (string) ($meta['vendor'] ?? '');
        $description = (string) ($meta['description'] ?? '');

        $is_blocked = in_array($bot_name, $blocked_bots, true);

        // Détermine le statut d'accès effectif
        if ($is_blocked) {
            $access = 'blocked';
            $count_blocked++;
        } elseif ($policy_mode === 'maximum') {
            $access = 'allowed';
            $count_allowed++;
        } else {
            // Mode citation_only ou autre : par défaut citation seulement
            $access = 'citation_only';
            $count_citation++;
        }

        if (!isset($by_category[$category])) {
            $by_category[$category] = [];
        }
        $by_category[$category][] = [
            'name'        => $bot_name,
            'vendor'      => $vendor,
            'description' => $description,
            'access'      => $access,
            'blocked'     => $is_blocked,
        ];
    }

    // Aperçu du bloc robots.txt actuellement émis
    $robots_preview = '';
    if (function_exists(__NAMESPACE__ . '\\build_content_signal_block')) {
        $robots_preview = (string) build_content_signal_block(false);
    }

    return [
        'policy_mode'        => $policy_mode,
        'total_bots_known'   => count($catalog),
        'summary' => [
            'allowed_count'       => $count_allowed,
            'citation_only_count' => $count_citation,
            'blocked_count'       => $count_blocked,
        ],
        'by_category'        => empty($by_category) ? (object) [] : $by_category,
        'robots_txt_preview' => $robots_preview,
    ];
}

/**
 * Execute callback for `rankit-agent-ready/is-bot-allowed`.
 *
 * Checks the access status of a specific bot by name.
 *
 * @since 0.8.3
 *
 * @param array $input Required : { bot: string }
 * @return array|\WP_Error Bot status or error.
 */
function ability_is_bot_allowed($input)
{
    if (!is_array($input) || empty($input['bot'])) {
        return new \WP_Error(
            'rankagre_invalid_input',
            __('Missing required field: bot.', 'rankit-agent-ready'),
            ['status' => 400]
        );
    }

    $bot = trim((string) $input['bot']);

    // Defensive : functions disponibles ?
    if (!function_exists(__NAMESPACE__ . '\\ai_user_agents_categorized')) {
        return new \WP_Error(
            'rankagre_unavailable',
            __('Plugin core functions unavailable.', 'rankit-agent-ready'),
            ['status' => 500]
        );
    }

    $catalog = ai_user_agents_categorized();
    $recognized = isset($catalog[$bot]);

    // Récupère le mode courant et la liste des bloqués
    $policy_mode = function_exists(__NAMESPACE__ . '\\get_plugin_setting')
        ? (string) get_plugin_setting('access_policy_mode', 'maximum')
        : 'maximum';

    $blocked_bots = function_exists(__NAMESPACE__ . '\\resolve_access_policy_bots')
        ? resolve_access_policy_bots($policy_mode)
        : [];
    if (!is_array($blocked_bots)) $blocked_bots = [];

    $is_blocked = in_array($bot, $blocked_bots, true);

    // Détermine le statut d'accès
    if (!$recognized) {
        $access = 'unknown';
    } elseif ($is_blocked) {
        $access = 'blocked';
    } elseif ($policy_mode === 'maximum') {
        $access = 'allowed';
    } else {
        $access = 'citation_only';
    }

    // Récupère la politique Content-Signal pour ce bot (si recognized)
    $content_signal = null;
    if ($recognized && function_exists(__NAMESPACE__ . '\\resolve_content_signal_for_bot')) {
        $signal = resolve_content_signal_for_bot($bot);
        if (is_array($signal)) {
            $content_signal = [
                'search'   => isset($signal['search']) && $signal['search'] === 'no' ? 'no' : 'yes',
                'ai_train' => isset($signal['ai_train']) && $signal['ai_train'] === 'yes' ? 'yes' : 'no',
            ];
        }
    }

    return [
        'bot'            => $bot,
        'recognized'     => $recognized,
        'category'       => $recognized ? (string) ($catalog[$bot]['category'] ?? '') : null,
        'vendor'         => $recognized ? (string) ($catalog[$bot]['vendor'] ?? '') : null,
        'description'    => $recognized ? (string) ($catalog[$bot]['description'] ?? '') : null,
        'access'         => $access,
        'blocked'        => $is_blocked,
        'content_signal' => $content_signal,
    ];
}

/**
 * Execute callback for `rankit-agent-ready/get-summarize-config`.
 *
 * Retourne la config actuelle du widget Summarize (introduit en 0.9.125)
 * dans un format structuré exploitable par un agent IA.
 *
 * Si le module summarize n'est pas chargé (cas edge où class-summarize-with-ai.php
 * serait absent), on retourne une config par défaut "disabled" plutôt que de
 * planter, pour que l'agent IA ait toujours un retour bien formé.
 *
 * @since 0.9.126
 * @return array Config du widget Summarize.
 */
function ability_get_summarize_config($input = null): array
{
    // Si le module n'est pas chargé, fallback safe (jamais censé arriver en prod
    // mais defense-in-depth)
    if (!function_exists(__NAMESPACE__ . '\\get_summarize_settings')) {
        return [
            'enabled'                  => false,
            'placement'                => 'disabled',
            'language_setting'         => 'auto',
            'language_effective'       => 'en',
            'enabled_llms'             => [],
            'available_llms'           => [],
            'post_types'               => [],
            'show_branding'            => false,
            'effective_prompt_preview' => '',
            'has_custom_prompt_fr'     => false,
            'has_custom_prompt_en'     => false,
        ];
    }

    $settings = get_summarize_settings();
    $available_llms = array_keys(get_llms_config());

    // Résolution de la langue effective (en tenant compte de l'auto-détection)
    $lang_effective = resolve_summarize_language($settings);

    // Construction du prompt effectif pour l'aperçu : on prend le custom si
    // défini pour la langue effective, sinon le template par défaut. On
    // tronque à 500 caractères pour éviter de surcharger la réponse MCP.
    $custom_field = $lang_effective === 'fr' ? 'custom_prompt_fr' : 'custom_prompt_en';
    $effective_template = !empty($settings[$custom_field])
        ? (string) $settings[$custom_field]
        : get_default_prompt_template($lang_effective);
    if (mb_strlen($effective_template) > 500) {
        $effective_template = mb_substr($effective_template, 0, 497) . '...';
    }

    return [
        'enabled'                  => !empty($settings['enabled']),
        'placement'                => (string) ($settings['placement'] ?? 'after_content'),
        'language_setting'         => (string) ($settings['language'] ?? 'auto'),
        'language_effective'       => $lang_effective,
        'enabled_llms'             => array_values(is_array($settings['enabled_llms'] ?? null) ? $settings['enabled_llms'] : []),
        'available_llms'           => array_values($available_llms),
        'post_types'               => array_values(is_array($settings['post_types'] ?? null) ? $settings['post_types'] : []),
        'show_branding'            => !empty($settings['show_branding']),
        'effective_prompt_preview' => $effective_template,
        'has_custom_prompt_fr'     => !empty($settings['custom_prompt_fr']),
        'has_custom_prompt_en'     => !empty($settings['custom_prompt_en']),
    ];
}

/**
 * Execute callback for `rankit-agent-ready/update-summarize-config`.
 *
 * Met à jour la config du widget Summarize via MCP. Sémantique de patch :
 * seuls les champs explicitement passés en input sont modifiés, les autres
 * sont préservés. Utilise la même sanitize_callback que l'UI admin pour
 * garantir cohérence (defense-in-depth : un agent IA mal intentionné ne
 * peut pas injecter de valeurs invalides qui passeraient outre la
 * validation utilisateur normale).
 *
 * Hooks WordPress utilisés :
 *  - get_option / update_option (pas register_setting + options.php parce
 *    qu'on n'est pas dans le flow admin classique ; mais on appelle
 *    explicitement le sanitize callback du plugin).
 *
 * Sécurité :
 *  - permission_callback déjà vérifie manage_options en amont
 *  - sanitize_summarize_settings whitelist toutes les valeurs
 *  - Aucun champ inconnu n'est jamais persisté (additionalProperties: false
 *    côté schema + array_merge avec les defaults)
 *
 * @since 0.9.126
 * @param array|null $input Champs à modifier.
 * @return array Résultat de l'opération.
 */
function ability_update_summarize_config($input = null): array
{
    if (!function_exists(__NAMESPACE__ . '\\get_summarize_settings')
        || !function_exists(__NAMESPACE__ . '\\sanitize_summarize_settings')) {
        return [
            'success'        => false,
            'message'        => __('Summarize module not available on this site.', 'rankit-agent-ready'),
            'changed_fields' => [],
            'new_config'     => ability_get_summarize_config(),
        ];
    }

    if (!is_array($input)) $input = [];

    // Lecture de la config actuelle
    $current = get_summarize_settings();

    /* Construction du payload de mise à jour : on ne touche QUE les champs
       passés en input. Tout le reste est préservé tel quel. C'est crucial
       pour la sémantique de "patch" attendue par les agents IA (un agent
       qui veut juste désactiver la branding ne doit pas perdre la
       configuration des LLMs cochées). */
    $merged = $current;
    $caller_fields = []; // champs explicitement passés par l'agent

    $writable_fields = [
        'enabled'          => 'bool',
        'placement'        => 'string',
        'language'         => 'string',
        'enabled_llms'     => 'array',
        'post_types'       => 'array',
        'show_branding'    => 'bool',
        'custom_prompt_fr' => 'string',
        'custom_prompt_en' => 'string',
    ];

    foreach ($writable_fields as $field => $type) {
        if (!array_key_exists($field, $input)) continue;
        $caller_fields[] = $field;
        // Coercion type-safe AVANT sanitize (le sanitize callback acceptera
        // toujours puisqu'il fait sa propre validation derrière)
        switch ($type) {
            case 'bool':
                // En entrée MCP, les bool sont déjà bool ; en cas de string
                // « 1 »/« 0 » on coerce proprement.
                $merged[$field] = $input[$field] ? 1 : 0;
                break;
            case 'string':
                $merged[$field] = (string) $input[$field];
                break;
            case 'array':
                $merged[$field] = is_array($input[$field]) ? $input[$field] : [];
                break;
        }
    }

    // Sanitize via la fonction officielle du module summarize (whitelist
    // stricte sur language, placement, LLMs connues, post_types publics, etc.)
    $sanitized = sanitize_summarize_settings($merged);

    // Calcul des champs effectivement modifiés (pour la réponse MCP, utile à
    // l'agent IA pour formuler sa confirmation à l'utilisateur). Comparaison
    // strict-ish : on compare la valeur normalisée.
    $changed_fields = [];
    foreach ($caller_fields as $field) {
        $before = $current[$field] ?? null;
        $after  = $sanitized[$field] ?? null;
        // Normalisation pour la comparaison (les arrays peuvent avoir des
        // ordres différents sans que ça compte comme un changement)
        if (is_array($before) && is_array($after)) {
            sort($before);
            sort($after);
        }
        if ($before !== $after) {
            $changed_fields[] = $field;
        }
    }

    // Persistance : on évite update_option si rien n'a changé (économie I/O)
    if (!empty($changed_fields)) {
        update_option(RANKAGRE_SUMMARIZE_OPTION_KEY, $sanitized, false);
    }

    // Message localisé pour l'agent IA
    if (empty($caller_fields)) {
        $message = __('No fields provided. Configuration unchanged.', 'rankit-agent-ready');
    } elseif (empty($changed_fields)) {
        $message = __('All provided values were already the current configuration. No change applied.', 'rankit-agent-ready');
    } else {
        $message = sprintf(
            /* translators: %s: comma-separated list of changed field names */
            __('Configuration updated. Modified fields: %s.', 'rankit-agent-ready'),
            implode(', ', $changed_fields)
        );
    }

    return [
        'success'        => true,
        'message'        => $message,
        'changed_fields' => $changed_fields,
        'new_config'     => ability_get_summarize_config(),
    ];
}
