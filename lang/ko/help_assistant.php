<?php
/**
 * FreeITSM — help_assistant strings (ko).
 *
 * Keys mirror lang/en/help_assistant.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php ko
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => '도움말',
    'button' => '도움말 도우미',
    'greeting' => '안녕하세요! FreeITSM에서 하고 싶은 작업을 물어보시면 알맞은 도움말을 찾아 드립니다.',
    'mode_search' => '도움말 페이지를 검색하는 중입니다. AI가 설정되어 있지 않아 작성된 답변 대신 알맞은 페이지를 보여 드립니다.',
    'mode_meaning' => '의미로 도움말을 검색하는 중입니다. 채팅 AI가 설정되어 있지 않아 작성된 답변 대신 알맞은 페이지를 보여 드립니다.',
    'named_notice' => '도움말에서 답을 찾지 못한 질문은 회원님의 이름과 함께 관리자에게 공유됩니다.',
    'mode_ask' => '답변은 FreeITSM의 도움말을 바탕으로 AI가 작성합니다. 사용한 섹션이 링크되어 있어 직접 확인할 수 있습니다.',
    'sources' => '도움말에서',
    'thinking' => '도움말을 읽는 중…',
    'placeholder' => '하고 싶은 작업을 물어보세요…',
    'send' => '보내기',
    'reset' => '초기화',
    'close' => '닫기',
    'open' => '열기',
    'also' => '함께 보면 좋은 항목',
    'searching' => '도움말을 검색하는 중…',
    'error' => '문제가 발생했습니다. 다시 시도하십시오.',
    'phrase' => [
        'clear' => [
            1 => '찾고 계신 내용이 바로 이것 같습니다.',
            2 => '다행히 도움말에 이 내용이 있습니다.',
            3 => '이 항목이 맞는 것 같습니다.',
        ],
        'several' => [
            1 => '도움말에서 찾은 내용입니다.',
            2 => '가장 비슷한 항목입니다.',
            3 => '다음 항목이 도움이 될 수 있습니다.',
            4 => '도움말을 살펴보고 다음 항목을 찾았습니다.',
        ],
        'module' => [
            1 => '이 모듈의 도움말 내용입니다.',
            2 => '지금 사용 중인 모듈의 도움말입니다.',
        ],
        'weak' => [
            1 => '정확히 일치하는 항목은 찾지 못했지만 다음 항목이 비슷할 수 있습니다.',
            2 => '완벽히 일치하지는 않지만 살펴볼 만합니다.',
        ],
        'none' => [
            1 => '해당 내용을 찾지 못했습니다. 다른 단어로 검색하거나 사용 중인 모듈 이름을 알려 주시겠습니까?',
            2 => '도움말에 일치하는 항목이 없습니다. 더 짧게 질문해 보시겠습니까?',
        ],
        'not_covered' => [
            1 => '도움말에서 다루지 않는 내용인 것 같습니다. 가장 가까운 섹션입니다.',
            2 => '도움말에서 해당 내용을 찾지 못했습니다. 가장 가까운 항목입니다.',
        ],
    ],
];
