<?php
/**
 * FreeITSM — search strings (hi).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php hi
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'सर्च',
    'heading' => 'हर जगह सर्च करें',
    'placeholder' => 'टिकट, कार्य, परिवर्तन, ज्ञान सर्च करें…',
    'search' => 'सर्च',
    'hint' => 'in: after: before: company: · Ctrl-K हर जगह काम करता है',
    'hint_single' => 'in: after: before: · Ctrl-K हर जगह काम करता है',
    'help' => 'सहायता',
    'all' => 'सभी ({n})',
    'all_groups' => 'सभी',
    'group_count' => '{group} ({n})',
    'see_all' => 'सभी देखें ({n})',
    'more' => 'और',
    'after_chip' => '{date} के बाद',
    'before_chip' => '{date} से पहले',
    'company_chip' => 'कंपनी',
    'after_pick' => 'के बाद',
    'before_pick' => 'से पहले',
    'company_named' => 'कंपनी: {name}',
    'remove' => 'हटाएँ',
    'groups' => [
        'tickets' => 'टिकट',
        'tasks' => 'कार्य',
        'changes' => 'परिवर्तन',
        'problems' => 'समस्याएं',
        'contracts' => 'अनुबंध',
        'projects' => 'प्रोजेक्ट',
        'knowledge' => 'ज्ञान',
        'documents' => 'दस्तावेज़',
    ],
    'created' => '{date} को बनाया गया',
    'internal_note' => 'आंतरिक नोट',
    'searching' => 'सर्च हो रहा है…',
    'none' => 'कुछ नहीं मिला। कम या अलग शब्द आज़माएँ, या कोई फ़िल्टर हटाएँ।',
    'type_something' => 'सर्च के लिए कुछ टाइप करें।',
    'not_ready' => 'सर्च इंडेक्स अभी उपलब्ध नहीं है। किसी व्यवस्थापक से System → Search देखने को कहें।',
    'not_ready_admin' => 'सर्च इंडेक्स अभी उपलब्ध नहीं है। Database Verification चलाएं, फिर System → Search में इसे रीबिल्ड करें।',
    'rebuild_needed' => 'ग्लोबल सर्च चालू होने से पहले बनाए गए कार्य, परिवर्तन, समस्याएं, अनुबंध और प्रोजेक्ट तब तक नहीं मिलते जब तक System → Search में इंडेक्स रीबिल्ड नहीं किया जाता।',
    'too_short' => '"{words}" सर्च के लिए बहुत छोटा है। शब्दों में कम से कम {n} अक्षर होने चाहिए।',
    'no_usable_terms' => 'सर्च के लिए कम से कम एक शब्द जोड़ें: केवल फ़िल्टर से सर्च नहीं होता।',
    'unknown_module' => '"{name}" में सर्च नहीं किया जा सकता; इसे अनदेखा किया गया।',
    'bad_date' => '"{value}" तारीख नहीं है; YYYY-MM-DD का उपयोग करें। इसे अनदेखा किया गया।',
    'company_not_found' => 'आपकी पहुँच वाली किसी कंपनी का यह नाम नहीं है।',
    'failed' => 'सर्च नहीं चल सका। फिर से कोशिश करें।',
    'pick_group' => 'इसमें सर्च करें…',
    'pick_company' => 'कंपनी…',
    'pick_date' => 'तारीख चुनें',
];
