<?php
// Mã OTP để tra cứu đơn hàng (US3.4) và bảo hành (US5.3) bằng số điện thoại.
// Khách không cần tài khoản: ai đọc được mã gửi về một số điện thoại thì được xem đơn của số đó.
// Từ v1.9.0 có thêm hai giới hạn theo thiết kế UC11: nhập sai 5 lần thì khóa 15 phút, và không xin mã liên tục được.

const OTP_MINUTES = 5;             // mã có hiệu lực 5 phút
const OTP_SEND_MAX = 5;            // mỗi số điện thoại nhận tối đa 5 mã...
const OTP_SEND_WINDOW = 15;        // ...trong 15 phút

// Tạo mã 6 chữ số, lưu vào các đơn trong $orderIds rồi gửi SMS (giả lập). $what: tra cứu cái gì, để ghi vào tin nhắn.
function send_order_otp($phone, $orderIds, $what) {
    // Đếm số mã vừa gửi, để không ai lợi dụng trang tra cứu mà dội tin nhắn vào máy người khác
    $sent = (int) db_value("SELECT COUNT(*) FROM message_log
                            WHERE recipient = ? AND channel = 'SMS' AND content LIKE '%mã OTP tra cứu%' AND ts > ?",
        [$phone, add_minutes(-OTP_SEND_WINDOW)]);
    if ($sent >= OTP_SEND_MAX) {
        throw new AppError(429, 'TOO_MANY_ATTEMPTS', 'Số điện thoại này đã nhận ' . OTP_SEND_MAX . ' mã trong ' . OTP_SEND_WINDOW . ' phút qua. Vui lòng thử lại sau');
    }

    $otp = (string) random_int(100000, 999999);
    foreach ($orderIds as $id) {
        db_run('UPDATE customer_order SET otp_code = ?, otp_expires_at = ? WHERE id = ?', [$otp, add_minutes(OTP_MINUTES), $id]);
    }
    notify('SMS', $phone, "Minh Trí Mobile: mã OTP tra cứu $what là $otp (hiệu lực " . OTP_MINUTES . ' phút).');
}

// Mã khách nhập có trùng với mã đang lưu ở đơn này và còn hạn không
function otp_matches($order, $otp) {
    return $order['otp_code'] !== null && $order['otp_expires_at'] >= now() && hash_equals($order['otp_code'], $otp);
}

// Trả về id các đơn của một số điện thoại, mới nhất trước, chỉ khi khách nhập đúng OTP.
// Sai 5 lần thì khóa 15 phút (dùng lại cách khóa của đăng nhập, services/login_security.php). Không có giới hạn này
// thì chương trình tự động thử hết 900.000 mã trong 5 phút là xem và hủy được đơn của người khác.
function orders_by_otp($phone, $otp) {
    $lockKey = 'otp:' . $phone;
    check_login_lock($lockKey);

    $ids = [];
    foreach (db_all('SELECT id, otp_code, otp_expires_at FROM customer_order WHERE phone = ? ORDER BY id DESC', [$phone]) as $order) {
        if (otp_matches($order, $otp)) $ids[] = $order['id'];
    }
    if (!$ids) {
        record_login_failure($lockKey);
        throw new AppError(401, 'OTP_INVALID', 'Mã OTP không đúng hoặc đã hết hạn');
    }
    clear_login_failures($lockKey);
    return $ids;
}

// Kiểm tra OTP cho một đơn cụ thể (xem chi tiết đơn, hủy đơn)
function check_otp($orderId, $otp) {
    $phone = db_value('SELECT phone FROM customer_order WHERE id = ?', [$orderId]);
    if ($phone === null || !in_array($orderId, orders_by_otp($phone, $otp), true)) {
        throw new AppError(401, 'OTP_INVALID', 'Mã OTP không đúng hoặc đã hết hạn');
    }
}
