<?php
// EPIC 3 - US3.4: Tra cứu và hủy đơn, hoàn tiền cọc (FR52-FR53, BR08)
// Khách xác thực bằng SĐT + OTP (từ v1.5.0 không cần nhớ mã đơn); cách cũ mã đơn + SĐT + OTP vẫn dùng được.

// POST /orders/track/otp  { phone }  hoặc  { order_code, phone }  - gửi OTP qua SMS (giả lập)
route('POST', '/orders/track/otp', function ($req) {
    $phone = str($req['body'], 'phone');
    if (!array_key_exists('order_code', $req['body']) || $req['body']['order_code'] === '') {
        // Chỉ nhập SĐT: một mã OTP dùng chung cho mọi đơn của số điện thoại này. Mã chỉ gửi về chính số đó,
        // nên người khác biết SĐT cũng không xem được đơn.
        if (!preg_match('/^0\d{9}$/D', $phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Số điện thoại gồm 10 chữ số, bắt đầu bằng 0');
        $count = (int) db_value('SELECT COUNT(*) FROM customer_order WHERE phone = ?', [$phone]);
        if ($count === 0) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy đơn hàng nào đặt bằng số điện thoại này');
        $otp = (string) random_int(100000, 999999);
        db_run('UPDATE customer_order SET otp_code = ?, otp_expires_at = ? WHERE phone = ?', [$otp, add_minutes(5), $phone]);
        notify('SMS', $phone, "Minh Trí Mobile: mã OTP tra cứu đơn hàng của bạn là $otp (hiệu lực 5 phút).");
        return ['ok' => true];
    }
    $id = parse_code($req['body']['order_code'] ?? '');
    $order = db_one('SELECT id, phone FROM customer_order WHERE id = ? AND phone = ?', [$id, str($req['body'], 'phone')]);
    // Sai mã đơn hay sai SĐT đều báo chung một câu để không làm lộ thông tin (AC3.4.1)
    if (!$order) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy đơn hàng');

    // Mã OTP 6 chữ số, hiệu lực 5 phút, lưu vào đơn hàng (PHP không giữ được dữ liệu trong bộ nhớ giữa hai yêu cầu)
    $otp = (string) random_int(100000, 999999);
    db_run('UPDATE customer_order SET otp_code = ?, otp_expires_at = ? WHERE id = ?', [$otp, add_minutes(5), $id]);
    notify('SMS', $order['phone'], 'Minh Trí Mobile: mã OTP tra cứu đơn ' . order_code($id) . " là $otp (hiệu lực 5 phút).");
    return ['ok' => true];
});

function check_otp($orderId, $otp) {
    $saved = db_one('SELECT otp_code, otp_expires_at FROM customer_order WHERE id = ?', [$orderId]);
    $valid = $saved && $saved['otp_code'] !== null && $saved['otp_expires_at'] >= now()
        && hash_equals($saved['otp_code'], is_scalar($otp) ? (string) $otp : '');
    if (!$valid) throw new AppError(401, 'OTP_INVALID', 'Mã OTP không đúng hoặc đã hết hạn');
}

// GET /orders/track?phone=&otp=       - danh sách đơn của số điện thoại, mới nhất trước (v1.5.0)
// GET /orders/track?order_code=&otp=  - trạng thái và dòng thời gian xử lý của một đơn (FR52)
route('GET', '/orders/track', function ($req) {
    if (!isset($req['query']['order_code'])) {
        $otp = $req['query']['otp'] ?? '';
        $otp = is_scalar($otp) ? (string) $otp : '';
        $list = [];
        $rows = db_all('SELECT id, otp_code, otp_expires_at FROM customer_order WHERE phone = ? ORDER BY id DESC', [str($req['query'], 'phone')]);
        foreach ($rows as $row) {
            // Chỉ trả các đơn mà mã OTP này còn hiệu lực (sai SĐT, sai mã hay hết hạn đều ra danh sách rỗng)
            if ($row['otp_code'] === null || $row['otp_expires_at'] < now() || !hash_equals($row['otp_code'], $otp)) continue;
            $order = get_order($row['id']);
            $list[] = ['order_code' => $order['code'], 'status' => $order['status'], 'status_label' => $order['status_label'],
                       'created_at' => $order['created_at'], 'delivery_type' => $order['delivery_type'], 'total' => $order['total'], 'remaining' => $order['remaining'],
                       'items' => array_column($order['items'], 'product_name')];
        }
        if (!$list) throw new AppError(401, 'OTP_INVALID', 'Mã OTP không đúng hoặc đã hết hạn');
        return $list;
    }
    $id = parse_code($req['query']['order_code'] ?? '');
    check_otp($id, $req['query']['otp'] ?? '');
    return order_tracking_view($id);
});

// Thông tin một đơn cho chính khách đặt đơn đó xem: trạng thái, tiền, dòng thời gian.
// Dùng cho trang tra cứu (xác thực bằng OTP) và trang "Đơn hàng của tôi" (xác thực bằng tài khoản khách).
function order_tracking_view($id) {
    $order = get_order($id);

    $items = [];
    foreach ($order['items'] as $i) {
        $items[] = ['product_name' => $i['product_name'], 'unit_price' => $i['unit_price'], 'sku' => $i['sku'],
                    'product_id' => db_value('SELECT product_id FROM product_variant WHERE sku = ?', [$i['sku']])];
    }
    $history = [];
    foreach ($order['history'] as $h) $history[] = ['to_status' => $h['to_status'], 'note' => $h['note'], 'ts' => $h['ts']];

    // Đơn đã hủy mà cửa hàng đã thu tiền: số tiền hoàn và Thu ngân đã hoàn xong chưa (BR08)
    $refund = db_one("SELECT COALESCE(SUM(amount), 0) AS amount, COALESCE(SUM(status = 'PENDING'), 0) AS waiting
                      FROM refund WHERE order_id = ?", [$id]);

    return [
        'order_code' => $order['code'], 'status' => $order['status'], 'status_label' => $order['status_label'],
        'customer_name' => $order['customer_name'], 'delivery_type' => $order['delivery_type'],
        'total' => $order['total'], 'paid' => $order['paid'], 'remaining' => $order['remaining'],
        'refund_amount' => (int) $refund['amount'], 'refund_done' => (int) $refund['amount'] > 0 && (int) $refund['waiting'] === 0,
        'items' => $items, 'history' => $history,
        'can_cancel' => in_array($order['status'], ['MOI_TAO', 'CHO_THANH_TOAN', 'THANH_TOAN_LECH', 'DA_COC', 'DA_THANH_TOAN', 'DA_XAC_NHAN'], true),
    ];
}

// POST /orders/:id/cancel  { otp, reason }  - khách tự hủy khi đơn chưa xuất kho (FR53, BR08)
route('POST', '/orders/:id/cancel', function ($req) {
    $id = parse_code($req['params']['id']);
    check_otp($id, $req['body']['otp'] ?? '');
    $reason = limit(trim(str($req['body'], 'reason')), 255, 'Lý do hủy') ?: 'Khách hủy đơn';
    $refund = cancel_order($id, 'Khách hàng', $reason);
    return ['status' => 'DA_HUY', 'refund_amount' => $refund];
});

// POST /admin/orders/:id/cancel  { reason }  - Sale/Admin hủy đơn kèm lý do (FR53)
route('POST', '/admin/orders/:id/cancel', function ($req) {
    $user = auth('SALE');
    $reason = limit(trim(str($req['body'], 'reason')), 255, 'Lý do hủy');
    if ($reason === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập lý do hủy');
    $refund = cancel_order(parse_code($req['params']['id']), $user['username'], $reason);
    return ['status' => 'DA_HUY', 'refund_amount' => $refund];
});

// GET /cashier/refunds  - các yêu cầu hoàn tiền (BR08)
route('GET', '/cashier/refunds', function ($req) {
    auth('THUNGAN');
    $rows = db_all('SELECT r.*, o.customer_name, o.phone FROM refund r
                    JOIN customer_order o ON o.id = r.order_id ORDER BY r.id DESC LIMIT 100');
    foreach ($rows as $i => $row) {
        $rows[$i]['order_code'] = order_code($row['order_id']);
    }
    return $rows;
});

// POST /cashier/refunds/:id/done  - Thu ngân xác nhận đã hoàn tiền cho khách
route('POST', '/cashier/refunds/:id/done', function ($req) {
    $user = auth('THUNGAN');
    $refund = db_one('SELECT r.*, o.phone FROM refund r JOIN customer_order o ON o.id = r.order_id WHERE r.id = ?', [(int) $req['params']['id']]);
    // Điều kiện status = 'PENDING' trong câu UPDATE: một yêu cầu hoàn tiền chỉ được xác nhận một lần
    $changed = $refund ? db_run("UPDATE refund SET status = 'DONE', done_by = ?, done_at = ? WHERE id = ? AND status = 'PENDING'",
        [$user['username'], now(), $refund['id']]) : 0;
    if ($changed === 0) throw new AppError(404, 'NOT_FOUND', 'Không có yêu cầu hoàn tiền đang chờ');

    notify('SMS', $refund['phone'], 'Minh Trí Mobile đã hoàn ' . vnd($refund['amount']) . ' cho đơn ' . order_code($refund['order_id']) . '.');
    audit($user['username'], 'REFUND_DONE', order_code($refund['order_id']), vnd($refund['amount']));
    return ['ok' => true];
});
