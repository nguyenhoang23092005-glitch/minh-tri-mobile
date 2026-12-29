<?php
// EPIC 3 - US3.2: Thanh toán chuyển khoản qua mã QR động, gạch nợ tự động bằng Webhook ngân hàng (FR42-FR46)
//
// Các API làm thay đổi một đơn đều chạy trong transaction và khóa dòng đơn hàng trước khi kiểm tra:
//   db_transaction(function () { $order = get_order($id, true); ... });
//
// Phần xử lý Webhook là một hàm nhận (nội dung gốc của gói tin, thời gian, chữ ký),
// để trang giả lập (routes/simulator.php) gọi lại đúng hàm này với gói tin do nó tự ký.

// POST /orders/:id/payments/qr  - sinh mã QR động cho số tiền cần trả trước (FR42, BR05)
route('POST', '/orders/:id/payments/qr', function ($req) {
    return db_transaction(function () use ($req) {
        $order = get_order(parse_code($req['params']['id']), true);
        if ($order['status'] !== 'MOI_TAO' && $order['status'] !== 'CHO_THANH_TOAN') {
            throw new AppError(409, 'INVALID_STATE', "Đơn đang ở trạng thái \"{$order['status_label']}\", không cần tạo mã QR");
        }
        if ($order['status'] === 'MOI_TAO') {
            // Giữ hàng TRƯỚC khi sinh QR để chỉ một khách giữ được máy cuối cùng (NFR04)
            if (!stock_has_reservation($order['id'])) {
                $items = [];
                foreach ($order['items'] as $item) $items[] = ['sku' => $item['sku'], 'qty' => 1];
                stock_reserve($order['id'], $items, config('QR_EXPIRE_MINUTES'));
            }
            change_status($order['id'], 'CHO_THANH_TOAN', 'Khách hàng', 'Tạo mã QR, giữ hàng tạm thời');
        }
        return create_qr_payment($order['id'], $order['deposit_amount']);
    });
});

// GET /orders/:id/public  - trang thanh toán hỏi lại trạng thái mỗi 2 giây (FR44)
route('GET', '/orders/:id/public', function ($req) {
    $order = get_order(parse_code($req['params']['id']));
    return [
        'order_code' => $order['code'], 'status' => $order['status'], 'status_label' => $order['status_label'],
        'total' => $order['total'], 'deposit_amount' => $order['deposit_amount'], 'paid' => $order['paid'], 'remaining' => $order['remaining'],
        'delivery_type' => $order['delivery_type'],
    ];
});

// ---------------------------------------------------------------------
// POST /webhooks/bank   { bank_txn_id, amount, content, paid_at }
// Webhook là nguồn duy nhất xác nhận tiền đã về: Website không tin ảnh chụp bill (BR04)
// ---------------------------------------------------------------------
route('POST', '/webhooks/bank', function ($req) {
    return webhook_bank($req['raw'], $_SERVER['HTTP_X_TIMESTAMP'] ?? '', $_SERVER['HTTP_X_SIGNATURE'] ?? '');
});

