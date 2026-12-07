<?php
/**
 * FreeITSM — search strings (mr).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php mr
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'शोध',
    'heading' => 'सर्वत्र शोधा',
    'placeholder' => 'तिकिटे, कार्ये, बदल, ज्ञान शोधा…',
    'search' => 'शोधा',
    'hint' => 'in: after: before: company: · Ctrl-K सर्वत्र चालते',
    'hint_single' => 'in: after: before: · Ctrl-K सर्वत्र चालते',
    'help' => 'मदत',
    'all' => 'सर्व ({n})',
    'all_groups' => 'सर्व',
    'group_count' => '{group} ({n})',
    'see_all' => 'सर्व पाहा ({n})',
    'more' => 'अधिक',
    'after_chip' => '{date} नंतर',
    'before_chip' => '{date} पूर्वी',
    'company_chip' => 'कंपनी',
    'after_pick' => 'नंतर',
    'before_pick' => 'पूर्वी',
    'company_named' => 'कंपनी: {name}',
    'remove' => 'काढून टाका',
    'groups' => [
        'tickets' => 'तिकिटे',
        'tasks' => 'कार्ये',
        'changes' => 'बदल',
        'problems' => 'समस्या',
        'contracts' => 'करार',
        'projects' => 'प्रकल्प',
        'knowledge' => 'ज्ञान',
        'documents' => 'दस्तऐवज',
    ],
    'created' => '{date} रोजी तयार केले',
    'internal_note' => 'अंतर्गत नोंद',
    'searching' => 'शोधत आहे…',
    'none' => 'काहीही जुळले नाही. कमी किंवा वेगळे शब्द वापरून पाहा, किंवा एखादा फिल्टर काढा.',
    'type_something' => 'शोधण्यासाठी काहीतरी टाइप करा.',
    'not_ready' => 'शोध इंडेक्स अद्याप उपलब्ध नाही. प्रशासकाला सिस्टम → शोध पाहण्यास सांगा.',
    'not_ready_admin' => 'शोध इंडेक्स अद्याप उपलब्ध नाही. डेटाबेस पडताळणी चालवा, मग सिस्टम → शोध मध्ये तो पुन्हा तयार करा.',
    'rebuild_needed' => 'ग्लोबल शोध चालू होण्यापूर्वी तयार केलेली कार्ये, बदल, समस्या, करार आणि प्रकल्प सिस्टम → शोध मध्ये इंडेक्स पुन्हा तयार होईपर्यंत सापडत नाहीत.',
    'too_short' => '"{words}" शोधण्यासाठी खूप लहान आहे. शब्दांमध्ये किमान {n} अक्षरे हवीत.',
    'no_usable_terms' => 'शोधण्यासाठी किमान एक शब्द जोडा: फक्त फिल्टरने शोध होत नाही.',
    'unknown_module' => '"{name}" मध्ये तुम्ही शोधू शकत नाही; याकडे दुर्लक्ष केले.',
    'bad_date' => '"{value}" ही तारीख नाही; YYYY-MM-DD वापरा. याकडे दुर्लक्ष केले.',
    'company_not_found' => 'तुम्हाला प्रवेश असलेल्या कोणत्याही कंपनीचे हे नाव नाही.',
    'failed' => 'शोध चालवता आला नाही. पुन्हा प्रयत्न करा.',
    'pick_group' => 'यात शोधा…',
    'pick_company' => 'कंपनी…',
    'pick_date' => 'तारीख निवडा',
];
