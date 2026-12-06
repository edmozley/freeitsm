<?php
/**
 * FreeITSM — talk strings (ms).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ms
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Bual',
    'button' => 'Bual - tanya FreeITSM',
    'intro' => 'Tanya tentang apa sahaja yang anda jaga - baris gilir anda, apa yang hampir melanggar SLA, tiket, apa yang menunggu kelulusan anda, projek, perubahan, siapa yang bertugas. Cakap atau taip.',
    'readonly' => 'Bual hanya boleh membaca - ia tidak boleh mengubah apa-apa. Jawapan datang daripada apa yang anda boleh lihat dalam FreeITSM.',
    'greeting' => 'Hai {name} - apa yang anda ingin tahu?',
    'placeholder' => 'Tanya soalan…',
    'send' => 'Hantar',
    'speak' => 'Cakap',
    'stop' => 'Henti',
    'listening' => 'Mendengar…',
    'thinking' => 'Menyemak…',
    'clear' => 'Kosongkan',
    'read_aloud' => 'Bacakan jawapan',
    'hands_free' => 'Bebas tangan: dengar semula selepas setiap jawapan',
    'checked' => 'Disemak: {tools}',
    'open_ticket' => 'Buka {number}',
    'no_speech' => 'Pelayar ini tidak dapat menukar pertuturan kepada teks - taip sahaja. Chrome, Edge dan Safari boleh.',
    'speech_note' => 'Pelayar anda menukar apa yang anda katakan kepada teks. Dalam Chrome dan Edge, bunyi dihantar kepada Google atau Microsoft untuk melakukannya; tiada apa yang anda katakan disimpan oleh FreeITSM.',
    'mic_blocked' => 'Pelayar tidak dibenarkan menggunakan mikrofon. Benarkannya dalam bar alamat, kemudian cuba lagi.',
    'error' => 'Sesuatu tidak kena - cuba lagi.',
    'not_on' => 'Bual tidak dihidupkan untuk anda. Pentadbir menghidupkannya di bawah Sistem -> Bual.',
    'call' => 'Panggil',
    'hang_up' => 'Tamat',
    'call_hint' => 'Tekan telefon untuk memulakan perbualan langsung - kemudian bercakap sahaja. Anda boleh mencelah.',
    'call_connecting' => 'Menyambung…',
    'call_on' => 'Disambungkan - bercakap sahaja. Tekan telefon sekali lagi untuk menamatkan panggilan.',
    'call_checking' => 'Mencari maklumat itu…',
    'call_dropped' => 'Panggilan telah tamat.',
    'call_limit' => 'Minit langsung hari ini sudah habis - panggilan telah tamat. Menaip masih berfungsi.',
    'live_note' => 'Suara langsung: semasa panggilan dibuka, bunyi perbualan dihantar kepada OpenAI. FreeITSM tidak menyimpan rakaman atau transkrip.',
    'example1' => 'Apa yang ada dalam baris gilir saya?',
    'example2' => 'Adakah apa-apa yang hampir melanggar SLA?',
    'example3' => 'Apa yang menunggu kelulusan saya?',
    'example4' => 'Projek mana yang tersasar?',
    'tool' => [
        'my_tickets' => 'tiket anda',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'tiket itu',
        'my_approvals' => 'kelulusan anda',
        'open_incidents' => 'insiden terbuka',
        'ticket_spike' => 'jumlah tiket',
        'related_tickets' => 'tiket berkaitan',
        'on_call' => 'siapa yang bertugas',
        'service_status' => 'status perkhidmatan',
        'recent_changes' => 'perubahan terkini',
        'asset_lookup' => 'aset',
        'impact_of' => 'CMDB',
        'known_errors' => 'ralat diketahui',
        'supplier_contact' => 'pembekal',
        'morning_checks' => 'pemeriksaan pagi',
        'search_knowledge' => 'Pengetahuan',
        'read_article' => 'artikel itu',
        'list_projects' => 'projek',
        'project_overview' => 'projek itu',
        'project_raid' => 'log RAID',
        'project_budget' => 'bajet',
        'project_tasks' => 'tugasan projek',
        'project_dates' => 'tarikh projek',
    ],
];
