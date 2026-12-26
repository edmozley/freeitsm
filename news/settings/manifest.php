<?php
/**
 * News - settings manifest (wiki News-Design).
 *
 * THE single declaration of this module's settings tabs and everyday permissions. The tab
 * bar, the tick-boxes on System -> Roles and their descriptions are all derived from this
 * file. See includes/capabilities.php.
 *
 * NO 'setting_keys' on any tab (the Purchase orders pattern): every setting is saved through
 * api/news/settings.php, which validates it and checks the SAME capability as the tab.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'news',
    'label'  => 'News',

    'umbrella' => [
        'cap'       => capKey(Cap::NEWS_MANAGE),
        'grant'     => 'Manage everything in News',
        'sensitive' => true,   // includes publishing to the whole portal
    ],

    'tabs' => [
        [
            'id'        => 'general',
            'cap'       => capKey(Cap::NEWS_GENERAL),
            'label_key' => 'news.settings.tab_general',
            'grant'     => 'Change how News works: how long a story stays up, and read confirmation by default',
        ],
        [
            'id'        => 'topics',
            'cap'       => capKey(Cap::NEWS_TOPICS),
            'label_key' => 'news.settings.tab_topics',
            'grant'     => 'Maintain the news topics and their colours',
        ],
        [
            'id'        => 'templates',
            'cap'       => capKey(Cap::NEWS_TEMPLATES),
            'label_key' => 'news.settings.tab_templates',
            'grant'     => 'Maintain the news templates stories start from',
        ],
    ],

    'actions' => [
        ['cap' => capKey(Cap::NEWS_WRITE), 'grant' => 'Write news stories (drafts) - publishing is separate'],
        // Sensitive: a published story reaches everyone it is aimed at on the portal.
        ['cap' => capKey(Cap::NEWS_PUBLISH), 'grant' => 'Publish, withdraw and change published news stories', 'sensitive' => true],
    ],
];
