<?php
/**
 * FreeITSM — talk strings (uk).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php uk
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Розмова',
    'button' => 'Розмова - запитайте FreeITSM',
    'intro' => 'Запитуйте про все, за що ви відповідаєте, - ваша черга, що ось-ось порушить SLA, заявка, що чекає на ваше погодження, проєкти, зміни, хто чергує. Говоріть або пишіть.',
    'readonly' => '«Розмова» може лише читати - вона нічого не може змінити. Відповіді ґрунтуються на тому, що ви бачите у FreeITSM.',
    'greeting' => 'Вітаю, {name}! Що ви хочете дізнатися?',
    'placeholder' => 'Поставте запитання…',
    'send' => 'Надіслати',
    'speak' => 'Говорити',
    'stop' => 'Зупинити',
    'listening' => 'Слухаю…',
    'thinking' => 'Перевіряю…',
    'clear' => 'Очистити',
    'read_aloud' => 'Читати відповіді вголос',
    'hands_free' => 'Без рук: знову слухати після кожної відповіді',
    'checked' => 'Перевірено: {tools}',
    'open_ticket' => 'Відкрити {number}',
    'no_speech' => 'Цей браузер не вміє перетворювати мовлення на текст - введіть запитання вручну. Chrome, Edge і Safari вміють.',
    'speech_note' => 'Ваш браузер перетворює сказане на текст. У Chrome і Edge звук для цього надсилається до Google або Microsoft; FreeITSM нічого зі сказаного не зберігає.',
    'mic_blocked' => 'Браузеру не дозволено використовувати мікрофон. Дозвольте це в адресному рядку й спробуйте знову.',
    'error' => 'Щось пішло не так - спробуйте знову.',
    'not_on' => '«Розмову» для вас не ввімкнено. Адміністратор вмикає її в Система -> Розмова.',
    'call' => 'Подзвонити',
    'hang_up' => 'Завершити',
    'call_hint' => 'Натисніть телефон, щоб почати живу бесіду, - а далі просто говоріть. Можна перебивати.',
    'call_connecting' => 'Підключення…',
    'call_on' => 'Підключено - просто говоріть. Натисніть телефон ще раз, щоб завершити дзвінок.',
    'call_checking' => 'Шукаю це…',
    'call_dropped' => 'Дзвінок завершено.',
    'call_limit' => 'Хвилини живого голосу на сьогодні вичерпано - дзвінок завершено. Введення тексту й далі працює.',
    'live_note' => 'Живий голос: поки дзвінок відкритий, звук бесіди надходить до OpenAI. FreeITSM не зберігає ні запису, ні розшифровки.',
    'example1' => 'Що в моїй черзі?',
    'example2' => 'Чи щось ось-ось порушить SLA?',
    'example3' => 'Що чекає на моє погодження?',
    'example4' => 'Які проєкти відхилилися від плану?',
    'tool' => [
        'my_tickets' => 'ваші заявки',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'заявка',
        'my_approvals' => 'ваші погодження',
        'open_incidents' => 'відкриті інциденти',
        'ticket_spike' => 'обсяги заявок',
        'related_tickets' => 'пов\'язані заявки',
        'on_call' => 'хто чергує',
        'service_status' => 'стан сервісів',
        'recent_changes' => 'нещодавні зміни',
        'asset_lookup' => 'активи',
        'impact_of' => 'CMDB',
        'known_errors' => 'відомі помилки',
        'supplier_contact' => 'постачальники',
        'morning_checks' => 'ранкові перевірки',
        'search_knowledge' => 'Знання',
        'read_article' => 'стаття',
        'list_projects' => 'проєкти',
        'project_overview' => 'проєкт',
        'project_raid' => 'журнал RAID',
        'project_budget' => 'бюджет',
        'project_tasks' => 'завдання проєкту',
        'project_dates' => 'дати проєкту',
    ],
];
