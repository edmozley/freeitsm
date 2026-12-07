<?php
/**
 * FreeITSM — search strings (ml).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ml
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'തിരയുക',
    'heading' => 'എല്ലായിടത്തും തിരയുക',
    'placeholder' => 'ടിക്കറ്റുകൾ, ജോലികൾ, മാറ്റങ്ങൾ, അറിവ് തിരയുക…',
    'search' => 'തിരയുക',
    'hint' => 'in: after: before: company: · Ctrl-K എല്ലായിടത്തും പ്രവർത്തിക്കും',
    'hint_single' => 'in: after: before: · Ctrl-K എല്ലായിടത്തും പ്രവർത്തിക്കും',
    'help' => 'സഹായം',
    'all' => 'എല്ലാം ({n})',
    'all_groups' => 'എല്ലാം',
    'group_count' => '{group} ({n})',
    'see_all' => 'എല്ലാം കാണുക ({n})',
    'more' => 'കൂടുതൽ',
    'after_chip' => '{date}-ന് ശേഷം',
    'before_chip' => '{date}-ന് മുമ്പ്',
    'company_chip' => 'കമ്പനി',
    'after_pick' => 'ശേഷം',
    'before_pick' => 'മുമ്പ്',
    'company_named' => 'കമ്പനി: {name}',
    'remove' => 'നീക്കം ചെയ്യുക',
    'groups' => [
        'tickets' => 'ടിക്കറ്റുകൾ',
        'tasks' => 'ജോലികൾ',
        'changes' => 'മാറ്റങ്ങൾ',
        'problems' => 'പ്രശ്നങ്ങൾ',
        'contracts' => 'കരാറുകൾ',
        'projects' => 'പ്രോജക്റ്റുകൾ',
        'knowledge' => 'അറിവ്',
        'documents' => 'പ്രമാണങ്ങൾ',
    ],
    'created' => '{date}-ന് സൃഷ്ടിച്ചു',
    'internal_note' => 'ആന്തരിക കുറിപ്പ്',
    'searching' => 'തിരയുന്നു…',
    'none' => 'ഒന്നും പൊരുത്തപ്പെട്ടില്ല. കുറച്ചോ വ്യത്യസ്തമോ ആയ വാക്കുകൾ ശ്രമിക്കുക, അല്ലെങ്കിൽ ഒരു ഫിൽട്ടർ നീക്കം ചെയ്യുക.',
    'type_something' => 'തിരയാൻ എന്തെങ്കിലും ടൈപ്പ് ചെയ്യുക.',
    'not_ready' => 'സെർച്ച് ഇൻഡെക്സ് ഇതുവരെ ലഭ്യമല്ല. System → Search പരിശോധിക്കാൻ ഒരു അഡ്മിനിസ്ട്രേറ്ററോട് ആവശ്യപ്പെടുക.',
    'not_ready_admin' => 'സെർച്ച് ഇൻഡെക്സ് ഇതുവരെ ലഭ്യമല്ല. Database Verification പ്രവർത്തിപ്പിക്കുക, തുടർന്ന് System → Search-ൽ അത് റീബിൽഡ് ചെയ്യുക.',
    'rebuild_needed' => 'ഗ്ലോബൽ സെർച്ച് ഓണാക്കുന്നതിന് മുമ്പ് സൃഷ്ടിച്ച ജോലികൾ, മാറ്റങ്ങൾ, പ്രശ്നങ്ങൾ, കരാറുകൾ, പ്രോജക്റ്റുകൾ എന്നിവ System → Search-ൽ ഇൻഡെക്സ് റീബിൽഡ് ചെയ്യുന്നതുവരെ കണ്ടെത്തില്ല.',
    'too_short' => '"{words}" തിരയാൻ വളരെ ചെറുതാണ്. വാക്കുകൾക്ക് കുറഞ്ഞത് {n} അക്ഷരങ്ങൾ വേണം.',
    'no_usable_terms' => 'തിരയാൻ കുറഞ്ഞത് ഒരു വാക്കെങ്കിലും ചേർക്കുക: ഫിൽട്ടറുകൾ മാത്രം കൊണ്ട് തിരയൽ നടക്കില്ല.',
    'unknown_module' => '"{name}"-ൽ നിങ്ങൾക്ക് തിരയാനാവില്ല; അത് അവഗണിച്ചു.',
    'bad_date' => '"{value}" ഒരു തീയതിയല്ല; YYYY-MM-DD ഉപയോഗിക്കുക. ഇത് അവഗണിച്ചു.',
    'company_not_found' => 'നിങ്ങൾക്ക് ആക്സസ് ഉള്ള ഒരു കമ്പനിക്കും ഈ പേരില്ല.',
    'failed' => 'തിരയൽ നടത്താനായില്ല. വീണ്ടും ശ്രമിക്കുക.',
    'pick_group' => 'ഇതിൽ തിരയുക…',
    'pick_company' => 'കമ്പനി…',
    'pick_date' => 'ഒരു തീയതി തിരഞ്ഞെടുക്കുക',
];
