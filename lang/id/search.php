<?php
/**
 * FreeITSM — search strings (id).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php id
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Pencarian',
    'heading' => 'Cari di semua tempat',
    'placeholder' => 'Cari tiket, tugas, perubahan, pengetahuan…',
    'search' => 'Cari',
    'hint' => 'in: after: before: company: · Ctrl-K berfungsi di mana saja',
    'hint_single' => 'in: after: before: · Ctrl-K berfungsi di mana saja',
    'help' => 'Bantuan',
    'all' => 'Semua ({n})',
    'all_groups' => 'Semua',
    'group_count' => '{group} ({n})',
    'see_all' => 'Lihat semua ({n})',
    'more' => 'Lainnya',
    'after_chip' => 'Setelah {date}',
    'before_chip' => 'Sebelum {date}',
    'company_chip' => 'Perusahaan',
    'after_pick' => 'Setelah',
    'before_pick' => 'Sebelum',
    'company_named' => 'Perusahaan: {name}',
    'remove' => 'Hapus',
    'groups' => [
        'tickets' => 'Tiket',
        'tasks' => 'Tugas',
        'changes' => 'Perubahan',
        'problems' => 'Masalah',
        'contracts' => 'Kontrak',
        'projects' => 'Proyek',
        'knowledge' => 'Pengetahuan',
        'documents' => 'Dokumen',
    ],
    'created' => 'Dibuat {date}',
    'internal_note' => 'Catatan internal',
    'searching' => 'Mencari…',
    'none' => 'Tidak ada yang cocok. Coba lebih sedikit kata atau kata lain, atau hapus filter.',
    'type_something' => 'Ketik sesuatu untuk dicari.',
    'not_ready' => 'Indeks pencarian belum tersedia. Minta administrator memeriksa Sistem → Pencarian.',
    'not_ready_admin' => 'Indeks pencarian belum tersedia. Jalankan Verifikasi Database, lalu bangun ulang indeks di Sistem → Pencarian.',
    'rebuild_needed' => 'Tugas, perubahan, masalah, kontrak, dan proyek yang dibuat sebelum Pencarian Global diaktifkan tidak akan ditemukan sampai indeks dibangun ulang di Sistem → Pencarian.',
    'too_short' => '"{words}" terlalu pendek untuk dicari. Kata harus memiliki setidaknya {n} huruf.',
    'no_usable_terms' => 'Tambahkan setidaknya satu kata untuk dicari: filter saja tidak melakukan pencarian.',
    'unknown_module' => '"{name}" bukan sesuatu yang dapat Anda cari; diabaikan.',
    'bad_date' => '"{value}" bukan tanggal; gunakan YYYY-MM-DD. Nilai itu diabaikan.',
    'company_not_found' => 'Tidak ada perusahaan yang dapat Anda akses dengan nama itu.',
    'failed' => 'Pencarian tidak dapat dijalankan. Coba lagi.',
    'pick_group' => 'Cari di…',
    'pick_company' => 'Perusahaan…',
    'pick_date' => 'Pilih tanggal',
];
