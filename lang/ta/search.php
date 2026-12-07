<?php
/**
 * FreeITSM — search strings (ta).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ta
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'தேடல்',
    'heading' => 'எல்லாவற்றிலும் தேடு',
    'placeholder' => 'டிக்கெட்டுகள், பணிகள், மாற்றங்கள், அறிவுத்தளம் ஆகியவற்றில் தேடு…',
    'search' => 'தேடு',
    'hint' => 'in: after: before: company: · Ctrl-K எல்லா இடத்திலும் வேலை செய்யும்',
    'hint_single' => 'in: after: before: · Ctrl-K எல்லா இடத்திலும் வேலை செய்யும்',
    'help' => 'உதவி',
    'all' => 'அனைத்தும் ({n})',
    'all_groups' => 'அனைத்தும்',
    'group_count' => '{group} ({n})',
    'see_all' => 'அனைத்தையும் காண்க ({n})',
    'more' => 'மேலும்',
    'after_chip' => '{date}க்குப் பிறகு',
    'before_chip' => '{date}க்கு முன்',
    'company_chip' => 'நிறுவனம்',
    'after_pick' => 'பிறகு',
    'before_pick' => 'முன்',
    'company_named' => 'நிறுவனம்: {name}',
    'remove' => 'அகற்று',
    'groups' => [
        'tickets' => 'டிக்கெட்டுகள்',
        'tasks' => 'பணிகள்',
        'changes' => 'மாற்றங்கள்',
        'problems' => 'பிரச்சினைகள்',
        'contracts' => 'ஒப்பந்தங்கள்',
        'projects' => 'திட்டங்கள்',
        'knowledge' => 'அறிவுத்தளம்',
        'documents' => 'ஆவணங்கள்',
    ],
    'created' => '{date} அன்று உருவாக்கப்பட்டது',
    'internal_note' => 'உள் குறிப்பு',
    'searching' => 'தேடுகிறது…',
    'none' => 'எதுவும் பொருந்தவில்லை. குறைவான அல்லது வேறு சொற்களை முயலுங்கள், அல்லது ஒரு வடிகட்டியை அகற்றுங்கள்.',
    'type_something' => 'தேட ஏதாவது தட்டச்சு செய்யுங்கள்.',
    'not_ready' => 'தேடல் இன்டெக்ஸ் இன்னும் கிடைக்கவில்லை. System → Search ஐப் பார்க்கும்படி ஒரு நிர்வாகியிடம் கேளுங்கள்.',
    'not_ready_admin' => 'தேடல் இன்டெக்ஸ் இன்னும் கிடைக்கவில்லை. Database Verification-ஐ இயக்கி, பிறகு System → Search இல் அதை மீண்டும் உருவாக்குங்கள்.',
    'rebuild_needed' => 'உலகளாவிய தேடல் இயக்கப்படுவதற்கு முன் உருவாக்கப்பட்ட பணிகள், மாற்றங்கள், பிரச்சினைகள், ஒப்பந்தங்கள், திட்டங்கள் ஆகியவை System → Search இல் இன்டெக்ஸ் மீண்டும் உருவாக்கப்படும் வரை கண்டறியப்படாது.',
    'too_short' => '"{words}" தேடுவதற்கு மிகவும் குறுகியது. சொற்களில் குறைந்தது {n} எழுத்துகள் தேவை.',
    'no_usable_terms' => 'தேட குறைந்தது ஒரு சொல்லைச் சேருங்கள்: வடிகட்டிகள் மட்டும் தேடாது.',
    'unknown_module' => '"{name}" இல் நீங்கள் தேட முடியாது; அது புறக்கணிக்கப்பட்டது.',
    'bad_date' => '"{value}" ஒரு தேதி அல்ல; YYYY-MM-DD ஐப் பயன்படுத்துங்கள். இது புறக்கணிக்கப்பட்டது.',
    'company_not_found' => 'நீங்கள் அணுகக்கூடிய எந்த நிறுவனத்துக்கும் இந்தப் பெயர் இல்லை.',
    'failed' => 'தேடலை இயக்க முடியவில்லை. மீண்டும் முயலுங்கள்.',
    'pick_group' => 'இதில் தேடு…',
    'pick_company' => 'நிறுவனம்…',
    'pick_date' => 'ஒரு தேதியைத் தேர்ந்தெடுங்கள்',
];