function webhook_bank($rawBody, $timestamp, $signature) {
    // 1. Kiểm tra chữ ký
    if (!verify_webhook($rawBody, $timestamp, $signature)) {
        audit('Hệ thống', 'WEBHOOK_REJECTED', 'Ngân hàng', 'Sai chữ ký');
        app_log('WARN', 'Webhook ngân hàng sai chữ ký, đã từ chối');
        notify('TELEGRAM', 'Chủ cửa hàng', 'CẢNH BÁO: Webhook ngân hàng sai chữ ký, gói tin đã bị bỏ qua');
        throw new AppError(401, 'UNAUTHENTICATED', 'Chữ ký Webhook không hợp lệ');
    }

    $data = json_decode($rawBody, true);
    $txnId = str($data, 'bank_txn_id');
    $amount = is_array($data) && isset($data['amount']) ? $data['amount'] : null;
    $content = str($data, 'content');
    if ($txnId === '' || !is_int($amount) || $amount <= 0 || $content === '') {
        throw new AppError(400, 'VALIDATION_ERROR', 'Thiếu mã giao dịch, số tiền hoặc nội dung chuyển khoản');
    }
    limit($txnId, 64, 'Mã giao dịch');

    return db_transaction(function () use ($txnId, $amount, $content) {
        // Tìm đơn theo nội dung chuyển khoản (MTM1025) và khóa dòng đơn hàng:
        // hai gói tin về cùng một đơn sẽ lần lượt được xử lý
        $order = db_one('SELECT * FROM customer_order WHERE id = ? FOR UPDATE', [parse_code($content)]);

        // 2. Idempotent: cùng một mã giao dịch ngân hàng gửi nhiều lần chỉ ghi nhận một lần
        $duplicate = db_one('SELECT order_id FROM payment WHERE bank_txn_id = ?', [$txnId]);
        if ($duplicate) return ['order_id' => order_code($duplicate['order_id']), 'status' => 'duplicate_ignored'];

        // 3. Tìm mã QR đang chờ thanh toán của đơn
        $pay = $order ? db_one("SELECT * FROM payment WHERE order_id = ? AND method = 'QR' AND status = 'PENDING'
                                ORDER BY id DESC LIMIT 1", [$order['id']]) : null;
        if (!$pay) {
            notify('TELEGRAM', 'Thu ngân', 'Nhận ' . vnd($amount) . " nội dung \"$content\" nhưng không khớp mã QR nào đang chờ. Cần kiểm tra thủ công.");
            return ['status' => 'unmatched'];
        }

        if ($amount === $pay['amount']) {
            // 4a. Khớp đúng số tiền -> gạch nợ tự động (FR43, FR44)
            db_run("UPDATE payment SET status = 'PAID', received = ?, bank_txn_id = ?, paid_at = ? WHERE id = ?", [$amount, $txnId, now(), $pay['id']]);
            $result = 'paid';
            if ($order['status'] === 'CHO_THANH_TOAN') {
                stock_confirm($order['id']);                                      // tạm giữ -> giữ cọc chính thức
                $fullyPaid = paid_amount($order['id']) >= $order['total'];
                change_status($order['id'], $fullyPaid ? 'DA_THANH_TOAN' : 'DA_COC', 'Webhook ngân hàng', 'Nhận ' . vnd($amount));
                notify_sale($order['id']);                                        // FR45, FR64
                $result = $fullyPaid ? 'paid' : 'deposited';
            }
        } else {
            // 4b. Chuyển thiếu/thừa -> ghi đúng số tiền thực nhận, chờ Thu ngân kiểm tra (FR46)
            db_run("UPDATE payment SET status = 'MISMATCH', received = ?, bank_txn_id = ? WHERE id = ?", [$amount, $txnId, $pay['id']]);
            $result = 'amount_mismatch';
            if ($order['status'] === 'CHO_THANH_TOAN') {
                stock_confirm($order['id']);                                      // đã có tiền về nên vẫn giữ máy
                change_status($order['id'], 'THANH_TOAN_LECH', 'Webhook ngân hàng', 'Cần ' . vnd($pay['amount']) . ', nhận ' . vnd($amount));
            }
            notify('TELEGRAM', 'Thu ngân', 'THANH TOÁN LỆCH đơn ' . order_code($order['id']) . ': cần ' . vnd($pay['amount']) .
                ', thực nhận ' . vnd($amount) . '. Cần Thu ngân kiểm tra.');
        }

        // Luôn trả 200 để ngân hàng không gửi lại gói tin đã xử lý
        return ['order_id' => order_code($order['id']), 'status' => $result];
    });
}

// POST /cashier/payments/:id/confirm  - Thu ngân kiểm tra và chấp nhận khoản "thanh toán lệch" (FR46)
route('POST', '/cashier/payments/:id/confirm', function ($req) {
    $user = auth('THUNGAN');
    return db_transaction(function () use ($req, $user) {
        $pay = db_one("SELECT * FROM payment WHERE id = ? AND status = 'MISMATCH'", [(int) $req['params']['id']]);
        if (!$pay) throw new AppError(404, 'NOT_FOUND', 'Không có khoản thanh toán lệch cần xử lý');
        get_order($pay['order_id'], true);                                       // khóa đơn

        // Ghi nhận đúng số tiền thực nhận. Điều kiện status = 'MISMATCH' để hai người cùng bấm chỉ một người xác nhận được.
        $changed = db_run("UPDATE payment SET status = 'PAID', paid_at = ? WHERE id = ? AND status = 'MISMATCH'", [now(), $pay['id']]);
        if ($changed === 0) throw new AppError(404, 'NOT_FOUND', 'Không có khoản thanh toán lệch cần xử lý');

        $order = get_order($pay['order_id']);
        if ($order['status'] === 'THANH_TOAN_LECH') {
            change_status($order['id'], $order['remaining'] <= 0 ? 'DA_THANH_TOAN' : 'DA_COC', $user['username'],
                'Thu ngân xác nhận thực nhận ' . vnd($pay['received']));
            notify_sale($order['id']);
        }
        return get_order($pay['order_id']);
    });
});
