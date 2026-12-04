<?php
/**
 * Files — settings manifest.
 *
 * THE single declaration of this module's settings tabs, and therefore of its
 * capabilities. The tab bar, the tick-boxes on System → Roles and their descriptions
 * are all derived from this file. See includes/capabilities.php.
 *
 * ⚠️ NO 'setting_keys' ON ANY TAB, deliberately. Every setting here is saved through
 * api/files/settings.php, which validates the value (a storage root must be a
 * writable directory, a size a number) and checks the SAME capability as the tab.
 *
 * Personal preferences (desktop colour, the navbar) are not here: they live in the
 * desktop's own Personalise window and save to user_preferences.
 */

require_once __DIR__ . '/../../includes/capabilities.php';

return [
    'module' => 'files',
    'label'  => 'Files',

    'umbrella' => [
        'cap'       => capKey(Cap::FILES_MANAGE),
        'grant'     => 'Manage everything in Files settings',
        'sensitive' => true,   // implies take ownership
    ],

    'tabs' => [
        [
            'id'        => 'folders',
            'cap'       => capKey(Cap::FILES_FOLDERS),
            'label_key' => 'files.settings.tab_folders',
            'grant'     => 'Create top-level folders, see every folder that exists, and take ownership of any folder (this grants themselves access to its files)',
            'sensitive' => true,
        ],
        [
            'id'        => 'storage',
            'cap'       => capKey(Cap::FILES_STORAGE),
            'label_key' => 'files.settings.tab_storage',
            'grant'     => 'Choose where files are stored (a server folder or S3-compatible storage), move them between locations, and the largest file that can be uploaded - changing the location also needs Storage and backups',
            'sensitive' => true,   // moves every file's bytes
        ],
        [
            'id'        => 'versions',
            'cap'       => capKey(Cap::FILES_VERSIONS),
            'label_key' => 'files.settings.tab_versions',
            'grant'     => 'Choose what is offered when a file of the same name is uploaded (including Overwrite, which deletes the old file) and how many versions of each file are kept',
            'sensitive' => true,   // can switch on Overwrite, and delete old versions
        ],
        [
            'id'        => 'sharing',
            'cap'       => capKey(Cap::FILES_SHARING),
            'label_key' => 'files.settings.tab_sharing',
            'grant'     => 'Choose how a file in Files is attached to a task, ticket or other record - as a link that keeps Files\' folder permissions, as a copy everyone on that record can read, or either',
            'sensitive' => true,   // Copy lets a file be read outside its folder's permissions
        ],
        [
            'id'        => 'recycle',
            'cap'       => capKey(Cap::FILES_RECYCLE),
            'label_key' => 'files.settings.tab_recycle',
            'grant'     => 'Choose how long deleted files and folders stay in the recycle bin before they are deleted for good',
            'sensitive' => true,   // a short period deletes files sooner
        ],
        [
            'id'        => 'thumbnails',
            'cap'       => capKey(Cap::FILES_THUMBNAILS),
            'label_key' => 'files.settings.tab_thumbnails',
            'grant'     => 'Switch thumbnails of pictures and PDFs on or off, and make the ones still missing',
            'sensitive' => false,   // makes small pictures; never shows a file the person could not open
        ],
    ],

    'actions' => [
        [
            // #286 (wiki Storage-Series-Follow-Ups S3): where a copy of every stored file goes is
            // its own grant. Opens System -> Backups; System -> Storage is to use it too. NOT part
            // of "Manage everything in Files", and not administrator-only. A settings power, not
            // everyday work: 'everyday' => false. Restore stays with administrators.
            'cap'              => capKey(Cap::FILES_STORAGE_BACKUPS),
            'grant'            => 'Storage and backups: change where Files keeps its files (with Files -> Storage), and set up System -> Backups - where backups of everything are sent, changing the backup passphrase, the schedule, starting a backup and Verify. A holder can send a copy of everything - every file, the whole database and the encryption key - to a bucket of their choosing, sealed with the passphrase. The first passphrase and restoring a backup stay with administrators',
            'everyday'         => false,
            'sensitive'        => true,
            'restrict'         => null,   // always applies
            'outside_umbrella' => true,
        ],
    ],
];
