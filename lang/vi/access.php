<?php
/**
 * FreeITSM — access strings (vi).
 *
 * Keys mirror lang/en/access.php exactly. A key absent here falls back to
 * English at runtime, so this file may be incomplete without breaking
 * anything. Check coverage with: php scripts/i18n_audit.php vi
 *
 * ⚠️ Placeholders like {name} and %d are substituted at runtime — printf
 * tokens substitute BY POSITION, so their order must match English.
 */

return [
    'title' => 'Quyền truy cập',
    'nav' => [
        'services' => 'Dịch vụ',
        'help' => 'Trợ giúp',
    ],
    'service' => [
        'back' => 'Tất cả dịch vụ',
        'edit' => 'Sửa',
        'tab_members' => 'Thành viên',
        'tab_changes' => 'Thay đổi',
        'tab_history' => 'Ai đã có trước đây',
        'tab_details' => 'Chi tiết',
        'new_title' => 'Dịch vụ truy cập mới',
        'search_members' => 'Tìm thành viên',
        'filter_state' => 'Hiển thị',
        'state_all' => 'Mọi người',
        'state_active' => 'Có quyền truy cập',
        'state_pending' => 'Đang được thêm hoặc gỡ',
        'state_failed' => 'Thất bại',
        'no_match' => 'Không có ai khớp với tìm kiếm.',
        'no_history' => 'Chưa có ai từng có quyền truy cập này rồi bị mất.',
        'not_found' => 'Dịch vụ truy cập này không tồn tại, hoặc bạn không thể xem nó.',
    ],
    'help' => [
        'guide' => 'Hướng dẫn',
        'hero_heading' => 'Quyền truy cập',
        'hero_sub' => 'Ai có quyền truy cập vào đâu - các dịch vụ truy cập có thể cấp cho mọi người, người phụ trách của chúng, các nhóm thư mục đứng sau chúng và bản ghi của mọi thay đổi.',
        'overview' => [
            'nav' => 'Tổng quan',
            'title' => 'Mô-đun Quyền truy cập dùng để làm gì',
            'intro' => 'Một nơi duy nhất cho quyền truy cập mọi người đang có, ai quyết định nó và nó đã thay đổi thế nào.',
            'p1' => 'Một **dịch vụ truy cập** là thứ mà mọi người có thể được truy cập - "Thư mục chia sẻ Tài chính", "SAP - chỉ đọc", "Truy cập từ xa" - với một **người phụ trách**, một **người thay thế** tùy chọn, và các **nhóm** thư mục mà thành viên của chúng có quyền đó.',
            'p2' => 'FreeITSM lưu bản ghi: ai có từng dịch vụ, từ khi nào, vì sao, và mọi thay đổi nó đã thực hiện hoặc đã thử. Phê duyệt một yêu cầu từ danh mục có cấp dịch vụ sẽ thêm người đó vào các nhóm của dịch vụ - trong Entra ID, Active Directory, qua một quy trình, hoặc dưới dạng một công việc làm thủ công.',
        ],
        'moved' => [
            'nav' => 'Chuyển từ Biểu mẫu',
            'title' => 'Chuyển đến đây từ Biểu mẫu -> Cài đặt',
            'intro' => 'Dịch vụ truy cập trước đây là một thẻ trong Biểu mẫu -> Cài đặt. Không có gì bị mất khi chuyển.',
            'p1' => 'Các dịch vụ, thành viên, lịch sử và mọi thay đổi vẫn y nguyên như trước: mô-đun Quyền truy cập đọc cùng các bản ghi đó. Liên kết và dấu trang cũ tới thẻ cài đặt của Biểu mẫu sẽ chuyển hướng đến đây.',
            'p2' => 'Các mục danh mục vẫn cho biết chúng cấp dịch vụ nào, trong trình thiết kế biểu mẫu, như trước. Ai trước đây quản lý được dịch vụ truy cập thì nay vẫn được: vai trò của họ đã được cấp quyền Quyền truy cập khi chạy Database Verification.',
        ],
        'services' => [
            'nav' => 'Thiết lập một dịch vụ',
            'title' => 'Thiết lập một dịch vụ',
            'intro' => 'Trước hết là các dịch vụ, sau đó là các mục danh mục cấp chúng.',
            'p1' => '**New** (Mới) mở trình chỉnh sửa: tên và mô tả, **người phụ trách** (một người hoặc một nhóm) và một **người thay thế** tùy chọn, cùng một hoặc nhiều **nhóm**. Một người chỉ có dịch vụ khi họ ở trong tất cả các nhóm được liệt kê.',
            'p2' => 'Mỗi nhóm cho biết cách nó được thay đổi: **Entra ID** hoặc **Active Directory** (FreeITSM tự thay đổi nhóm, sau khi quản trị viên bật quyền ghi vào thư mục), **Workflow** (Quy trình - một hệ thống khác thực hiện và báo lại), hoặc **By hand** (Thủ công - một công việc cho nhóm của bạn).',
            'p3' => '**Giving it up** (Từ bỏ quyền truy cập) quyết định điều gì xảy ra khi ai đó yêu cầu rời khỏi dịch vụ trên cổng: ngay lập tức, người phụ trách phê duyệt, hoặc qua các bước riêng của một mục danh mục. **Keep at least** (Giữ ít nhất) ngăn một dịch vụ bị còn lại quá ít thành viên.',
            'p4' => 'Để một yêu cầu cấp dịch vụ, hãy mở mục danh mục trong trình thiết kế biểu mẫu và chọn dịch vụ ở mục **Give access to** (Cấp quyền truy cập cho). Người phụ trách có thể là một trong các bước phê duyệt của mục đó.',
        ],
        'members' => [
            'nav' => 'Trang của một dịch vụ',
            'title' => 'Trang của một dịch vụ: thành viên, thay đổi và lịch sử',
            'intro' => 'Nhấp vào tên dịch vụ, biểu tượng người hoặc số thành viên của dịch vụ.',
            'p1' => 'Mỗi dịch vụ có trang riêng: người phụ trách và người thay thế, các nhóm và các mục danh mục cấp dịch vụ đó, rồi đến các thẻ. **Thành viên** liệt kê ai có dịch vụ, từ khi nào và vì sao - tìm trong danh sách, hoặc chỉ hiện những người đang được thêm hoặc gỡ, hoặc có thay đổi bị thất bại. **Add** (Thêm) cấp quyền truy cập cho ai đó ngay lập tức; **Remove** (Gỡ) hỏi lý do và đưa người đó ra khỏi mọi nhóm.',
            'p2' => '**Thay đổi** liệt kê mọi thay đổi FreeITSM đã thực hiện hoặc đã thử, kèm theo kết quả. Một thay đổi thất bại có thể được thử lại, đánh dấu là đã làm theo cách khác, hoặc hủy. **Ai đã có trước đây** lưu giữ vĩnh viễn các thành viên cũ. **Sửa** và **Delete** (Xóa) nằm ở đầu trang.',
            'p3' => 'Một lỗi không bao giờ bị bỏ qua trong im lặng: nó hiện trong các thay đổi của dịch vụ, trên chuông thông báo của mọi người quản lý dịch vụ truy cập, và trên Watchtower. Chuông thông báo và Watchtower mở trang của dịch vụ.',
        ],
        'directory' => [
            'nav' => 'So sánh với thư mục',
            'title' => 'So sánh với thư mục',
            'intro' => 'Sau mỗi lần nhập từ Entra ID.',
            'p1' => 'Mỗi dịch vụ có nhóm lấy từ Entra ID được so sánh với thư mục: người trong nhóm mà FreeITSM không thêm sẽ hiện là **Found in the directory** (Tìm thấy trong thư mục); người FreeITSM đã ghi nhận nhưng không còn trong nhóm sẽ hiện là **Removed in the directory** (Đã gỡ trong thư mục).',
            'p2' => 'Các nhóm được thay đổi bởi quy trình hoặc thủ công thì không so sánh được, nên với chúng, bản ghi của FreeITSM là tất cả những gì có.',
        ],
        'portal' => [
            'nav' => 'Trên cổng',
            'title' => 'Trên cổng: My access và Services I own',
            'intro' => 'Mọi người tự quản lý quyền truy cập của mình, và người phụ trách quản lý dịch vụ của họ, mà không cần tài khoản nhân viên hỗ trợ.',
            'p1' => '**My access** cho thấy những gì một người đã được cấp, và cho phép họ từ bỏ theo cách dịch vụ quy định.',
            'p2' => '**Services I own** cho phép người phụ trách, người thay thế hoặc thành viên của nhóm phụ trách xem thành viên của từng dịch vụ, phê duyệt hoặc từ chối các yêu cầu đang chờ họ, và thêm hoặc gỡ người.',
        ],
        'permissions' => [
            'nav' => 'Ai được làm gì',
            'title' => 'Ai được làm gì',
            'intro' => 'Hai điều quyết định việc này.',
            'p1' => '**Mô-đun Quyền truy cập** (System -> Modules) cho phép nhân viên hỗ trợ mở nó. **Manage access services and who has them** (System -> Roles, trong mục Quyền truy cập) cho phép họ xem và thay đổi dịch vụ cùng thành viên của chúng - quyền này cho thấy ai có quyền truy cập vào đâu, nên nó là một quyền riêng.',
            'p2' => 'Chọn dịch vụ cho một mục danh mục là một phần của việc thiết kế biểu mẫu, trong mô-đun Biểu mẫu.',
        ],
        'next' => [
            'nav' => 'Sắp ra mắt',
            'title' => 'Sắp ra mắt: rà soát quyền truy cập',
            'intro' => 'Định kỳ, mỗi người phụ trách xác nhận ai vẫn còn cần quyền truy cập.',
            'p1' => 'Rà soát quyền truy cập sẽ theo lịch yêu cầu người phụ trách của từng dịch vụ giữ lại hoặc gỡ từng người - với bản ghi vĩnh viễn cho kiểm toán viên, và việc gỡ được thực hiện theo cách thông thường.',
        ],
    ],
];
