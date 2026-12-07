<?php
/**
 * FreeITSM — search strings (uk).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php uk
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Пошук',
    'heading' => 'Шукати всюди',
    'placeholder' => 'Пошук у заявках, завданнях, змінах, знаннях…',
    'search' => 'Шукати',
    'hint' => 'in: after: before: company: · Ctrl-K працює всюди',
    'hint_single' => 'in: after: before: · Ctrl-K працює всюди',
    'help' => 'Довідка',
    'all' => 'Усі ({n})',
    'all_groups' => 'Усі',
    'group_count' => '{group} ({n})',
    'see_all' => 'Показати всі ({n})',
    'more' => 'Більше',
    'after_chip' => 'Після {date}',
    'before_chip' => 'До {date}',
    'company_chip' => 'Компанія',
    'after_pick' => 'Після',
    'before_pick' => 'До',
    'company_named' => 'Компанія: {name}',
    'remove' => 'Видалити',
    'groups' => [
        'tickets' => 'Заявки',
        'tasks' => 'Завдання',
        'changes' => 'Зміни',
        'problems' => 'Проблеми',
        'contracts' => 'Контракти',
        'projects' => 'Проєкти',
        'knowledge' => 'Знання',
        'documents' => 'Документи',
    ],
    'created' => 'Створено {date}',
    'internal_note' => 'Внутрішня нотатка',
    'searching' => 'Триває пошук…',
    'none' => 'Нічого не знайдено. Спробуйте менше слів або інші слова чи приберіть фільтр.',
    'type_something' => 'Введіть, що потрібно знайти.',
    'not_ready' => 'Пошуковий індекс ще недоступний. Попросіть адміністратора перевірити System → Пошук.',
    'not_ready_admin' => 'Пошуковий індекс ще недоступний. Запустіть Перевірку бази даних, а тоді перебудуйте його в System → Пошук.',
    'rebuild_needed' => 'Завдання, зміни, проблеми, контракти й проєкти, створені до ввімкнення глобального пошуку, не знаходяться, доки індекс не буде перебудовано в System → Пошук.',
    'too_short' => '«{words}» - закоротко для пошуку. Мінімум літер у слові: {n}.',
    'no_usable_terms' => 'Додайте хоча б одне слово для пошуку: самі фільтри не виконують пошук.',
    'unknown_module' => 'У «{name}» шукати не можна; значення пропущено.',
    'bad_date' => '«{value}» - це не дата; використовуйте YYYY-MM-DD. Значення пропущено.',
    'company_not_found' => 'Немає доступної вам компанії з такою назвою.',
    'failed' => 'Не вдалося виконати пошук. Спробуйте ще раз.',
    'pick_group' => 'Шукати в…',
    'pick_company' => 'Компанія…',
    'pick_date' => 'Виберіть дату',
];
