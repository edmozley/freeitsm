<?php
/**
 * Knowledge — settings manifest.
 *
 * THE single declaration of this module's settings tabs, and therefore of its
 * capabilities. See includes/capabilities.php.
 *
 * Three of these four reach something that costs or leaks:
 *   - Email      — SMTP credentials for sharing articles out
 *   - AI         — the AI provider's API key
 *   - Embeddings — re-embedding the whole knowledge base spends real money
 * so all three are badged sensitive. The recycle bin (how long deleted articles are kept)
 * is the only ordinary one.
 *
 * Two endpoints here serve MORE THAN ONE tab, so neither can be authorised with a single
 * guard — both authorise per setting key, from the keys declared below:
 *   - api/knowledge/save_email_settings.php  → Email + Recycle bin
 *   - api/system/ai/save_settings.php        → shared by SEVEN modules' AI tabs
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'knowledge',
    'label'  => 'Knowledge',

    'umbrella' => [
        'cap'       => capKey(Cap::KNOWLEDGE_MANAGE),
        'grant'     => 'Manage everything in Knowledge settings',
        'sensitive' => true,   // implies the SMTP and AI credentials
    ],

    'tabs' => [
        [
            'id'           => 'email',
            'cap'          => capKey(Cap::KNOWLEDGE_EMAIL),
            'label_key'    => 'knowledge.settings.tab_email',
            'grant'        => 'Configure how articles are emailed out, including the SMTP credentials',
            'sensitive'    => true,
            'setting_keys' => [
                'knowledge_email_method', 'knowledge_email_mailbox_id',
                'knowledge_email_smtp_host', 'knowledge_email_smtp_port',
                'knowledge_email_smtp_encryption', 'knowledge_email_smtp_auth',
                'knowledge_email_smtp_username', 'knowledge_email_smtp_password',
                'knowledge_email_smtp_from_name', 'knowledge_email_smtp_from_email',
            ],
        ],
        [
            // The shared AI panel writes these; api/system/ai/* authorises against them.
            'id'           => 'ai',
            'cap'          => capKey(Cap::KNOWLEDGE_AI),
            'label_key'    => 'knowledge.settings.tab_ai',
            'grant'        => 'Configure the Knowledge AI provider, including its API key',
            'sensitive'    => true,
            'setting_keys' => [
                'knowledge_ai_provider', 'knowledge_ai_model',
                'knowledge_ai_api_key', 'knowledge_ai_verify_ssl',
                // #605 follow-up: the optional picture-description model, on the same tab.
                'knowledge_vision_provider', 'knowledge_vision_model',
                'knowledge_vision_api_key', 'knowledge_vision_verify_ssl',
            ],
        ],
        [
            // Re-embedding the knowledge base calls the provider once per article.
            'id'           => 'embeddings',
            'cap'          => capKey(Cap::KNOWLEDGE_EMBEDDINGS),
            'label_key'    => 'knowledge.settings.tab_embeddings',
            'grant'        => 'Choose the embedding model, hold its key, and generate article embeddings (this can cost money)',
            'sensitive'    => true,
            // GH #449: the 'knowledge_openai' AI settings namespace - see includes/knowledge/kb_embeddings.php.
            'setting_keys' => ['knowledge_openai_api_key', 'knowledge_openai_provider', 'knowledge_openai_model',
                               'knowledge_openai_azure_endpoint', 'knowledge_openai_azure_deployment',
                               'knowledge_openai_azure_api_version', 'knowledge_openai_compatible_base_url'],
        ],
        [
            'id'           => 'recycle-bin',
            'cap'          => capKey(Cap::KNOWLEDGE_RECYCLE_BIN),
            'label_key'    => 'knowledge.settings.tab_recycle',
            'grant'        => 'Set how long deleted articles are kept',
            'setting_keys' => ['knowledge_recycle_bin_days'],
        ],
        [
            // The only setting in the module that changes who can READ things, so
            // it sits under the umbrella capability rather than getting a
            // narrower one of its own: whoever may change it may already change
            // every access list.
            'id'           => 'permissions',
            'cap'          => capKey(Cap::KNOWLEDGE_MANAGE),
            'label_key'    => 'knowledge.settings.tab_permissions',
            'grant'        => 'Choose whether folder permissions apply to everything inside them',
            'sensitive'    => true,
            'setting_keys' => ['knowledge_folder_permission_model'],
        ],
        [
            // GH #417: the largest image an integration may upload through the REST API.
            // Not the editor's pictures - it scales its own (knowledge.js KB_IMAGE_MAX_BYTES).
            'id'           => 'images',
            'cap'          => capKey(Cap::KNOWLEDGE_MANAGE),
            'label_key'    => 'knowledge.settings.tab_images',
            'grant'        => 'Set the largest image an integration may upload into an article',
            'setting_keys' => ['knowledge_image_max_mb'],
        ],
        [
            // GH #469: reminders to article owners when a review is due. Who is told about
            // unowned articles is an analyst's name, so it sits under the umbrella capability.
            'id'           => 'reviews',
            'cap'          => capKey(Cap::KNOWLEDGE_MANAGE),
            'label_key'    => 'knowledge.settings.tab_reviews',
            'grant'        => 'Turn review reminders on or off and choose who hears about articles with no owner',
            'setting_keys' => ['knowledge_review_reminders', 'knowledge_review_warn_days', 'knowledge_review_unowned_to'],
        ],
        [
            // GH #481: who an article card or list row names - the author (default), the owner, or both.
            'id'           => 'display',
            'cap'          => capKey(Cap::KNOWLEDGE_MANAGE),
            'label_key'    => 'knowledge.settings.tab_display',
            'grant'        => 'Choose whether article cards and rows name the author, the owner or both',
            'setting_keys' => ['knowledge_list_person'],
        ],
        [
            // GH #465: whether every save keeps a version, or only "Save as new version".
            'id'           => 'versions',
            'cap'          => capKey(Cap::KNOWLEDGE_MANAGE),
            'label_key'    => 'knowledge.settings.tab_versions',
            'grant'        => 'Choose whether every save of an article keeps a version',
            'setting_keys' => ['knowledge_auto_version'],
        ],
        [
            // GH #640: information classification - the list, and whether it is used at all.
            'id'           => 'classifications',
            'cap'          => capKey(Cap::KNOWLEDGE_MANAGE),
            'label_key'    => 'knowledge.class.tab',
            'grant'        => 'Turn article classification on or off and keep its list of classifications',
            'setting_keys' => ['knowledge_classification_on'],
        ],
        [
            'id'        => 'left-panel',
            'cap'       => null,
            'label_key' => 'knowledge.settings.tab_left_panel',
        ],
    ],
];
