<?php
/**
 * FreeITSM — talk strings (el).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php el
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Συνομιλία',
    'button' => 'Συνομιλία - ρωτήστε το FreeITSM',
    'intro' => 'Ρωτήστε για οτιδήποτε φροντίζετε - την ουρά σας, τι κινδυνεύει να παραβιάσει το SLA, ένα αίτημα, τι περιμένει την έγκρισή σας, έργα, αλλαγές, ποιος έχει εφημερία. Μιλήστε ή πληκτρολογήστε.',
    'readonly' => 'Η Συνομιλία μπορεί μόνο να διαβάζει - δεν μπορεί να αλλάξει τίποτα. Οι απαντήσεις προέρχονται από ό,τι μπορείτε να δείτε στο FreeITSM.',
    'greeting' => 'Γεια σας {name} - τι θα θέλατε να μάθετε;',
    'placeholder' => 'Κάντε μια ερώτηση…',
    'send' => 'Αποστολή',
    'speak' => 'Μιλήστε',
    'stop' => 'Διακοπή',
    'listening' => 'Ακούω…',
    'thinking' => 'Έλεγχος…',
    'clear' => 'Καθαρισμός',
    'read_aloud' => 'Ανάγνωση απαντήσεων φωναχτά',
    'hands_free' => 'Χωρίς χέρια: ακρόαση ξανά μετά από κάθε απάντηση',
    'checked' => 'Ελέγχθηκαν: {tools}',
    'open_ticket' => 'Άνοιγμα {number}',
    'no_speech' => 'Αυτό το πρόγραμμα περιήγησης δεν μπορεί να μετατρέψει την ομιλία σε κείμενο - πληκτρολογήστε. Το Chrome, το Edge και το Safari μπορούν.',
    'speech_note' => 'Το πρόγραμμα περιήγησής σας μετατρέπει ό,τι λέτε σε κείμενο. Στο Chrome και στο Edge ο ήχος στέλνεται στη Google ή στη Microsoft γι\' αυτό· το FreeITSM δεν κρατά τίποτα από ό,τι λέτε.',
    'mic_blocked' => 'Το πρόγραμμα περιήγησης δεν έχει άδεια να χρησιμοποιήσει το μικρόφωνο. Επιτρέψτε το στη γραμμή διευθύνσεων και δοκιμάστε ξανά.',
    'error' => 'Κάτι πήγε στραβά - δοκιμάστε ξανά.',
    'not_on' => 'Η Συνομιλία δεν είναι ενεργή για εσάς. Ένας διαχειριστής την ενεργοποιεί στο Σύστημα -> Συνομιλία.',
    'call' => 'Κλήση',
    'hang_up' => 'Τέλος',
    'call_hint' => 'Πατήστε το τηλέφωνο για να ξεκινήσετε μια ζωντανή κουβέντα - και μετά απλώς μιλήστε. Μπορείτε να τη διακόψετε.',
    'call_connecting' => 'Σύνδεση…',
    'call_on' => 'Συνδέθηκε - απλώς μιλήστε. Πατήστε ξανά το τηλέφωνο για να κλείσετε.',
    'call_checking' => 'Γίνεται αναζήτηση…',
    'call_dropped' => 'Η κλήση τερματίστηκε.',
    'call_limit' => 'Τα σημερινά ζωντανά λεπτά εξαντλήθηκαν - η κλήση τερματίστηκε. Η πληκτρολόγηση εξακολουθεί να λειτουργεί.',
    'live_note' => 'Ζωντανή φωνή: όσο είναι ανοιχτή μια κλήση, ο ήχος της κουβέντας πηγαίνει στο OpenAI. Το FreeITSM δεν κρατά ηχογράφηση ούτε απομαγνητοφώνηση.',
    'example1' => 'Τι υπάρχει στην ουρά μου;',
    'example2' => 'Κινδυνεύει κάτι να παραβιάσει το SLA;',
    'example3' => 'Τι περιμένει την έγκρισή μου;',
    'example4' => 'Ποια έργα έχουν ξεφύγει;',
    'tool' => [
        'my_tickets' => 'τα αιτήματά σας',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'το αίτημα',
        'my_approvals' => 'οι εγκρίσεις σας',
        'open_incidents' => 'ανοιχτά συμβάντα',
        'ticket_spike' => 'όγκοι αιτημάτων',
        'related_tickets' => 'σχετικά αιτήματα',
        'on_call' => 'ποιος έχει εφημερία',
        'service_status' => 'κατάσταση υπηρεσιών',
        'recent_changes' => 'πρόσφατες αλλαγές',
        'asset_lookup' => 'πάγια',
        'impact_of' => 'η CMDB',
        'known_errors' => 'γνωστά σφάλματα',
        'supplier_contact' => 'προμηθευτές',
        'morning_checks' => 'πρωινοί έλεγχοι',
        'search_knowledge' => 'Γνωσιακή βάση',
        'read_article' => 'το άρθρο',
        'list_projects' => 'έργα',
        'project_overview' => 'το έργο',
        'project_raid' => 'το αρχείο RAID',
        'project_budget' => 'ο προϋπολογισμός',
        'project_tasks' => 'εργασίες έργου',
        'project_dates' => 'ημερομηνίες έργου',
    ],
];
