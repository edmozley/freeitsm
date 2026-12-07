<?php
/**
 * FreeITSM — search strings (ru).
 *
 * Keys mirror lang/en/search.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ru
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Поиск',
    'heading' => 'Искать везде',
    'placeholder' => 'Поиск по заявкам, задачам, изменениям, базе знаний…',
    'search' => 'Найти',
    'hint' => 'in: after: before: company: · Ctrl-K работает везде',
    'hint_single' => 'in: after: before: · Ctrl-K работает везде',
    'help' => 'Справка',
    'all' => 'Все ({n})',
    'all_groups' => 'Все',
    'group_count' => '{group} ({n})',
    'see_all' => 'Показать все ({n})',
    'more' => 'Ещё',
    'after_chip' => 'После {date}',
    'before_chip' => 'До {date}',
    'company_chip' => 'Компания',
    'after_pick' => 'После',
    'before_pick' => 'До',
    'company_named' => 'Компания: {name}',
    'remove' => 'Удалить',
    'groups' => [
        'tickets' => 'Заявки',
        'tasks' => 'Задачи',
        'changes' => 'Изменения',
        'problems' => 'Проблемы',
        'contracts' => 'Контракты',
        'projects' => 'Проекты',
        'knowledge' => 'База знаний',
        'documents' => 'Документы',
    ],
    'created' => 'Создано {date}',
    'internal_note' => 'Внутренняя заметка',
    'searching' => 'Идёт поиск…',
    'none' => 'Ничего не найдено. Попробуйте меньше слов или другие слова либо уберите фильтр.',
    'type_something' => 'Введите, что нужно найти.',
    'not_ready' => 'Поисковый индекс пока недоступен. Попросите администратора проверить Система → Поиск.',
    'not_ready_admin' => 'Поисковый индекс пока недоступен. Запустите Проверку базы данных, затем перестройте индекс в Система → Поиск.',
    'rebuild_needed' => 'Задачи, изменения, проблемы, контракты и проекты, созданные до включения глобального поиска, не находятся, пока индекс не будет перестроен в Система → Поиск.',
    'too_short' => '«{words}» - слишком коротко для поиска. Минимум букв в слове: {n}.',
    'no_usable_terms' => 'Добавьте хотя бы одно слово для поиска: одни фильтры не выполняют поиск.',
    'unknown_module' => 'По «{name}» искать нельзя; значение пропущено.',
    'bad_date' => '«{value}» - это не дата; используйте YYYY-MM-DD. Значение пропущено.',
    'company_not_found' => 'Нет доступной вам компании с таким названием.',
    'failed' => 'Не удалось выполнить поиск. Попробуйте ещё раз.',
    'pick_group' => 'Искать в…',
    'pick_company' => 'Компания…',
    'pick_date' => 'Выберите дату',
];
