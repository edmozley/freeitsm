<?php
/**
 * FreeITSM — talk strings (ml).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ml
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'സംസാരം',
    'button' => 'സംസാരം - FreeITSM-നോട് ചോദിക്കുക',
    'intro' => 'നിങ്ങൾ നോക്കുന്ന എന്തിനെക്കുറിച്ചും ചോദിക്കുക - നിങ്ങളുടെ ക്യൂ, ലംഘനത്തിന്റെ വക്കിലുള്ളത്, ഒരു ടിക്കറ്റ്, നിങ്ങളുടെ അനുമതിക്കായി കാത്തിരിക്കുന്നത്, പ്രോജക്റ്റുകൾ, മാറ്റങ്ങൾ, ആരാണ് ഓൺ കോൾ. സംസാരിക്കുകയോ ടൈപ്പ് ചെയ്യുകയോ ചെയ്യുക.',
    'readonly' => 'സംസാരത്തിന് വായിക്കാൻ മാത്രമേ കഴിയൂ - അതിന് ഒന്നും മാറ്റാൻ കഴിയില്ല. FreeITSM-ൽ നിങ്ങൾക്ക് കാണാൻ കഴിയുന്നതിൽ നിന്നാണ് ഉത്തരങ്ങൾ.',
    'greeting' => 'ഹായ് {name} - നിങ്ങൾക്ക് എന്താണ് അറിയേണ്ടത്?',
    'placeholder' => 'ഒരു ചോദ്യം ചോദിക്കുക…',
    'send' => 'അയയ്ക്കുക',
    'speak' => 'സംസാരിക്കുക',
    'stop' => 'നിർത്തുക',
    'listening' => 'കേൾക്കുന്നു…',
    'thinking' => 'പരിശോധിക്കുന്നു…',
    'clear' => 'മായ്ക്കുക',
    'read_aloud' => 'ഉത്തരങ്ങൾ ഉറക്കെ വായിക്കുക',
    'hands_free' => 'ഹാൻഡ്സ്-ഫ്രീ: ഓരോ ഉത്തരത്തിന് ശേഷവും വീണ്ടും കേൾക്കുക',
    'checked' => 'പരിശോധിച്ചത്: {tools}',
    'open_ticket' => '{number} തുറക്കുക',
    'no_speech' => 'ഈ ബ്രൗസറിന് സംഭാഷണം വാചകമാക്കാൻ കഴിയില്ല - പകരം ടൈപ്പ് ചെയ്യുക. Chrome, Edge, Safari എന്നിവയ്ക്ക് കഴിയും.',
    'speech_note' => 'നിങ്ങൾ പറയുന്നത് നിങ്ങളുടെ ബ്രൗസർ വാചകമാക്കുന്നു. Chrome-ലും Edge-ലും അതിനായി ശബ്ദം Google-നോ Microsoft-നോ അയയ്ക്കുന്നു; നിങ്ങൾ പറയുന്ന ഒന്നും FreeITSM സൂക്ഷിക്കുന്നില്ല.',
    'mic_blocked' => 'മൈക്രോഫോൺ ഉപയോഗിക്കാൻ ബ്രൗസറിന് അനുമതിയില്ല. വിലാസ ബാറിൽ അത് അനുവദിച്ച്, വീണ്ടും ശ്രമിക്കുക.',
    'error' => 'എന്തോ കുഴപ്പം സംഭവിച്ചു - വീണ്ടും ശ്രമിക്കുക.',
    'not_on' => 'നിങ്ങൾക്കായി സംസാരം ഓണാക്കിയിട്ടില്ല. ഒരു അഡ്മിനിസ്ട്രേറ്റർ സിസ്റ്റം -> സംസാരം എന്നതിൽ ഇത് ഓണാക്കുന്നു.',
    'example1' => 'എന്റെ ക്യൂവിൽ എന്തുണ്ട്?',
    'example2' => 'എന്തെങ്കിലും ലംഘനത്തിന്റെ വക്കിലാണോ?',
    'example3' => 'എന്റെ അനുമതിക്കായി എന്താണ് കാത്തിരിക്കുന്നത്?',
    'example4' => 'ഏതൊക്കെ പ്രോജക്റ്റുകളാണ് വഴിതെറ്റിയത്?',
    'tool' => [
        'my_tickets' => 'നിങ്ങളുടെ ടിക്കറ്റുകൾ',
        'sla_watch' => 'SLA-കൾ',
        'ticket_summary' => 'ടിക്കറ്റ്',
        'my_approvals' => 'നിങ്ങളുടെ അനുമതികൾ',
        'open_incidents' => 'തുറന്ന സംഭവങ്ങൾ',
        'ticket_spike' => 'ടിക്കറ്റ് അളവുകൾ',
        'related_tickets' => 'ബന്ധപ്പെട്ട ടിക്കറ്റുകൾ',
        'on_call' => 'ആരാണ് ഓൺ കോൾ',
        'service_status' => 'സേവന നില',
        'recent_changes' => 'സമീപകാല മാറ്റങ്ങൾ',
        'asset_lookup' => 'ആസ്തികൾ',
        'impact_of' => 'CMDB',
        'known_errors' => 'അറിയപ്പെടുന്ന പിശകുകൾ',
        'supplier_contact' => 'വിതരണക്കാർ',
        'morning_checks' => 'പ്രഭാത പരിശോധനകൾ',
        'search_knowledge' => 'അറിവ്',
        'list_projects' => 'പ്രോജക്റ്റുകൾ',
        'project_overview' => 'പ്രോജക്റ്റ്',
        'project_raid' => 'RAID ലോഗ്',
        'project_budget' => 'ബജറ്റ്',
        'project_tasks' => 'പ്രോജക്റ്റ് ജോലികൾ',
        'project_dates' => 'പ്രോജക്റ്റ് തീയതികൾ',
    ],
];
