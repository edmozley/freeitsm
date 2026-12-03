<?php
/**
 * FreeITSM — help_assistant strings (vi).
 *
 * Keys mirror lang/en/help_assistant.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php vi
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Trợ giúp',
    'button' => 'Trợ lý trợ giúp',
    'greeting' => 'Xin chào! Hãy hỏi tôi cách làm một việc trong FreeITSM, tôi sẽ tìm đúng phần trợ giúp cho bạn.',
    'mode_search' => 'Đang tìm trong các trang trợ giúp - chưa thiết lập AI, nên bạn sẽ nhận được các trang phù hợp thay vì một câu trả lời được viết sẵn.',
    'mode_meaning' => 'Đang tìm trong trợ giúp theo ý nghĩa - chưa thiết lập AI trò chuyện, nên bạn sẽ nhận được các trang phù hợp thay vì một câu trả lời được viết sẵn.',
    'named_notice' => 'Nếu trợ giúp không trả lời được một câu hỏi, câu hỏi đó sẽ được chia sẻ với quản trị viên kèm theo tên của bạn.',
    'mode_ask' => 'Câu trả lời do AI viết dựa trên phần trợ giúp của chính FreeITSM - các mục được dùng đều có liên kết để bạn kiểm tra.',
    'sources' => 'Từ trợ giúp',
    'thinking' => 'Đang đọc trợ giúp…',
    'placeholder' => 'Hỏi cách làm một việc…',
    'send' => 'Gửi',
    'reset' => 'Đặt lại',
    'close' => 'Đóng',
    'open' => 'Mở',
    'also' => 'Cũng nên xem',
    'searching' => 'Đang tìm trong trợ giúp…',
    'error' => 'Đã xảy ra lỗi - vui lòng thử lại.',
    'phrase' => [
        'clear' => [
            1 => 'Đây có vẻ đúng là thứ bạn cần:',
            2 => 'Tin vui - trợ giúp có nói về việc này:',
            3 => 'Tôi nghĩ đây là mục bạn cần:',
        ],
        'several' => [
            1 => 'Đây là những gì tôi tìm thấy trong trợ giúp:',
            2 => 'Đây là những kết quả gần nhất:',
            3 => 'Có thể bạn thấy những mục này hữu ích:',
            4 => 'Tôi đã xem qua trợ giúp và tìm thấy những mục này:',
        ],
        'module' => [
            1 => 'Đây là nội dung trợ giúp của module này:',
            2 => 'Từ phần trợ giúp của module bạn đang dùng:',
        ],
        'weak' => [
            1 => 'Tôi không tìm thấy kết quả khớp chính xác, nhưng những mục này có thể gần đúng:',
            2 => 'Chưa khớp hoàn toàn, nhưng đáng xem:',
        ],
        'none' => [
            1 => 'Tôi không tìm thấy gì cho nội dung đó - hãy thử từ khác, hoặc cho biết bạn đang ở module nào nhé?',
            2 => 'Không có mục nào trong trợ giúp khớp với nội dung đó. Bạn thử hỏi ngắn hơn xem?',
        ],
        'not_covered' => [
            1 => 'Có vẻ trợ giúp không đề cập đến việc này. Đây là những phần gần nhất:',
            2 => 'Tôi không tìm thấy nội dung đó trong trợ giúp - đây là những gì gần nhất:',
        ],
    ],
];
