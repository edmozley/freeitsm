<?php
/**
 * FreeITSM — talk strings (ta).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ta
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'உரையாடல்',
    'button' => 'உரையாடல் - FreeITSM-இடம் கேளுங்கள்',
    'intro' => 'நீங்கள் கவனிக்கும் எதைப் பற்றியும் கேளுங்கள் - உங்கள் வரிசை, மீறும் நிலையில் உள்ளவை, ஒரு டிக்கெட், உங்கள் ஒப்புதலுக்காகக் காத்திருப்பவை, திட்டங்கள், மாற்றங்கள், அழைப்புப் பணியில் யார். பேசுங்கள் அல்லது தட்டச்சு செய்யுங்கள்.',
    'readonly' => 'உரையாடல் படிக்க மட்டுமே முடியும் - அதனால் எதையும் மாற்ற முடியாது. FreeITSM-இல் நீங்கள் பார்க்கக்கூடியவற்றிலிருந்து பதில்கள் வருகின்றன.',
    'greeting' => 'வணக்கம் {name} - நீங்கள் என்ன அறிய விரும்புகிறீர்கள்?',
    'placeholder' => 'ஒரு கேள்வி கேளுங்கள்…',
    'send' => 'அனுப்பு',
    'speak' => 'பேசு',
    'stop' => 'நிறுத்து',
    'listening' => 'கேட்கிறது…',
    'thinking' => 'சரிபார்க்கிறது…',
    'clear' => 'அழி',
    'read_aloud' => 'பதில்களைச் சத்தமாகப் படி',
    'hands_free' => 'கைகளின்றி: ஒவ்வொரு பதிலுக்குப் பிறகும் மீண்டும் கேள்',
    'checked' => 'சரிபார்த்தவை: {tools}',
    'open_ticket' => '{number} திற',
    'no_speech' => 'இந்த உலாவியால் பேச்சை உரையாக மாற்ற முடியாது - பதிலாகத் தட்டச்சு செய்யவும். Chrome, Edge மற்றும் Safari-ஆல் முடியும்.',
    'speech_note' => 'நீங்கள் சொல்வதை உங்கள் உலாவி உரையாக மாற்றுகிறது. Chrome மற்றும் Edge-இல் அதற்காக ஒலி Google அல்லது Microsoft-க்கு அனுப்பப்படுகிறது; நீங்கள் சொல்லும் எதையும் FreeITSM வைத்திருப்பதில்லை.',
    'mic_blocked' => 'மைக்ரோஃபோனைப் பயன்படுத்த உலாவிக்கு அனுமதி இல்லை. முகவரிப் பட்டையில் அனுமதித்து, மீண்டும் முயற்சிக்கவும்.',
    'error' => 'ஏதோ தவறு நடந்தது - மீண்டும் முயற்சிக்கவும்.',
    'not_on' => 'உங்களுக்கு உரையாடல் இயக்கப்படவில்லை. ஒரு நிர்வாகி கணினி -> உரையாடல் என்பதில் இதை இயக்குவார்.',
    'example1' => 'என் வரிசையில் என்ன உள்ளது?',
    'example2' => 'ஏதாவது மீறும் நிலையில் உள்ளதா?',
    'example3' => 'என் ஒப்புதலுக்காக என்ன காத்திருக்கிறது?',
    'example4' => 'எந்தத் திட்டங்கள் தடம் மாறியுள்ளன?',
    'tool' => [
        'my_tickets' => 'உங்கள் டிக்கெட்டுகள்',
        'sla_watch' => 'SLA-கள்',
        'ticket_summary' => 'டிக்கெட்',
        'my_approvals' => 'உங்கள் ஒப்புதல்கள்',
        'open_incidents' => 'திறந்த சம்பவங்கள்',
        'ticket_spike' => 'டிக்கெட் அளவுகள்',
        'related_tickets' => 'தொடர்புடைய டிக்கெட்டுகள்',
        'on_call' => 'அழைப்புப் பணியில் யார்',
        'service_status' => 'சேவை நிலை',
        'recent_changes' => 'சமீபத்திய மாற்றங்கள்',
        'asset_lookup' => 'சொத்துகள்',
        'impact_of' => 'CMDB',
        'known_errors' => 'அறியப்பட்ட பிழைகள்',
        'supplier_contact' => 'சப்ளையர்கள்',
        'morning_checks' => 'காலைச் சரிபார்ப்புகள்',
        'search_knowledge' => 'அறிவுத்தளம்',
        'list_projects' => 'திட்டங்கள்',
        'project_overview' => 'திட்டம்',
        'project_raid' => 'RAID பதிவு',
        'project_budget' => 'பட்ஜெட்',
        'project_tasks' => 'திட்டப் பணிகள்',
        'project_dates' => 'திட்டத் தேதிகள்',
    ],
];
