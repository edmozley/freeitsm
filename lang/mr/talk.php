<?php
/**
 * FreeITSM — talk strings (mr).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php mr
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'संवाद',
    'button' => 'संवाद - FreeITSM ला विचारा',
    'intro' => 'तुम्ही सांभाळत असलेल्या कोणत्याही गोष्टीबद्दल विचारा - तुमची रांग, काय भंग होण्याच्या बेतात आहे, एखादे तिकीट, तुमच्या मंजुरीची वाट काय पाहत आहे, प्रकल्प, बदल, ऑन कॉल कोण आहे. बोला किंवा टाइप करा.',
    'readonly' => 'संवाद फक्त वाचू शकतो - तो काहीही बदलू शकत नाही. उत्तरे तुम्हाला FreeITSM मध्ये जे दिसते त्यावरून येतात.',
    'greeting' => 'नमस्कार {name} - तुम्हाला काय जाणून घ्यायचे आहे?',
    'placeholder' => 'प्रश्न विचारा…',
    'send' => 'पाठवा',
    'speak' => 'बोला',
    'stop' => 'थांबवा',
    'listening' => 'ऐकत आहे…',
    'thinking' => 'तपासत आहे…',
    'clear' => 'साफ करा',
    'read_aloud' => 'उत्तरे मोठ्याने वाचा',
    'hands_free' => 'हँड्स-फ्री: प्रत्येक उत्तरानंतर पुन्हा ऐका',
    'checked' => 'तपासले: {tools}',
    'open_ticket' => '{number} उघडा',
    'no_speech' => 'हा ब्राउझर बोलण्याचे मजकुरात रूपांतर करू शकत नाही - त्याऐवजी टाइप करा. Chrome, Edge आणि Safari हे करू शकतात.',
    'speech_note' => 'तुम्ही जे बोलता त्याचे तुमचा ब्राउझर मजकुरात रूपांतर करतो. Chrome आणि Edge मध्ये त्यासाठी आवाज Google किंवा Microsoft कडे पाठवला जातो; तुम्ही बोललेले काहीही FreeITSM ठेवत नाही.',
    'mic_blocked' => 'ब्राउझरला मायक्रोफोन वापरण्याची परवानगी नाही. अ‍ॅड्रेस बारमध्ये परवानगी द्या, मग पुन्हा प्रयत्न करा.',
    'error' => 'काहीतरी चुकले - पुन्हा प्रयत्न करा.',
    'not_on' => 'तुमच्यासाठी संवाद चालू केलेला नाही. प्रशासक तो सिस्टम -> संवाद अंतर्गत चालू करतो.',
    'call' => 'कॉल',
    'hang_up' => 'समाप्त',
    'call_hint' => 'लाइव्ह संभाषण सुरू करण्यासाठी फोन दाबा - मग फक्त बोला. तुम्ही मध्येच बोलू शकता.',
    'call_connecting' => 'जोडत आहे…',
    'call_on' => 'जोडले - फक्त बोला. कॉल बंद करण्यासाठी फोन पुन्हा दाबा.',
    'call_checking' => 'ते शोधत आहे…',
    'call_dropped' => 'कॉल संपला.',
    'call_limit' => 'आजची लाइव्ह मिनिटे संपली - कॉल संपला. टाइप करणे तरीही चालते.',
    'live_note' => 'लाइव्ह व्हॉइस: कॉल चालू असताना संभाषणाचा आवाज OpenAI कडे जातो. FreeITSM कोणतेही रेकॉर्डिंग किंवा ट्रान्सक्रिप्ट ठेवत नाही.',
    'example1' => 'माझ्या रांगेत काय आहे?',
    'example2' => 'काही भंग होण्याच्या बेतात आहे का?',
    'example3' => 'माझ्या मंजुरीची वाट काय पाहत आहे?',
    'example4' => 'कोणते प्रकल्प मार्गावरून घसरले आहेत?',
    'tool' => [
        'my_tickets' => 'तुमची तिकिटे',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'तिकीट',
        'my_approvals' => 'तुमच्या मंजुऱ्या',
        'open_incidents' => 'उघड्या घटना',
        'ticket_spike' => 'तिकिटांचे प्रमाण',
        'related_tickets' => 'संबंधित तिकिटे',
        'on_call' => 'ऑन कॉल कोण आहे',
        'service_status' => 'सेवा स्थिती',
        'recent_changes' => 'अलीकडील बदल',
        'asset_lookup' => 'मालमत्ता',
        'impact_of' => 'CMDB',
        'known_errors' => 'ज्ञात त्रुटी',
        'supplier_contact' => 'पुरवठादार',
        'morning_checks' => 'सकाळच्या तपासण्या',
        'search_knowledge' => 'ज्ञान',
        'read_article' => 'लेख',
        'list_projects' => 'प्रकल्प',
        'project_overview' => 'प्रकल्प',
        'project_raid' => 'RAID लॉग',
        'project_budget' => 'बजेट',
        'project_tasks' => 'प्रकल्प कार्ये',
        'project_dates' => 'प्रकल्प तारखा',
    ],
];
