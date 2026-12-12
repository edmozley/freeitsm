<?php
/**
 * FreeITSM — access strings (id).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php id
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Akses',
    'nav' => [
        'services' => 'Layanan',
        'help' => 'Bantuan',
    ],
    'service' => [
        'back' => 'Semua layanan',
        'edit' => 'Edit',
        'tab_members' => 'Anggota',
        'tab_changes' => 'Perubahan',
        'tab_history' => 'Siapa yang memilikinya sebelumnya',
        'tab_details' => 'Detail',
        'new_title' => 'Layanan akses baru',
        'search_members' => 'Cari anggota',
        'filter_state' => 'Tampilkan',
        'state_all' => 'Semua orang',
        'state_active' => 'Memiliki akses',
        'state_pending' => 'Sedang ditambahkan atau dihapus',
        'state_failed' => 'Gagal',
        'no_match' => 'Tidak ada yang cocok dengan pencarian.',
        'no_history' => 'Belum ada yang pernah memiliki akses ini lalu kehilangannya.',
        'not_found' => 'Layanan akses ini tidak ada, atau Anda tidak dapat melihatnya.',
    ],
    'help' => [
        'guide' => 'Panduan',
        'hero_heading' => 'Akses',
        'hero_sub' => 'Siapa yang memiliki akses ke apa - layanan akses yang dapat diberikan kepada orang, pemiliknya, grup direktori di baliknya, dan catatan setiap perubahan.',
        'overview' => [
            'nav' => 'Ikhtisar',
            'title' => 'Untuk apa modul Akses',
            'intro' => 'Satu tempat untuk akses yang dimiliki orang, siapa yang memutuskannya, dan bagaimana akses itu berubah.',
            'p1' => '**Layanan akses** adalah sesuatu yang dapat diakses orang - "Share Keuangan", "SAP - hanya baca", "Akses jarak jauh" - dengan **pemilik**, **wakil** opsional, dan **grup** direktori yang anggotanya memiliki akses tersebut.',
            'p2' => 'FreeITSM menyimpan catatannya: siapa yang memiliki setiap layanan, sejak kapan, mengapa, dan setiap perubahan yang dibuat atau dicobanya. Menyetujui permintaan katalog yang memberikan sebuah layanan akan menambahkan orang itu ke grupnya - di Entra ID, Active Directory, melalui workflow, atau sebagai tugas yang dikerjakan secara manual.',
        ],
        'moved' => [
            'nav' => 'Dipindahkan dari Formulir',
            'title' => 'Dipindahkan ke sini dari Formulir -> Pengaturan',
            'intro' => 'Layanan akses dulunya adalah tab di Formulir -> Pengaturan. Tidak ada yang hilang dalam perpindahan ini.',
            'p1' => 'Layanan, anggotanya, riwayatnya, dan setiap perubahan tetap persis seperti sebelumnya: modul Akses membaca catatan yang sama. Tautan dan bookmark lama ke tab pengaturan Formulir diteruskan ke sini.',
            'p2' => 'Item katalog tetap menyebutkan layanan yang diberikannya, di perancang formulir, seperti sebelumnya. Siapa pun yang sebelumnya dapat mengelola layanan akses tetap dapat melakukannya: perannya diberi izin Akses saat Verifikasi Database dijalankan.',
        ],
        'services' => [
            'nav' => 'Menyiapkan layanan',
            'title' => 'Menyiapkan layanan',
            'intro' => 'Layanan dulu, lalu item katalog yang memberikannya.',
            'p1' => '**Baru** membuka editor: nama dan deskripsi, **pemilik** (seseorang atau tim) dan **wakil** opsional, serta satu atau beberapa **grup**. Seseorang memiliki layanan hanya jika ia berada di setiap grup yang tercantum.',
            'p2' => 'Setiap grup menyatakan cara grup itu diubah: **Entra ID** atau **Active Directory** (FreeITSM mengubah grup itu sendiri, setelah administrator mengaktifkan penulisan direktori), **Workflow** (sistem lain yang melakukannya lalu melaporkan kembali), atau **Manual** (tugas untuk tim Anda).',
            'p3' => '**Melepaskan akses** menentukan apa yang terjadi saat seseorang meminta untuk keluar di portal: langsung, pemilik menyetujui, atau melalui langkah-langkah item katalog itu sendiri. **Pertahankan minimal** mencegah layanan tersisa dengan terlalu sedikit anggota.',
            'p4' => 'Untuk memberikan layanan dari permintaan, buka item katalog di perancang formulir dan pilih layanannya di bawah **Berikan akses ke**. Pemilik dapat menjadi salah satu langkah persetujuan item tersebut.',
        ],
        'members' => [
            'nav' => 'Halaman layanan',
            'title' => 'Halaman layanan: anggota, perubahan, dan riwayat',
            'intro' => 'Klik nama layanan, ikon orang, atau jumlah anggotanya.',
            'p1' => 'Setiap layanan memiliki halamannya sendiri: pemilik dan wakilnya, grupnya, dan item katalog yang memberikannya, lalu tab. **Anggota** mencantumkan siapa yang memilikinya, sejak kapan, dan mengapa - cari di dalamnya, atau tampilkan hanya yang sedang ditambahkan atau dihapus, atau yang perubahannya gagal. **Tambah** langsung memberi seseorang akses; **Hapus** menanyakan alasannya dan mengeluarkan orang itu dari setiap grup.',
            'p2' => '**Perubahan** mencantumkan setiap perubahan yang dibuat atau dicoba FreeITSM, beserta apa yang terjadi. Perubahan yang gagal dapat dicoba lagi, ditandai sebagai sudah dilakukan dengan cara lain, atau dibatalkan. **Siapa yang memilikinya sebelumnya** menyimpan anggota sebelumnya untuk selamanya. **Edit** dan **Hapus** ada di bagian atas halaman.',
            'p3' => 'Kegagalan tidak pernah terjadi diam-diam: kegagalan muncul di perubahan layanan, di lonceng untuk semua orang yang mengelola layanan akses, dan di Watchtower. Lonceng dan Watchtower membuka halaman layanan.',
        ],
        'directory' => [
            'nav' => 'Dibandingkan dengan direktori',
            'title' => 'Dibandingkan dengan direktori',
            'intro' => 'Setelah setiap impor Entra ID.',
            'p1' => 'Setiap layanan yang grupnya berasal dari Entra ID dibandingkan dengan direktori: seseorang di grup yang tidak ditambahkan FreeITSM ditampilkan sebagai **Ditemukan di direktori**; seseorang yang dicatat FreeITSM tetapi tidak lagi berada di grup ditampilkan sebagai **Dihapus di direktori**.',
            'p2' => 'Grup yang diubah oleh workflow atau secara manual tidak dapat dibandingkan, jadi catatan FreeITSM adalah satu-satunya sumber untuk grup tersebut.',
        ],
        'portal' => [
            'nav' => 'Di portal',
            'title' => 'Di portal: Akses saya dan Layanan saya',
            'intro' => 'Orang mengelola akses mereka sendiri, dan pemilik mengelola layanan mereka, tanpa akun analis.',
            'p1' => '**Akses saya** menampilkan apa yang telah diberikan kepada seseorang, dan memungkinkan mereka melepaskannya dengan cara yang ditentukan layanan.',
            'p2' => '**Layanan saya** memungkinkan pemilik, wakil, atau anggota tim pemilik melihat anggota setiap layanan, menyetujui atau menolak permintaan yang menunggu mereka, serta menambah atau menghapus orang.',
        ],
        'permissions' => [
            'nav' => 'Siapa dapat melakukan apa',
            'title' => 'Siapa dapat melakukan apa',
            'intro' => 'Dua hal yang menentukannya.',
            'p1' => '**Modul Akses** (Sistem -> Modul) memungkinkan analis membukanya. **Kelola layanan akses dan siapa yang memilikinya** (Sistem -> Peran, di bawah Akses) memungkinkan mereka melihat dan mengubah layanan serta anggotanya - izin ini menunjukkan siapa yang memiliki akses ke apa, jadi izin ini berdiri sendiri.',
            'p2' => 'Memilih layanan untuk item katalog adalah bagian dari merancang formulir, di modul Formulir.',
        ],
        'next' => [
            'nav' => 'Selanjutnya',
            'title' => 'Selanjutnya: tinjauan akses',
            'intro' => 'Secara berkala, setiap pemilik mengonfirmasi siapa yang masih membutuhkan akses.',
            'p1' => 'Tinjauan akses akan meminta pemilik setiap layanan, sesuai jadwal, untuk mempertahankan atau menghapus setiap orang - dengan catatan permanen untuk auditor, dan penghapusan dijalankan melalui jalur biasa.',
        ],
    ],
];
