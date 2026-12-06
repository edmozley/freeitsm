<?php
/**
 * FreeITSM — talk strings (id).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php id
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Percakapan',
    'button' => 'Percakapan - tanya FreeITSM',
    'intro' => 'Tanyakan apa saja yang Anda tangani - antrean Anda, apa yang hampir melanggar SLA, sebuah tiket, apa yang menunggu persetujuan Anda, proyek, perubahan, siapa yang sedang siaga. Bicara atau ketik.',
    'readonly' => 'Percakapan hanya bisa membaca - tidak bisa mengubah apa pun. Jawaban berasal dari apa yang bisa Anda lihat di FreeITSM.',
    'greeting' => 'Hai {name} - apa yang ingin Anda ketahui?',
    'placeholder' => 'Ajukan pertanyaan…',
    'send' => 'Kirim',
    'speak' => 'Bicara',
    'stop' => 'Berhenti',
    'listening' => 'Mendengarkan…',
    'thinking' => 'Memeriksa…',
    'clear' => 'Bersihkan',
    'read_aloud' => 'Bacakan jawaban',
    'hands_free' => 'Tanpa tangan: dengarkan lagi setelah setiap jawaban',
    'checked' => 'Diperiksa: {tools}',
    'open_ticket' => 'Buka {number}',
    'no_speech' => 'Browser ini tidak dapat mengubah ucapan menjadi teks - ketik saja. Chrome, Edge, dan Safari bisa.',
    'speech_note' => 'Browser Anda mengubah ucapan Anda menjadi teks. Di Chrome dan Edge, suara dikirim ke Google atau Microsoft untuk melakukannya; FreeITSM tidak menyimpan apa pun yang Anda ucapkan.',
    'mic_blocked' => 'Browser tidak diizinkan menggunakan mikrofon. Izinkan di bilah alamat, lalu coba lagi.',
    'error' => 'Terjadi kesalahan - coba lagi.',
    'not_on' => 'Percakapan belum diaktifkan untuk Anda. Administrator mengaktifkannya di Sistem -> Percakapan.',
    'call' => 'Panggil',
    'hang_up' => 'Akhiri',
    'call_hint' => 'Tekan telepon untuk memulai obrolan langsung - lalu bicara saja. Anda dapat menyelanya.',
    'call_connecting' => 'Menghubungkan…',
    'call_on' => 'Terhubung - bicara saja. Tekan telepon lagi untuk menutup panggilan.',
    'call_checking' => 'Sedang mencari…',
    'call_dropped' => 'Panggilan berakhir.',
    'call_limit' => 'Menit langsung hari ini sudah habis - panggilan berakhir. Mengetik tetap berfungsi.',
    'live_note' => 'Suara langsung: selama panggilan terbuka, suara obrolan dikirim ke OpenAI. FreeITSM tidak menyimpan rekaman atau transkrip.',
    'example1' => 'Apa isi antrean saya?',
    'example2' => 'Adakah yang hampir melanggar SLA?',
    'example3' => 'Apa yang menunggu persetujuan saya?',
    'example4' => 'Proyek mana yang melenceng?',
    'tool' => [
        'my_tickets' => 'tiket Anda',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'tiket ini',
        'my_approvals' => 'persetujuan Anda',
        'open_incidents' => 'insiden terbuka',
        'ticket_spike' => 'volume tiket',
        'related_tickets' => 'tiket terkait',
        'on_call' => 'siapa yang sedang siaga',
        'service_status' => 'status layanan',
        'recent_changes' => 'perubahan terbaru',
        'asset_lookup' => 'aset',
        'impact_of' => 'CMDB',
        'known_errors' => 'known error',
        'supplier_contact' => 'pemasok',
        'morning_checks' => 'pemeriksaan pagi',
        'search_knowledge' => 'Pengetahuan',
        'read_article' => 'artikel ini',
        'list_projects' => 'proyek',
        'project_overview' => 'proyek ini',
        'project_raid' => 'log RAID',
        'project_budget' => 'anggaran',
        'project_tasks' => 'tugas proyek',
        'project_dates' => 'tanggal proyek',
    ],
];
