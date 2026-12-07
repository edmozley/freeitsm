<?php
/**
 * FreeITSM — search strings (gu).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php gu
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'શોધ',
    'heading' => 'બધે શોધો',
    'placeholder' => 'ટિકિટ્સ, કાર્યો, ફેરફારો, જ્ઞાન શોધો…',
    'search' => 'શોધો',
    'hint' => 'in: after: before: company: · Ctrl-K બધે કામ કરે છે',
    'hint_single' => 'in: after: before: · Ctrl-K બધે કામ કરે છે',
    'help' => 'મદદ',
    'all' => 'બધા ({n})',
    'all_groups' => 'બધા',
    'group_count' => '{group} ({n})',
    'see_all' => 'બધા જુઓ ({n})',
    'more' => 'વધુ',
    'after_chip' => '{date} પછી',
    'before_chip' => '{date} પહેલાં',
    'company_chip' => 'કંપની',
    'after_pick' => 'પછી',
    'before_pick' => 'પહેલાં',
    'company_named' => 'કંપની: {name}',
    'remove' => 'દૂર કરો',
    'groups' => [
        'tickets' => 'ટિકિટ્સ',
        'tasks' => 'કાર્યો',
        'changes' => 'ફેરફારો',
        'problems' => 'સમસ્યાઓ',
        'contracts' => 'કરારો',
        'projects' => 'પ્રોજેક્ટ્સ',
        'knowledge' => 'જ્ઞાન',
        'documents' => 'દસ્તાવેજો',
    ],
    'created' => '{date} એ બનાવ્યું',
    'internal_note' => 'આંતરિક નોંધ',
    'searching' => 'શોધી રહ્યા છીએ…',
    'none' => 'કંઈ મળ્યું નહીં. ઓછા કે અલગ શબ્દો અજમાવો, અથવા કોઈ ફિલ્ટર દૂર કરો.',
    'type_something' => 'શોધવા માટે કંઈક લખો.',
    'not_ready' => 'Search ઇન્ડેક્સ હજુ ઉપલબ્ધ નથી. કોઈ એડમિનિસ્ટ્રેટરને System → Search જોવા કહો.',
    'not_ready_admin' => 'Search ઇન્ડેક્સ હજુ ઉપલબ્ધ નથી. Database Verification ચલાવો, પછી System → Search માં તેને rebuild કરો.',
    'rebuild_needed' => 'ગ્લોબલ શોધ ચાલુ થયા પહેલાં બનાવેલાં કાર્યો, ફેરફારો, સમસ્યાઓ, કરારો અને પ્રોજેક્ટ્સ System → Search માં ઇન્ડેક્સ rebuild ન થાય ત્યાં સુધી મળતાં નથી.',
    'too_short' => '"{words}" શોધવા માટે ખૂબ ટૂંકું છે. શબ્દોમાં ઓછામાં ઓછા {n} અક્ષર હોવા જોઈએ.',
    'no_usable_terms' => 'શોધવા માટે ઓછામાં ઓછો એક શબ્દ ઉમેરો: ફક્ત ફિલ્ટરથી શોધ થતી નથી.',
    'unknown_module' => '"{name}" માં તમે શોધી શકતા નથી; તેને અવગણવામાં આવ્યું.',
    'bad_date' => '"{value}" તારીખ નથી; YYYY-MM-DD વાપરો. તેને અવગણવામાં આવ્યું.',
    'company_not_found' => 'તમે એક્સેસ કરી શકો એવી કોઈ કંપનીનું આ નામ નથી.',
    'failed' => 'શોધ ચલાવી શકાઈ નહીં. ફરી પ્રયાસ કરો.',
    'pick_group' => 'આમાં શોધો…',
    'pick_company' => 'કંપની…',
    'pick_date' => 'તારીખ પસંદ કરો',
];
