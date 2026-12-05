<?php
/**
 * FreeITSM — talk strings (gu).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php gu
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'વાતચીત',
    'button' => 'વાતચીત - FreeITSM ને પૂછો',
    'intro' => 'તમે જે કંઈ સંભાળો છો તેના વિશે પૂછો - તમારી કતાર, શું SLA તોડવાની અણી પર છે, કોઈ ટિકિટ, શું તમારી મંજૂરીની રાહ જુએ છે, પ્રોજેક્ટ્સ, ફેરફારો, કોણ ઓન-કૉલ છે. બોલો અથવા ટાઈપ કરો.',
    'readonly' => 'વાતચીત ફક્ત વાંચી શકે છે - તે કંઈ બદલી શકતી નથી. જવાબો તમે FreeITSM માં જે જોઈ શકો તેમાંથી આવે છે.',
    'greeting' => 'નમસ્તે {name} - તમે શું જાણવા માગો છો?',
    'placeholder' => 'પ્રશ્ન પૂછો…',
    'send' => 'મોકલો',
    'speak' => 'બોલો',
    'stop' => 'રોકો',
    'listening' => 'સાંભળી રહ્યું છે…',
    'thinking' => 'તપાસી રહ્યું છે…',
    'clear' => 'સાફ',
    'read_aloud' => 'જવાબો મોટેથી વાંચો',
    'hands_free' => 'હેન્ડ્સ-ફ્રી: દરેક જવાબ પછી ફરી સાંભળો',
    'checked' => 'તપાસ્યું: {tools}',
    'open_ticket' => '{number} ખોલો',
    'no_speech' => 'આ બ્રાઉઝર બોલીને લખાણમાં ફેરવી શકતું નથી - તેના બદલે ટાઈપ કરો. Chrome, Edge અને Safari કરી શકે છે.',
    'speech_note' => 'તમારું બ્રાઉઝર તમે જે બોલો તેને લખાણમાં ફેરવે છે. Chrome અને Edge માં તે માટે અવાજ Google અથવા Microsoft ને મોકલાય છે; તમે જે બોલો તેમાંનું કંઈ FreeITSM રાખતું નથી.',
    'mic_blocked' => 'બ્રાઉઝરને માઇક્રોફોન વાપરવાની મંજૂરી નથી. એડ્રેસ બારમાં તેની મંજૂરી આપો, પછી ફરી પ્રયાસ કરો.',
    'error' => 'કંઈક ખોટું થયું - ફરી પ્રયાસ કરો.',
    'not_on' => 'વાતચીત તમારા માટે ચાલુ નથી. એડમિનિસ્ટ્રેટર તેને સિસ્ટમ -> વાતચીત માં ચાલુ કરે છે.',
    'call' => 'કૉલ',
    'hang_up' => 'સમાપ્ત',
    'call_hint' => 'લાઇવ વાર્તાલાપ શરૂ કરવા ફોન દબાવો - પછી બસ બોલો. તમે તેને વચ્ચે અટકાવી શકો છો.',
    'call_connecting' => 'જોડાઈ રહ્યું છે…',
    'call_on' => 'જોડાયું - બસ બોલો. કૉલ કાપવા ફરી ફોન દબાવો.',
    'call_checking' => 'તે શોધી રહ્યું છે…',
    'call_dropped' => 'કૉલ સમાપ્ત થયો.',
    'call_limit' => 'આજની લાઇવ મિનિટ પૂરી થઈ ગઈ - કૉલ સમાપ્ત થયો. ટાઈપિંગ હજુ કામ કરે છે.',
    'live_note' => 'લાઇવ વૉઇસ: કૉલ ખુલ્લો હોય ત્યારે વાર્તાલાપનો અવાજ OpenAI ને જાય છે. FreeITSM કોઈ રેકોર્ડિંગ કે ટ્રાન્સક્રિપ્ટ રાખતું નથી.',
    'example1' => 'મારી કતારમાં શું છે?',
    'example2' => 'શું કંઈ SLA તોડવાની અણી પર છે?',
    'example3' => 'મારી મંજૂરીની રાહ શું જુએ છે?',
    'example4' => 'કયા પ્રોજેક્ટ્સ પાટા પરથી ઉતર્યા છે?',
    'tool' => [
        'my_tickets' => 'તમારી ટિકિટો',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'ટિકિટ',
        'my_approvals' => 'તમારી મંજૂરીઓ',
        'open_incidents' => 'ખુલ્લી ઘટનાઓ',
        'ticket_spike' => 'ટિકિટોનું પ્રમાણ',
        'related_tickets' => 'સંબંધિત ટિકિટો',
        'on_call' => 'કોણ ઓન-કૉલ છે',
        'service_status' => 'સેવા સ્થિતિ',
        'recent_changes' => 'તાજેતરના ફેરફારો',
        'asset_lookup' => 'સંપત્તિઓ',
        'impact_of' => 'CMDB',
        'known_errors' => 'જાણીતી ભૂલો',
        'supplier_contact' => 'સપ્લાયર્સ',
        'morning_checks' => 'સવારની તપાસ',
        'search_knowledge' => 'જ્ઞાન',
        'read_article' => 'લેખ',
        'list_projects' => 'પ્રોજેક્ટ્સ',
        'project_overview' => 'પ્રોજેક્ટ',
        'project_raid' => 'RAID લોગ',
        'project_budget' => 'બજેટ',
        'project_tasks' => 'પ્રોજેક્ટ કાર્યો',
        'project_dates' => 'પ્રોજેક્ટ તારીખો',
    ],
];
