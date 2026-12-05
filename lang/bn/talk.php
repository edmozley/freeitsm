<?php
/**
 * FreeITSM — talk strings (bn).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php bn
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'আলাপ',
    'button' => 'আলাপ - FreeITSM-কে জিজ্ঞাসা করুন',
    'intro' => 'আপনি যা দেখাশোনা করেন সে বিষয়ে যেকোনো কিছু জিজ্ঞাসা করুন - আপনার কিউ, কী SLA ভাঙার মুখে, একটি টিকেট, কী আপনার অনুমোদনের অপেক্ষায়, প্রজেক্ট, পরিবর্তন, কে অন-কলে আছে। বলুন বা টাইপ করুন।',
    'readonly' => 'আলাপ শুধু পড়তে পারে - এটি কিছু বদলাতে পারে না। উত্তরগুলো আসে FreeITSM-এ আপনি যা দেখতে পারেন তা থেকে।',
    'greeting' => 'হ্যালো {name} - আপনি কী জানতে চান?',
    'placeholder' => 'একটি প্রশ্ন করুন…',
    'send' => 'পাঠান',
    'speak' => 'বলুন',
    'stop' => 'থামান',
    'listening' => 'শুনছে…',
    'thinking' => 'যাচাই করছে…',
    'clear' => 'মুছুন',
    'read_aloud' => 'উত্তর জোরে পড়ে শোনান',
    'hands_free' => 'হ্যান্ডস-ফ্রি: প্রতিটি উত্তরের পর আবার শুনুন',
    'checked' => 'যাচাই করা হয়েছে: {tools}',
    'open_ticket' => '{number} খুলুন',
    'no_speech' => 'এই ব্রাউজার কথাকে লেখায় রূপান্তর করতে পারে না - বরং টাইপ করুন। Chrome, Edge ও Safari পারে।',
    'speech_note' => 'আপনার ব্রাউজার আপনি যা বলেন তা লেখায় রূপান্তর করে। Chrome ও Edge-এ এর জন্য শব্দ Google বা Microsoft-এ পাঠানো হয়; আপনি যা বলেন তার কিছুই FreeITSM রাখে না।',
    'mic_blocked' => 'ব্রাউজারকে মাইক্রোফোন ব্যবহারের অনুমতি দেওয়া নেই। অ্যাড্রেস বারে অনুমতি দিন, তারপর আবার চেষ্টা করুন।',
    'error' => 'কিছু ভুল হয়েছে - আবার চেষ্টা করুন।',
    'not_on' => 'আপনার জন্য আলাপ চালু করা নেই। একজন অ্যাডমিনিস্ট্রেটর সিস্টেম -> আলাপ-এ এটি চালু করেন।',
    'call' => 'কল',
    'hang_up' => 'শেষ',
    'call_hint' => 'লাইভ কথোপকথন শুরু করতে ফোনটি চাপুন - তারপর শুধু কথা বলুন। আপনি মাঝপথে থামিয়ে কথা বলতে পারেন।',
    'call_connecting' => 'সংযোগ হচ্ছে…',
    'call_on' => 'সংযুক্ত - শুধু কথা বলুন। কল কাটতে আবার ফোনটি চাপুন।',
    'call_checking' => 'খুঁজে দেখছি…',
    'call_dropped' => 'কলটি শেষ হয়েছে।',
    'call_limit' => 'আজকের লাইভ মিনিট শেষ - কলটি শেষ হয়েছে। টাইপ করা এখনও কাজ করে।',
    'live_note' => 'লাইভ ভয়েস: কল খোলা থাকাকালীন কথোপকথনের শব্দ OpenAI-এ যায়। FreeITSM কোনো রেকর্ডিং বা ট্রান্সক্রিপ্ট রাখে না।',
    'example1' => 'আমার কিউতে কী আছে?',
    'example2' => 'কোনো কিছু কি SLA ভাঙার মুখে?',
    'example3' => 'কী আমার অনুমোদনের অপেক্ষায়?',
    'example4' => 'কোন প্রজেক্টগুলো পথ হারিয়েছে?',
    'tool' => [
        'my_tickets' => 'আপনার টিকেট',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'টিকেটটি',
        'my_approvals' => 'আপনার অনুমোদন',
        'open_incidents' => 'খোলা ঘটনা',
        'ticket_spike' => 'টিকেটের পরিমাণ',
        'related_tickets' => 'সম্পর্কিত টিকেট',
        'on_call' => 'কে অন-কলে আছে',
        'service_status' => 'পরিষেবার অবস্থা',
        'recent_changes' => 'সাম্প্রতিক পরিবর্তন',
        'asset_lookup' => 'সম্পদ',
        'impact_of' => 'CMDB',
        'known_errors' => 'জ্ঞাত ত্রুটি',
        'supplier_contact' => 'সরবরাহকারী',
        'morning_checks' => 'সকালের চেক',
        'search_knowledge' => 'জ্ঞান',
        'read_article' => 'নিবন্ধটি',
        'list_projects' => 'প্রজেক্ট',
        'project_overview' => 'প্রজেক্টটি',
        'project_raid' => 'RAID লগ',
        'project_budget' => 'বাজেট',
        'project_tasks' => 'প্রজেক্টের কাজ',
        'project_dates' => 'প্রজেক্টের তারিখ',
    ],
];
