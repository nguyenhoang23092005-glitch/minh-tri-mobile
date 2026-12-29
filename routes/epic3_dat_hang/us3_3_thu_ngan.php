<?php
// EPIC 3 - US3.3: Thanh toán tại quầy, cấn trừ tiền cọc và khoản giải ngân (FR47-FR51, BR04)

// GET /cashier/orders?q=  - tìm đơn theo mã đơn hoặc SĐT (FR48)
route('GET', '/cashier/orders', function ($req) {
    auth('THUNGAN');
    $q = trim(str($req['query'], 'q'));
    $rows = db_all("SELECT id FROM customer_order
                    WHERE (id = ? OR phone = ?) AND status NOT IN ('HOAN_TAT', 'DA_HUY', 'HOAN_HANG')
                    ORDER BY id DESC", [parse_code($q), $q]);
    $orders = [];
    foreach ($rows as $row) $orders[] = get_order($row['id']);
    return $orders;
});

// POST /cashier/orders  { sku, customer_name, phone }  - tạo hóa đơn cho khách mua trực tiếp tại quầy
route('POST', '/cashier/orders', function ($req) {
    $user = auth('THUNGAN');
    $body = $req['body'];
    $orderId = create_order(
        ['items' => [['sku' => str($body, 'sku'), 'qty' => 1]], 'customer_name' => str($body, 'customer_name'),
         'phone' => str($body, 'phone'), 'delivery_type' => 'PICKUP'],
        ['staff' => true, 'channel' => 'QUAY', 'actor' => $user['username'], 'note' => 'Bán trực tiếp tại quầy']);
    http_response_code(201);
    return get_order($orderId);
});

// Chỉ thu tiền tại quầy cho đơn đã qua bước thanh toán trước (đã cọc, đã thanh toán, Sale đã gọi xác nhận).
// Đơn còn chờ chuyển khoản có thể tự hủy khi hết hạn giữ hàng, đơn thanh toán lệch phải được Thu ngân xác nhận trước.
function counter_payable($order) {
    if (!in_array($order['status'], ['DA_COC', 'DA_THANH_TOAN', 'DA_XAC_NHAN'], true)) {
        throw new AppError(409, 'INVALID_STATE', "Đơn đang ở trạng thái \"{$order['status_label']}\" nên chưa thu tiền tại quầy được");
    }
}

// POST /orders/:id/payments  { method: 'CASH' | 'CARD', amount, ref }
// Ghi từng khoản thu tại quầy; một đơn có thể trả bằng nhiều phương thức (Split Payment - FR49)
route('POST', '/orders/:id/payments', function ($req) {
    $user = auth('THUNGAN');
    $method = str($req['body'], 'method');
    $amount = num($req['body']['amount'] ?? null);
    $ref = limit(str($req['body'], 'ref'), 100, 'Mã tham chiếu');          // với quẹt thẻ là mã chuẩn chi của giao dịch (FR26)

    return db_transaction(function () use ($req, $user, $method, $amount, $ref) {
        $order = get_order(parse_code($req['params']['id']), true);

        if (!in_array($method, ['CASH', 'CARD'], true)) throw new AppError(400, 'VALIDATION_ERROR', 'Phương thức phải là tiền mặt hoặc quẹt thẻ');
        if (!is_int($amount) || $amount <= 0) throw new AppError(400, 'VALIDATION_ERROR', 'Số tiền phải lớn hơn 0');
        if ($amount > $order['remaining']) {
            throw new AppError(422, 'AMOUNT_MISMATCH', 'Số tiền vượt quá phần còn phải thu (' . vnd($order['remaining']) . ')');
        }
        if (in_array($order['status'], ['HOAN_TAT', 'DA_HUY', 'HOAN_HANG'], true)) throw new AppError(409, 'INVALID_STATE', 'Đơn đã kết thúc');
        counter_payable($order);

        db_run("INSERT INTO payment (order_id, method, amount, status, ref, created_at, paid_at) VALUES (?, ?, ?, 'PAID', ?, ?, ?)",
            [$order['id'], $method, $amount, $ref, now(), now()]);
        cancel_pending_qr($order['id']);          // mã QR đang hiện cho khách tính theo số tiền cũ nên không dùng được nữa
        audit($user['username'], 'PAYMENT', $order['code'], "$method " . vnd($amount));
        http_response_code(201);
        return get_order($order['id']);
    });
});

// POST /cashier/orders/:id/qr  - hiện mã QR động cho phần còn lại trên màn hình phụ tại quầy (FR50)
route('POST', '/cashier/orders/:id/qr', function ($req) {
    auth('THUNGAN');
    return db_transaction(function () use ($req) {
        $order = get_order(parse_code($req['params']['id']), true);
        if ($order['remaining'] <= 0) throw new AppError(400, 'VALIDATION_ERROR', 'Đơn đã thu đủ tiền');
        counter_payable($order);
        return create_qr_payment($order['id'], $order['remaining']);
    });
});

// POST /cashier/orders/:id/complete  { imeis: [...] }
// Hoàn tất đơn nhận tại quầy: đủ tiền + quét IMEI -> xuất kho, kích hoạt bảo hành (FR51, AC3.3.2)
route('POST', '/cashier/orders/:id/complete', function ($req) {
    $user = auth('THUNGAN');
    $imeis = isset($req['body']['imeis']) && is_array($req['body']['imeis']) ? array_values($req['body']['imeis']) : null;

    return db_transaction(function () use ($req, $user, $imeis) {
        $order = get_order(parse_code($req['params']['id']), true);

        if ($order['delivery_type'] !== 'PICKUP') throw new AppError(409, 'INVALID_STATE', 'Đơn giao tận nơi do Kho đóng gói và bàn giao vận chuyển');
        if ($order['remaining'] > 0) throw new AppError(422, 'AMOUNT_MISMATCH', 'Còn phải thu ' . vnd($order['remaining']) . ', chưa thể hoàn tất');
        check_imeis($imeis, $order);
        if (in_array($order['status'], ['DA_COC', 'DA_THANH_TOAN'], true)) {
            // BR11: đơn phải qua bước Sale gọi xác nhận rồi mới giao máy
            throw new AppError(409, 'INVALID_STATE', 'Sale chưa gọi xác nhận đơn này. Nhờ Sale bấm "Đã gọi xác nhận" ở trang Đơn hàng rồi hoàn tất lại');
        }

        change_status($order['id'], 'HOAN_TAT', $user['username'], 'Thanh toán tại quầy, đã giao máy');
        foreach ($order['items'] as $i => $item) {
            db_run('UPDATE order_item SET imei = ? WHERE id = ?', [$imeis[$i], $item['id']]);
        }
        stock_sell($order['id']);                      // xuất kho
        activate_warranty($order['id']);               // kích hoạt bảo hành
        return get_order($order['id']);                // dữ liệu để in phiếu xuất kho kiêm bảo hành
    });
});
