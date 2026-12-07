<?php
/**
 * FreeITSM — search strings (ms).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ms
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Carian',
    'heading' => 'Cari di semua tempat',
    'placeholder' => 'Cari tiket, tugasan, perubahan, pengetahuan…',
    'search' => 'Cari',
    'hint' => 'in: after: before: company: · Ctrl-K berfungsi di mana-mana',
    'hint_single' => 'in: after: before: · Ctrl-K berfungsi di mana-mana',
    'help' => 'Bantuan',
    'all' => 'Semua ({n})',
    'all_groups' => 'Semua',
    'group_count' => '{group} ({n})',
    'see_all' => 'Lihat semua ({n})',
    'more' => 'Lagi',
    'after_chip' => 'Selepas {date}',
    'before_chip' => 'Sebelum {date}',
    'company_chip' => 'Syarikat',
    'after_pick' => 'Selepas',
    'before_pick' => 'Sebelum',
    'company_named' => 'Syarikat: {name}',
    'remove' => 'Buang',
    'groups' => [
        'tickets' => 'Tiket',
        'tasks' => 'Tugasan',
        'changes' => 'Perubahan',
        'problems' => 'Masalah',
        'contracts' => 'Kontrak',
        'projects' => 'Projek',
        'knowledge' => 'Pengetahuan',
        'documents' => 'Dokumen',
    ],
    'created' => 'Dicipta {date}',
    'internal_note' => 'Nota dalaman',
    'searching' => 'Mencari…',
    'none' => 'Tiada padanan. Cuba kurangkan perkataan atau guna perkataan lain, atau buang penapis.',
    'type_something' => 'Taip sesuatu untuk dicari.',
    'not_ready' => 'Indeks carian belum tersedia. Minta pentadbir menyemak Sistem → Carian.',
    'not_ready_admin' => 'Indeks carian belum tersedia. Jalankan Pengesahan Pangkalan Data, kemudian bina semula indeks di Sistem → Carian.',
    'rebuild_needed' => 'Tugasan, perubahan, masalah, kontrak dan projek yang dicipta sebelum Carian Global dihidupkan tidak ditemui sehingga indeks dibina semula di Sistem → Carian.',
    'too_short' => '"{words}" terlalu pendek untuk dicari. Perkataan perlu sekurang-kurangnya {n} huruf.',
    'no_usable_terms' => 'Tambah sekurang-kurangnya satu perkataan untuk dicari: penapis sahaja tidak membuat carian.',
    'unknown_module' => '"{name}" bukan sesuatu yang boleh anda cari; ia telah diabaikan.',
    'bad_date' => '"{value}" bukan tarikh; gunakan YYYY-MM-DD. Ia telah diabaikan.',
    'company_not_found' => 'Tiada syarikat yang boleh anda akses bernama begitu.',
    'failed' => 'Carian tidak dapat dijalankan. Cuba lagi.',
    'pick_group' => 'Cari dalam…',
    'pick_company' => 'Syarikat…',
    'pick_date' => 'Pilih tarikh',
];
