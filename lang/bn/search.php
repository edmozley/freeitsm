<?php
/**
 * FreeITSM — search strings (bn).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php bn
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'অনুসন্ধান',
    'heading' => 'সবকিছুতে অনুসন্ধান',
    'placeholder' => 'টিকিট, কাজ, পরিবর্তন, নলেজ অনুসন্ধান করুন…',
    'search' => 'অনুসন্ধান',
    'hint' => 'in: after: before: company: · Ctrl-K সব জায়গায় কাজ করে',
    'hint_single' => 'in: after: before: · Ctrl-K সব জায়গায় কাজ করে',
    'help' => 'সাহায্য',
    'all' => 'সব ({n})',
    'all_groups' => 'সব',
    'group_count' => '{group} ({n})',
    'see_all' => 'সব দেখুন ({n})',
    'more' => 'আরও',
    'after_chip' => '{date}-এর পরে',
    'before_chip' => '{date}-এর আগে',
    'company_chip' => 'কোম্পানি',
    'after_pick' => 'পরে',
    'before_pick' => 'আগে',
    'company_named' => 'কোম্পানি: {name}',
    'remove' => 'সরান',
    'groups' => [
        'tickets' => 'টিকিট',
        'tasks' => 'কাজ',
        'changes' => 'পরিবর্তন',
        'problems' => 'সমস্যা',
        'contracts' => 'চুক্তি',
        'projects' => 'প্রজেক্ট',
        'knowledge' => 'নলেজ',
        'documents' => 'দলিল',
    ],
    'created' => '{date} তারিখে তৈরি',
    'internal_note' => 'অভ্যন্তরীণ নোট',
    'searching' => 'অনুসন্ধান চলছে…',
    'none' => 'কিছুই মেলেনি। কম বা ভিন্ন শব্দ চেষ্টা করুন, অথবা একটি ফিল্টার সরান।',
    'type_something' => 'অনুসন্ধানের জন্য কিছু টাইপ করুন।',
    'not_ready' => 'সার্চ ইনডেক্স এখনও উপলব্ধ নয়। একজন অ্যাডমিনিস্ট্রেটরকে সিস্টেম → অনুসন্ধান দেখতে বলুন।',
    'not_ready_admin' => 'সার্চ ইনডেক্স এখনও উপলব্ধ নয়। ডেটাবেস যাচাইকরণ চালান, তারপর সিস্টেম → অনুসন্ধান-এ এটি পুনর্নির্মাণ করুন।',
    'rebuild_needed' => 'গ্লোবাল সার্চ চালু করার আগে তৈরি কাজ, পরিবর্তন, সমস্যা, চুক্তি ও প্রজেক্ট সিস্টেম → অনুসন্ধান-এ ইনডেক্স পুনর্নির্মাণ না করা পর্যন্ত পাওয়া যায় না।',
    'too_short' => '"{words}" অনুসন্ধানের জন্য খুব ছোট। শব্দে অন্তত {n}টি অক্ষর লাগবে।',
    'no_usable_terms' => 'অনুসন্ধানের জন্য অন্তত একটি শব্দ যোগ করুন: শুধু ফিল্টার দিয়ে অনুসন্ধান হয় না।',
    'unknown_module' => '"{name}"-এ আপনি অনুসন্ধান করতে পারবেন না; এটি উপেক্ষা করা হয়েছে।',
    'bad_date' => '"{value}" কোনো তারিখ নয়; YYYY-MM-DD ব্যবহার করুন। এটি উপেক্ষা করা হয়েছে।',
    'company_not_found' => 'আপনার অ্যাক্সেস আছে এমন কোনো কোম্পানির এই নাম নেই।',
    'failed' => 'অনুসন্ধান চালানো যায়নি। আবার চেষ্টা করুন।',
    'pick_group' => 'এতে অনুসন্ধান…',
    'pick_company' => 'কোম্পানি…',
    'pick_date' => 'একটি তারিখ বেছে নিন',
];
