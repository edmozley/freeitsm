<?php
/**
 * FreeITSM — talk strings (ru).
 *
 * Keys mirror lang/en/talk.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ru
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Разговор',
    'button' => 'Разговор - спросите FreeITSM',
    'intro' => 'Спрашивайте обо всём, за что вы отвечаете, - ваша очередь, что вот-вот нарушит SLA, заявка, что ждёт вашего согласования, проекты, изменения, кто на дежурстве. Говорите или пишите.',
    'readonly' => '«Разговор» может только читать - он ничего не может изменить. Ответы основаны на том, что вы видите в FreeITSM.',
    'greeting' => 'Здравствуйте, {name}! Что вы хотите узнать?',
    'placeholder' => 'Задайте вопрос…',
    'send' => 'Отправить',
    'speak' => 'Говорить',
    'stop' => 'Остановить',
    'listening' => 'Слушаю…',
    'thinking' => 'Проверяю…',
    'clear' => 'Очистить',
    'read_aloud' => 'Зачитывать ответы вслух',
    'hands_free' => 'Без рук: снова слушать после каждого ответа',
    'checked' => 'Проверено: {tools}',
    'open_ticket' => 'Открыть {number}',
    'no_speech' => 'Этот браузер не умеет превращать речь в текст - введите вопрос вручную. Chrome, Edge и Safari умеют.',
    'speech_note' => 'Ваш браузер превращает сказанное в текст. В Chrome и Edge звук для этого отправляется в Google или Microsoft; FreeITSM ничего из сказанного не хранит.',
    'mic_blocked' => 'Браузеру не разрешено использовать микрофон. Разрешите это в адресной строке и попробуйте снова.',
    'error' => 'Что-то пошло не так - попробуйте снова.',
    'not_on' => '«Разговор» для вас не включён. Администратор включает его в Система -> Разговор.',
    'call' => 'Позвонить',
    'hang_up' => 'Завершить',
    'call_hint' => 'Нажмите на телефон, чтобы начать живую беседу, - а затем просто говорите. Можно перебивать.',
    'call_connecting' => 'Подключение…',
    'call_on' => 'Подключено - просто говорите. Нажмите на телефон ещё раз, чтобы завершить звонок.',
    'call_checking' => 'Ищу это…',
    'call_dropped' => 'Звонок завершён.',
    'call_limit' => 'Минуты живого голоса на сегодня закончились - звонок завершён. Ввод текста по-прежнему работает.',
    'live_note' => 'Живой голос: пока звонок открыт, звук беседы уходит в OpenAI. FreeITSM не хранит ни записи, ни расшифровки.',
    'example1' => 'Что у меня в очереди?',
    'example2' => 'Что-нибудь вот-вот нарушит SLA?',
    'example3' => 'Что ждёт моего согласования?',
    'example4' => 'Какие проекты отклонились от плана?',
    'tool' => [
        'my_tickets' => 'ваши заявки',
        'sla_watch' => 'SLA',
        'ticket_summary' => 'заявка',
        'my_approvals' => 'ваши согласования',
        'open_incidents' => 'открытые инциденты',
        'ticket_spike' => 'объёмы заявок',
        'related_tickets' => 'связанные заявки',
        'on_call' => 'кто на дежурстве',
        'service_status' => 'статус сервисов',
        'recent_changes' => 'недавние изменения',
        'asset_lookup' => 'активы',
        'impact_of' => 'CMDB',
        'known_errors' => 'известные ошибки',
        'supplier_contact' => 'поставщики',
        'morning_checks' => 'утренние проверки',
        'search_knowledge' => 'База знаний',
        'read_article' => 'статья',
        'list_projects' => 'проекты',
        'project_overview' => 'проект',
        'project_raid' => 'журнал RAID',
        'project_budget' => 'бюджет',
        'project_tasks' => 'задачи проекта',
        'project_dates' => 'даты проекта',
    ],
];
