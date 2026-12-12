<?php
/**
 * FreeITSM — access strings (ms).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ms
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Akses',
    'nav' => [
        'services' => 'Perkhidmatan',
        'help' => 'Bantuan',
    ],
    'service' => [
        'back' => 'Semua perkhidmatan',
        'edit' => 'Edit',
        'tab_members' => 'Ahli',
        'tab_changes' => 'Perubahan',
        'tab_history' => 'Siapa yang memilikinya sebelum ini',
        'tab_details' => 'Butiran',
        'new_title' => 'Perkhidmatan akses baharu',
        'search_members' => 'Cari ahli',
        'filter_state' => 'Tunjukkan',
        'state_all' => 'Semua orang',
        'state_active' => 'Mempunyai akses',
        'state_pending' => 'Sedang ditambah atau dibuang',
        'state_failed' => 'Gagal',
        'no_match' => 'Tiada sesiapa yang sepadan dengan carian.',
        'no_history' => 'Belum ada sesiapa yang pernah mempunyai akses ini lalu kehilangannya.',
        'not_found' => 'Perkhidmatan akses ini tidak wujud, atau anda tidak dapat melihatnya.',
    ],
    'help' => [
        'guide' => 'Panduan',
        'hero_heading' => 'Akses',
        'hero_sub' => 'Siapa yang mempunyai akses kepada apa - perkhidmatan akses yang boleh diberikan kepada orang, pemiliknya, kumpulan direktori di sebaliknya dan rekod setiap perubahan.',
        'overview' => [
            'nav' => 'Gambaran keseluruhan',
            'title' => 'Kegunaan modul Akses',
            'intro' => 'Satu tempat untuk akses yang dimiliki orang, siapa yang memutuskannya dan bagaimana ia berubah.',
            'p1' => '**Perkhidmatan akses** ialah sesuatu yang boleh diakses oleh orang - "Perkongsian Kewangan", "SAP - baca sahaja", "Akses jauh" - dengan **pemilik**, **timbalan** pilihan dan **kumpulan** direktori yang ahlinya mempunyai akses itu.',
            'p2' => 'FreeITSM menyimpan rekodnya: siapa yang mempunyai setiap perkhidmatan, sejak bila, mengapa, dan setiap perubahan yang dibuat atau dicubanya. Meluluskan permintaan katalog yang memberikan sesuatu perkhidmatan akan menambah orang itu ke dalam kumpulannya - dalam Entra ID, Active Directory, melalui aliran kerja, atau sebagai tugasan yang dilakukan secara manual.',
        ],
        'moved' => [
            'nav' => 'Dipindahkan dari Borang',
            'title' => 'Dipindahkan ke sini dari Borang -> Tetapan',
            'intro' => 'Perkhidmatan akses dahulunya ialah satu tab dalam Borang -> Tetapan. Tiada apa-apa yang hilang semasa pemindahan.',
            'p1' => 'Perkhidmatan, ahlinya, sejarahnya dan setiap perubahan kekal sama seperti sebelum ini: modul Akses membaca rekod yang sama. Pautan dan penanda buku lama ke tab tetapan Borang akan dihalakan ke sini.',
            'p2' => 'Item katalog masih menyatakan perkhidmatan yang diberikannya, dalam pereka bentuk borang, seperti sebelum ini. Sesiapa yang boleh mengurus perkhidmatan akses sebelum ini masih boleh berbuat demikian: peranan mereka telah diberikan kebenaran Akses semasa Pengesahan Pangkalan Data dijalankan.',
        ],
        'services' => [
            'nav' => 'Menyediakan perkhidmatan',
            'title' => 'Menyediakan perkhidmatan',
            'intro' => 'Perkhidmatan dahulu, kemudian item katalog yang memberikannya.',
            'p1' => '**Baharu** membuka editor: nama dan penerangan, **pemilik** (seorang individu atau pasukan) dan **timbalan** pilihan, serta satu atau lebih **kumpulan**. Seseorang mempunyai perkhidmatan itu hanya apabila dia berada dalam setiap kumpulan yang disenaraikan.',
            'p2' => 'Setiap kumpulan menyatakan cara ia diubah: **Entra ID** atau **Active Directory** (FreeITSM mengubah kumpulan itu sendiri, setelah pentadbir menghidupkan penulisan direktori), **Aliran kerja** (sistem lain melakukannya dan melaporkan semula), atau **Secara manual** (tugasan untuk pasukan anda).',
            'p3' => '**Melepaskan akses** menentukan apa yang berlaku apabila seseorang meminta untuk keluar di portal: serta-merta, pemilik meluluskan, atau melalui langkah item katalog itu sendiri. **Kekalkan sekurang-kurangnya** menghalang perkhidmatan daripada ditinggalkan dengan terlalu sedikit ahli.',
            'p4' => 'Untuk memberikan perkhidmatan daripada permintaan, buka item katalog dalam pereka bentuk borang dan pilih perkhidmatan itu di bawah **Beri akses kepada**. Pemilik boleh menjadi salah satu langkah kelulusan item itu.',
        ],
        'members' => [
            'nav' => 'Halaman perkhidmatan',
            'title' => 'Halaman perkhidmatan: ahli, perubahan dan sejarah',
            'intro' => 'Klik nama perkhidmatan, ikon orang atau bilangan ahlinya.',
            'p1' => 'Setiap perkhidmatan mempunyai halamannya sendiri: pemilik dan timbalannya, kumpulannya dan item katalog yang memberikannya, kemudian tab. **Ahli** menyenaraikan siapa yang mempunyainya, sejak bila dan mengapa - cari di dalamnya, atau tunjukkan hanya mereka yang sedang ditambah atau dibuang, atau yang perubahannya gagal. **Tambah** memberi seseorang akses serta-merta; **Buang** bertanya sebabnya dan mengeluarkan orang itu daripada setiap kumpulan.',
            'p2' => '**Perubahan** menyenaraikan setiap perubahan yang dibuat atau dicuba oleh FreeITSM, berserta apa yang berlaku. Perubahan yang gagal boleh dicuba semula, ditanda sebagai selesai dengan cara lain, atau dibatalkan. **Siapa yang memilikinya sebelum ini** menyimpan ahli terdahulu untuk selama-lamanya. **Edit** dan **Padam** berada di bahagian atas halaman.',
            'p3' => 'Kegagalan tidak pernah senyap: ia ditunjukkan dalam perubahan perkhidmatan, pada loceng untuk semua yang mengurus perkhidmatan akses, dan pada Watchtower. Loceng dan Watchtower membuka halaman perkhidmatan.',
        ],
        'directory' => [
            'nav' => 'Dibandingkan dengan direktori',
            'title' => 'Dibandingkan dengan direktori',
            'intro' => 'Selepas setiap import Entra ID.',
            'p1' => 'Setiap perkhidmatan yang kumpulannya datang daripada Entra ID dibandingkan dengan direktori: seseorang dalam kumpulan yang tidak ditambah oleh FreeITSM dipaparkan sebagai **Ditemui dalam direktori**; seseorang yang direkodkan oleh FreeITSM tetapi tidak lagi berada dalam kumpulan dipaparkan sebagai **Dibuang dalam direktori**.',
            'p2' => 'Kumpulan yang diubah oleh aliran kerja atau secara manual tidak dapat dibandingkan, jadi rekod FreeITSM sahaja yang ada untuk kumpulan itu.',
        ],
        'portal' => [
            'nav' => 'Di portal',
            'title' => 'Di portal: Akses saya dan Perkhidmatan saya',
            'intro' => 'Orang mengurus akses mereka sendiri, dan pemilik mengurus perkhidmatan mereka, tanpa akaun penganalisis.',
            'p1' => '**Akses saya** menunjukkan apa yang telah diberikan kepada seseorang, dan membolehkan mereka melepaskannya mengikut cara yang ditetapkan oleh perkhidmatan itu.',
            'p2' => '**Perkhidmatan saya** membolehkan pemilik, timbalan atau ahli pasukan pemilik melihat ahli setiap perkhidmatan, meluluskan atau menolak permintaan yang menunggu mereka, dan menambah atau membuang orang.',
        ],
        'permissions' => [
            'nav' => 'Siapa boleh buat apa',
            'title' => 'Siapa boleh buat apa',
            'intro' => 'Dua perkara menentukannya.',
            'p1' => '**Modul Akses** (Sistem -> Modul) membolehkan penganalisis membukanya. **Urus perkhidmatan akses dan siapa yang memilikinya** (Sistem -> Peranan, di bawah Akses) membolehkan mereka melihat dan mengubah perkhidmatan serta ahlinya - kebenaran ini menunjukkan siapa yang mempunyai akses kepada apa, jadi ia kebenaran yang tersendiri.',
            'p2' => 'Memilih perkhidmatan untuk item katalog ialah sebahagian daripada mereka bentuk borang, dalam modul Borang.',
        ],
        'next' => [
            'nav' => 'Akan datang',
            'title' => 'Akan datang: semakan akses',
            'intro' => 'Dari semasa ke semasa, setiap pemilik mengesahkan siapa yang masih memerlukan akses.',
            'p1' => 'Semakan akses akan meminta pemilik setiap perkhidmatan, mengikut jadual, untuk mengekalkan atau membuang setiap orang - dengan rekod kekal untuk juruaudit, dan pembuangan dilaksanakan melalui laluan biasa.',
        ],
    ],
];
