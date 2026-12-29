<?php
// EPIC 1 - US1.3: Yêu cầu tìm nguồn hàng khi tồn kho khả dụng = 0, tặng Voucher khi không có hàng (FR11-FR15, BR02)

const SOURCING_PER_DAY = 5;        // R10: mỗi số điện thoại gửi tối đa 5 yêu cầu tìm hàng trong 24 giờ (v1.9.0)

// Tên đầy đủ của một biến thể, dùng trong tin nhắn
function variant_name($sku) {
    $v = db_one('SELECT p.model, v.storage, v.color FROM product_variant v
                 JOIN product p ON p.id = v.product_id WHERE v.sku = ?', [$sku]);
    return $v ? "{$v['model']} {$v['storage']} {$v['color']}" : $sku;
}

// POST /sourcing-requests  { sku, name, phone }  - khách gửi yêu cầu (FR12, FR13)
route('POST', '/sourcing-requests', function ($req) {
    $sku = str($req['body'], 'sku');
    $name = limit(trim(str($req['body'], 'name')), 100, 'Họ tên');
    $phone = str($req['body'], 'phone');

    $variant = db_one('SELECT sku FROM product_variant WHERE sku = ?', [$sku]);
    if (!$variant) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy sản phẩm');
    assert_on_sale($sku);                    // sản phẩm đã ẩn hoặc ngừng kinh doanh thì không nhận yêu cầu mới
    if ($name === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập họ tên');
    if (!is_phone($phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Số điện thoại phải gồm 10 chữ số và bắt đầu bằng 0');

    return db_transaction(function () use ($sku, $name, $phone) {
        stock_lock([$sku]);          // hai yêu cầu cho cùng một mẫu máy lần lượt được xử lý (không tạo trùng)
        if (stock_atp($sku) > 0) throw new AppError(400, 'VALIDATION_ERROR', 'Sản phẩm đang còn hàng, bạn có thể đặt mua ngay');

        // Gộp yêu cầu trùng: mỗi (SĐT, biến thể) chỉ có 1 yêu cầu đang mở (BR10)
        $open = db_one("SELECT * FROM sourcing_request WHERE sku = ? AND phone = ? AND status = 'OPEN' LIMIT 1", [$sku, $phone]);
        if ($open) return ['id' => $open['id'], 'sla_deadline' => $open['sla_deadline'], 'merged' => true];

        // Chặn gửi hàng loạt để làm phiền Kho hoặc để chờ hết hạn lấy voucher
        $sent = (int) db_value('SELECT COUNT(*) FROM sourcing_request WHERE phone = ? AND created_at > ?', [$phone, add_minutes(-24 * 60)]);
        if ($sent >= SOURCING_PER_DAY) {
            throw new AppError(429, 'TOO_MANY_ATTEMPTS', 'Số điện thoại này đã gửi ' . SOURCING_PER_DAY . ' yêu cầu trong 24 giờ qua. Vui lòng gọi cửa hàng để được hỗ trợ');
        }

        $minutes = config('SOURCING_SLA_MINUTES');
        $deadline = add_minutes($minutes);
        $id = db_insert("INSERT INTO sourcing_request (sku, customer_name, phone, status, sla_deadline, created_at)
                         VALUES (?, ?, ?, 'OPEN', ?, ?)", [$sku, $name, $phone, $deadline, now()]);

        // Cảnh báo ưu tiên cao cho Kho và Sale kèm hạn SLA
        notify('TELEGRAM', 'Nhóm Kho + Sale',
            "KHẨN - TÌM NGUỒN HÀNG #$id\nMáy: " . variant_name($sku) . "\nKhách: $name - $phone\n" .
            "Hạn phản hồi: $minutes phút\nXử lý: " . site_path('/admin/sourcing.html'));
        http_response_code(201);
        return ['id' => $id, 'sla_deadline' => $deadline];
    });
});

// GET /sourcing-requests/:id  - trang của khách hỏi lại kết quả để hiển thị đồng hồ đếm ngược
route('GET', '/sourcing-requests/:id', function ($req) {
    // Kèm giá trị và hạn dùng của voucher đền bù (nếu có) để trang của khách ghi rõ voucher giảm bao nhiêu
    $row = db_one('SELECT r.id, r.status, r.sla_deadline, r.order_id, r.voucher_code, v.value AS voucher_value, v.expires_at AS voucher_expires_at
                   FROM sourcing_request r LEFT JOIN voucher v ON v.code = r.voucher_code WHERE r.id = ?', [(int) $req['params']['id']]);
    if (!$row) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy yêu cầu');
    return $row;
});

// GET /admin/sourcing-requests  - danh sách cho Kho và Sale
route('GET', '/admin/sourcing-requests', function ($req) {
    auth('KHO', 'SALE');
    $rows = db_all('SELECT r.*, v.value AS voucher_value, v.expires_at AS voucher_expires_at
                    FROM sourcing_request r LEFT JOIN voucher v ON v.code = r.voucher_code ORDER BY r.id DESC LIMIT 100');
    foreach ($rows as $i => $row) {
        $rows[$i]['product_name'] = variant_name($row['sku']);
    }
    return $rows;
});

// PATCH /sourcing-requests/:id  { status: 'found' | 'not_found' }  - Kho/Sale trả kết quả (FR14, FR15)
route('PATCH', '/sourcing-requests/:id', function ($req) {
    $user = auth('KHO', 'SALE');
    $answer = str($req['body'], 'status');

    return db_transaction(function () use ($req, $user, $answer) {
        // Khóa dòng yêu cầu: Kho và Sale cùng bấm trả lời thì chỉ một người xử lý được
        $request = db_one('SELECT * FROM sourcing_request WHERE id = ? FOR UPDATE', [(int) $req['params']['id']]);
        if (!$request) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy yêu cầu');
        if ($request['status'] !== 'OPEN') throw new AppError(409, 'INVALID_STATE', 'Yêu cầu này đã được xử lý');

        if ($answer === 'found') {
            // Kho nhập máy vừa điều chuyển về (trên thực tế POS sẽ báo qua Webhook stock_changed)
            db_run('UPDATE product_variant SET stock = stock + 1 WHERE sku = ?', [$request['sku']]);
            sync_log('KHO', 'sourcing_found', 'OK', "{$request['sku']}: +1 máy cho yêu cầu #{$request['id']}");

            // Tạo sẵn đơn và giữ máy cho đúng khách đã yêu cầu
            $hold = config('SOURCING_HOLD_MINUTES');
            $orderId = create_order(
                ['items' => [['sku' => $request['sku'], 'qty' => 1]], 'customer_name' => $request['customer_name'],
                 'phone' => $request['phone'], 'delivery_type' => 'PICKUP'],
                ['holdMinutes' => $hold, 'actor' => $user['username'], 'note' => "Tạo từ yêu cầu tìm hàng #{$request['id']}"]);
            db_run("UPDATE sourcing_request SET status = 'FOUND', order_id = ?, closed_at = ? WHERE id = ?", [$orderId, now(), $request['id']]);

            // FR14: gửi khách đường link đặt cọc giữ máy
            notify('ZALO', $request['phone'],
                'Minh Trí Mobile đã tìm được ' . variant_name($request['sku']) . ' cho bạn. ' .
                "Đặt cọc giữ máy trong $hold phút tại: " . site_path("/payment.html?order=$orderId") . ' (đơn ' . order_code($orderId) . ')');
            audit($user['username'], 'SOURCING_FOUND', 'Yêu cầu tìm hàng #' . $request['id'], 'Tạo đơn ' . order_code($orderId));
            return ['status' => 'FOUND', 'order_id' => $orderId, 'order_code' => order_code($orderId)];
        }

        if ($answer === 'not_found') {
            close_without_stock($request, 'NOT_FOUND', $user['username']);
            return db_one('SELECT status, voucher_code FROM sourcing_request WHERE id = ?', [$request['id']]);
        }

        throw new AppError(400, 'VALIDATION_ERROR', 'status phải là found hoặc not_found');
    });
});
