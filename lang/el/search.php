<?php
/**
 * FreeITSM — search strings (el).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php el
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Αναζήτηση',
    'heading' => 'Αναζήτηση παντού',
    'placeholder' => 'Αναζήτηση σε αιτήματα, εργασίες, αλλαγές, γνωσιακή βάση…',
    'search' => 'Αναζήτηση',
    'hint' => 'in: after: before: company: · Το Ctrl-K λειτουργεί παντού',
    'hint_single' => 'in: after: before: · Το Ctrl-K λειτουργεί παντού',
    'help' => 'Βοήθεια',
    'all' => 'Όλα ({n})',
    'all_groups' => 'Όλα',
    'group_count' => '{group} ({n})',
    'see_all' => 'Προβολή όλων ({n})',
    'more' => 'Περισσότερα',
    'after_chip' => 'Μετά από {date}',
    'before_chip' => 'Πριν από {date}',
    'company_chip' => 'Εταιρεία',
    'after_pick' => 'Μετά',
    'before_pick' => 'Πριν',
    'company_named' => 'Εταιρεία: {name}',
    'remove' => 'Αφαίρεση',
    'groups' => [
        'tickets' => 'Αιτήματα',
        'tasks' => 'Εργασίες',
        'changes' => 'Αλλαγές',
        'problems' => 'Προβλήματα',
        'contracts' => 'Συμβάσεις',
        'projects' => 'Έργα',
        'knowledge' => 'Γνωσιακή βάση',
        'documents' => 'Έγγραφα',
    ],
    'created' => 'Δημιουργήθηκε {date}',
    'internal_note' => 'Εσωτερική σημείωση',
    'searching' => 'Αναζήτηση…',
    'none' => 'Δεν βρέθηκε τίποτα. Δοκιμάστε λιγότερες ή διαφορετικές λέξεις, ή αφαιρέστε ένα φίλτρο.',
    'type_something' => 'Πληκτρολογήστε κάτι για αναζήτηση.',
    'not_ready' => 'Το ευρετήριο αναζήτησης δεν είναι ακόμη διαθέσιμο. Ζητήστε από έναν διαχειριστή να ελέγξει το Σύστημα → Αναζήτηση.',
    'not_ready_admin' => 'Το ευρετήριο αναζήτησης δεν είναι ακόμη διαθέσιμο. Εκτελέστε την Επαλήθευση βάσης δεδομένων και μετά κάντε αναδόμηση στο Σύστημα → Αναζήτηση.',
    'rebuild_needed' => 'Εργασίες, αλλαγές, προβλήματα, συμβάσεις και έργα που δημιουργήθηκαν πριν ενεργοποιηθεί η Καθολική αναζήτηση δεν βρίσκονται μέχρι να γίνει αναδόμηση του ευρετηρίου στο Σύστημα → Αναζήτηση.',
    'too_short' => 'Το "{words}" είναι πολύ σύντομο για αναζήτηση. Οι λέξεις χρειάζονται τουλάχιστον {n} γράμματα.',
    'no_usable_terms' => 'Προσθέστε τουλάχιστον μία λέξη για αναζήτηση: τα φίλτρα μόνα τους δεν κάνουν αναζήτηση.',
    'unknown_module' => 'Στο "{name}" δεν μπορείτε να κάνετε αναζήτηση· αγνοήθηκε.',
    'bad_date' => 'Το "{value}" δεν είναι ημερομηνία· χρησιμοποιήστε YYYY-MM-DD. Αγνοήθηκε.',
    'company_not_found' => 'Καμία εταιρεία στην οποία έχετε πρόσβαση δεν έχει αυτό το όνομα.',
    'failed' => 'Η αναζήτηση δεν μπόρεσε να εκτελεστεί. Δοκιμάστε ξανά.',
    'pick_group' => 'Αναζήτηση σε…',
    'pick_company' => 'Εταιρεία…',
    'pick_date' => 'Επιλέξτε ημερομηνία',
];
