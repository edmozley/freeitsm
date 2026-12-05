<?php
/**
 * FreeITSM — talk strings (hi).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php hi
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'बातचीत',
    'button' => 'बातचीत - FreeITSM से पूछें',
    'intro' => 'जो कुछ भी आप संभालते हैं उसके बारे में पूछें - आपकी कतार, क्या SLA तोड़ने वाला है, कोई टिकट, क्या आपके अनुमोदन की प्रतीक्षा में है, प्रोजेक्ट, परिवर्तन, कौन ऑन-कॉल है। बोलें या टाइप करें।',
    'readonly' => 'बातचीत केवल पढ़ सकती है - यह कुछ नहीं बदल सकती। जवाब उसी से आते हैं जो आप FreeITSM में देख सकते हैं।',
    'greeting' => 'नमस्ते {name} - आप क्या जानना चाहेंगे?',
    'placeholder' => 'प्रश्न पूछें…',
    'send' => 'भेजें',
    'speak' => 'बोलें',
    'stop' => 'रोकें',
    'listening' => 'सुन रहा है…',
    'thinking' => 'जाँच हो रही है…',
    'clear' => 'साफ़',
    'read_aloud' => 'जवाब ज़ोर से पढ़ें',
    'hands_free' => 'हैंड्स-फ़्री: हर जवाब के बाद फिर से सुनें',
    'checked' => 'जाँचा गया: {tools}',
    'open_ticket' => '{number} खोलें',
    'no_speech' => 'यह ब्राउज़र बोली को टेक्स्ट में नहीं बदल सकता - इसके बजाय टाइप करें। Chrome, Edge और Safari ऐसा कर सकते हैं।',
    'speech_note' => 'आपका ब्राउज़र आपकी बात को टेक्स्ट में बदलता है। Chrome और Edge में इसके लिए आवाज़ Google या Microsoft को भेजी जाती है; आप जो कहते हैं उसमें से कुछ भी FreeITSM नहीं रखता।',
    'mic_blocked' => 'ब्राउज़र को माइक्रोफ़ोन इस्तेमाल करने की अनुमति नहीं है। एड्रेस बार में इसकी अनुमति दें, फिर से कोशिश करें।',
    'error' => 'कुछ गड़बड़ हो गई - फिर से कोशिश करें।',
    'not_on' => 'बातचीत आपके लिए चालू नहीं है। कोई व्यवस्थापक इसे सिस्टम -> बातचीत में चालू करता है।',
    'example1' => 'मेरी कतार में क्या है?',
    'example2' => 'क्या कुछ SLA तोड़ने वाला है?',
    'example3' => 'मेरे अनुमोदन की प्रतीक्षा में क्या है?',
    'example4' => 'कौन-से प्रोजेक्ट पटरी से उतरे हैं?',
    'tool' => [
        'my_tickets' => 'आपके टिकट',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'टिकट',
        'my_approvals' => 'आपके अनुमोदन',
        'open_incidents' => 'खुली घटनाएँ',
        'ticket_spike' => 'टिकटों की संख्या',
        'related_tickets' => 'संबंधित टिकट',
        'on_call' => 'कौन ऑन-कॉल है',
        'service_status' => 'सेवा स्थिति',
        'recent_changes' => 'हाल के परिवर्तन',
        'asset_lookup' => 'संपत्तियाँ',
        'impact_of' => 'CMDB',
        'known_errors' => 'ज्ञात त्रुटियाँ',
        'supplier_contact' => 'आपूर्तिकर्ता',
        'morning_checks' => 'सुबह की जाँच',
        'search_knowledge' => 'ज्ञान',
        'list_projects' => 'प्रोजेक्ट',
        'project_overview' => 'प्रोजेक्ट',
        'project_raid' => 'RAID लॉग',
        'project_budget' => 'बजट',
        'project_tasks' => 'प्रोजेक्ट कार्य',
        'project_dates' => 'प्रोजेक्ट की तिथियाँ',
    ],
];
