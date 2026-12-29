<?php
// EPIC 2 - US2.3: Hồ sơ đăng ký trả góp gửi Tổ chức tín dụng - TCTD (FR27-FR31, BR03)

// POST /installments/applications  - khách gửi hồ sơ đăng ký trả góp (FR27, FR28)
// { sku, name, phone, cccd, creditor, down_pct, term, call_time, consent, order_code (không bắt buộc) }
route('POST', '/installments/applications', function ($req) {
    $body = $req['body'];
    $sku = str($body, 'sku');
    $name = limit(trim(str($body, 'name')), 100, 'Họ tên');
    $phone = str($body, 'phone');
    $cccd = str($body, 'cccd');
    $callTime = limit(str($body, 'call_time'), 50, 'Khung giờ nhận cuộc gọi');
    $downPct = num($body['down_pct'] ?? null) ?: 0;
    $term = num($body['term'] ?? null);

    $variant = db_one('SELECT sku, price FROM product_variant WHERE sku = ?', [$sku]);
    if (!$variant) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy sản phẩm');
    if ($name === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập họ tên');
    if (!is_phone($phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Số điện thoại phải gồm 10 chữ số và bắt đầu bằng 0');
    if (!preg_match('/^\d{12}$/D', $cccd)) throw new AppError(400, 'VALIDATION_ERROR', 'Số CCCD phải gồm 12 chữ số');
    if (!is_int($downPct) || $downPct < 0 || $downPct > 70) throw new AppError(400, 'VALIDATION_ERROR', 'Mức trả trước từ 0% đến 70%');
    $rate = is_int($term) ? db_one("SELECT * FROM creditor_rate WHERE type = 'FINANCE' AND code = ? AND term = ?", [str($body, 'creditor'), $term]) : null;
    if (!$rate) throw new AppError(400, 'VALIDATION_ERROR', 'Tổ chức tín dụng hoặc kỳ hạn không hợp lệ');

    // R07: hồ sơ có số CCCD nên chỉ nhận khi khách đồng ý chuyển thông tin cho TCTD. Kiểm tra ở đây vì ô tích trên trang có thể bị bỏ qua.
    if (empty($body['consent'])) throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng đồng ý gửi thông tin cá nhân cho tổ chức tín dụng để thẩm định hồ sơ');

    // Hồ sơ có thể gắn với một đơn khách đã đặt cọc trước đó (để cấn trừ tại quầy - AC3.3.1)
    $orderId = null;
    $price = $variant['price'];
    if (str($body, 'order_code') !== '') {
        $order = get_order(parse_code($body['order_code']));
        $item = null;
        foreach ($order['items'] as $i) {
            if ($i['sku'] === $sku) $item = $i;
        }
        if ($order['phone'] !== $phone || !$item) throw new AppError(400, 'VALIDATION_ERROR', 'Mã đơn không khớp số điện thoại hoặc sản phẩm');
        $orderId = $order['id'];
        $price = $item['unit_price'];           // dùng giá đã chốt trong đơn (BR07)
    }
    if (!$orderId) assert_on_sale($sku);    // hồ sơ mới cho máy đã ẩn hoặc ngừng kinh doanh thì không nhận
    if (!$orderId && stock_atp($sku) <= 0) {
        throw new AppError(409, 'STOCK_UNAVAILABLE', 'Máy tạm hết hàng. Vui lòng gửi yêu cầu tìm nguồn hàng trước khi đăng ký trả góp.');
    }
    $loan = $price - (int) round($price * $downPct / 100);

    // NFR02: số CCCD được mã hóa AES-256 trước khi lưu
    $id = db_insert("INSERT INTO installment_application
            (sku, order_id, customer_name, phone, cccd_enc, creditor_code, down_pct, term, call_time, price, loan_amount, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)",
        [$sku, $orderId, $name, $phone, aes_encrypt($cccd), $rate['code'], $downPct, $term, $callTime, $price, $loan, now()]);

    // FR28: chuyển hồ sơ cho nhân viên TCTD (giả lập bằng Email) và báo đội Sale
    notify('EMAIL', $rate['name'], "Hồ sơ trả góp #$id: $name - $phone, khoản vay " . vnd($loan) . ", kỳ hạn $term tháng. Khung giờ gọi: " . ($callTime ?: 'bất kỳ'));
    notify('TELEGRAM', 'Nhóm Sale', "HỒ SƠ TRẢ GÓP #$id\nKhách: $name - $phone\nTCTD: {$rate['name']}, trả trước $downPct%, $term tháng\nXử lý: " . site_path('/admin/installments.html'));
    http_response_code(201);
    return ['application_id' => $id, 'status' => 'PENDING', 'loan_amount' => $loan];
});

// GET /admin/installments  - danh sách hồ sơ cho Sale; CCCD chỉ hiện 3 số cuối
route('GET', '/admin/installments', function ($req) {
    auth('SALE');
    $rows = db_all('SELECT * FROM installment_application ORDER BY id DESC LIMIT 100');
    foreach ($rows as $i => $row) {
        $rows[$i]['cccd_masked'] = mask_cccd($row['cccd_enc']);
        $rows[$i]['order_code'] = $row['order_id'] ? order_code($row['order_id']) : null;
        unset($rows[$i]['cccd_enc']);
    }
    return $rows;
});

// PATCH /installments/applications/:id  { status } hoặc { creditor_switch_to }
// Sale cập nhật kết quả thẩm định do TCTD báo về (FR29, FR30, FR31)
route('PATCH', '/installments/applications/:id', function ($req) {
    $user = auth('SALE');
    $body = $req['body'];

    return db_transaction(function () use ($req, $user, $body) {
        // Khóa dòng hồ sơ: một hồ sơ không thể được duyệt hai lần cùng lúc
        $app = db_one('SELECT * FROM installment_application WHERE id = ? FOR UPDATE', [(int) $req['params']['id']]);
        if (!$app) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy hồ sơ');
        if ($app['status'] === 'APPROVED') throw new AppError(409, 'INVALID_STATE', 'Hồ sơ đã được duyệt');

        // FR31: TCTD A từ chối -> chuyển nhanh hồ sơ sang TCTD B
        if (str($body, 'creditor_switch_to') !== '') {
            $rate = db_one("SELECT * FROM creditor_rate WHERE type = 'FINANCE' AND code = ? AND term = ?", [str($body, 'creditor_switch_to'), $app['term']]);
            if (!$rate) throw new AppError(400, 'VALIDATION_ERROR', 'Tổ chức tín dụng không hợp lệ');
            db_run("UPDATE installment_application SET creditor_code = ?, status = 'PENDING' WHERE id = ?", [$rate['code'], $app['id']]);
            notify('EMAIL', $rate['name'], "Hồ sơ trả góp #{$app['id']} (chuyển từ {$app['creditor_code']}): {$app['customer_name']} - {$app['phone']}, khoản vay " . vnd($app['loan_amount']));
            audit($user['username'], 'INSTALLMENT_SWITCH', 'Hồ sơ #' . $app['id'], "{$app['creditor_code']} -> {$rate['code']}");
            return ['status' => 'PENDING', 'creditor_code' => $rate['code']];
        }

        $status = str($body, 'status');
        if (!in_array($status, ['APPROVED', 'NEED_MORE', 'REJECTED'], true)) throw new AppError(400, 'VALIDATION_ERROR', 'Trạng thái không hợp lệ');

        $orderId = $app['order_id'];
        if ($status === 'APPROVED') {
            // FR30: giữ máy trong kho. Nếu khách chưa có đơn thì tạo đơn nhận tại cửa hàng.
            if (!$orderId) {
                $orderId = create_order(
                    ['items' => [['sku' => $app['sku'], 'qty' => 1]], 'customer_name' => $app['customer_name'],
                     'phone' => $app['phone'], 'delivery_type' => 'PICKUP'],
                    ['staff' => true, 'actor' => $user['username'], 'note' => "Tạo từ hồ sơ trả góp #{$app['id']} đã duyệt"]);
            }
            // Khoản TCTD giải ngân được ghi là một khoản thanh toán của đơn -> Thu ngân chỉ thu phần chênh lệch (BR04)
            $order = get_order($orderId, true);
            // Trong lúc chờ thẩm định, khách có thể đã hủy đơn hoặc chưa đặt cọc: không ghi giải ngân vào đơn đó (sửa ở v1.9.0)
            if (!in_array($order['status'], ['DA_COC', 'DA_THANH_TOAN', 'DA_XAC_NHAN'], true)) {
                throw new AppError(409, 'INVALID_STATE', "Đơn {$order['code']} đang ở trạng thái \"{$order['status_label']}\" nên không duyệt hồ sơ được. "
                    . 'Hãy từ chối hồ sơ này và hướng dẫn khách đăng ký lại');
            }
            $amount = min($app['loan_amount'], $order['remaining']);          // không giải ngân vượt số còn thiếu
            if ($amount > 0) {
                db_run("INSERT INTO payment (order_id, method, amount, status, ref, created_at, paid_at) VALUES (?, 'INSTALLMENT', ?, 'PAID', ?, ?, ?)",
                    [$orderId, $amount, $app['creditor_code'], now(), now()]);
                cancel_pending_qr($orderId);
            }
        }
        db_run('UPDATE installment_application SET status = ?, order_id = ? WHERE id = ?', [$status, $orderId, $app['id']]);

        $messages = [
            'APPROVED'  => 'Hồ sơ trả góp của bạn đã được duyệt. Mời bạn đến cửa hàng ký hợp đồng, đóng khoản trả trước và nhận máy. Mã đơn: ' . ($orderId ? order_code($orderId) : ''),
            'NEED_MORE' => 'Hồ sơ trả góp của bạn cần bổ sung giấy tờ. Nhân viên Minh Trí Mobile sẽ liên hệ hướng dẫn.',
            'REJECTED'  => 'Rất tiếc hồ sơ trả góp chưa được duyệt. Nhân viên Minh Trí Mobile sẽ tư vấn phương án khác.',
        ];
        notify('ZALO', $app['phone'], 'Minh Trí Mobile: ' . $messages[$status]);
        audit($user['username'], 'INSTALLMENT_' . $status, 'Hồ sơ #' . $app['id'], $orderId ? order_code($orderId) : '');
        return ['status' => $status, 'order_code' => $orderId ? order_code($orderId) : null];
    });
});
