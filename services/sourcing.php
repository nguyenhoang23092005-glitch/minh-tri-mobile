<?php
// Voucher đền bù và đóng yêu cầu tìm nguồn hàng - BR02, BR10, FR15

// Phát voucher xin lỗi cho một số điện thoại.
// BR10: mỗi SĐT chỉ nhận tối đa 01 voucher đền bù trong 30 ngày -> nếu đã nhận thì trả về null.
function issue_voucher($phone) {
    $days = config('VOUCHER_DAYS');
    $recent = db_one('SELECT code FROM voucher WHERE phone = ? AND created_at > ? LIMIT 1', [$phone, add_minutes(-$days * 24 * 60)]);
    if ($recent) return null;

    $code = 'XL' . strtoupper(bin2hex(random_bytes(3)));                  // ví dụ: XL3FA2C1
    db_run('INSERT INTO voucher (code, value, phone, created_at, expires_at) VALUES (?, ?, ?, ?, ?)',
        [$code, config('VOUCHER_VALUE'), $phone, now(), add_minutes($days * 24 * 60)]);
    audit('Hệ thống', 'VOUCHER_ISSUED', $code, "Tặng $phone " . vnd(config('VOUCHER_VALUE')));
    return $code;
}

// Đổi thời gian trong CSDL (giờ UTC) thành ngày theo giờ Việt Nam để ghi vào tin nhắn: '2026-12-24 03:13:08' -> '24/12/2026'
function vn_date($datetime) {
    return gmdate('d/m/Y', to_time($datetime) + 7 * 3600);
}

// Không tìm được hàng ($status = 'NOT_FOUND') hoặc quá hạn SLA ($status = 'EXPIRED'):
// gửi lời xin lỗi kèm voucher qua Zalo/SMS.
// $request: dòng sourcing_request đang mở, đã được khóa (FOR UPDATE) trong transaction của nơi gọi
function close_without_stock($request, $status, $actor) {
    $voucher = issue_voucher($request['phone']);
    db_run('UPDATE sourcing_request SET status = ?, voucher_code = ?, closed_at = ? WHERE id = ?',
        [$status, $voucher, now(), $request['id']]);

    $message = 'Minh Trí Mobile xin lỗi vì chưa tìm được máy bạn cần trong thời gian cam kết.';
    if ($voucher) {
        // Nói rõ voucher giảm bao nhiêu, dùng thế nào và hạn đến ngày nào; chỉ có mã thì khách không biết đó là voucher gì
        $info = db_one('SELECT value, expires_at FROM voucher WHERE code = ?', [$voucher]);
        $message .= ' Tặng bạn voucher giảm ' . vnd($info['value']) . " cho lần mua tiếp theo. Mã voucher: $voucher."
            . ' Nhập mã ở giỏ hàng cùng số điện thoại này, hạn dùng đến ' . vn_date($info['expires_at']) . '.';
    }
    notify('ZALO', $request['phone'], $message);
    audit($actor, 'SOURCING_' . $status, 'Yêu cầu tìm hàng #' . $request['id'],
        $voucher ? 'Voucher ' . $voucher : 'Không phát thêm voucher (BR10)');
}
