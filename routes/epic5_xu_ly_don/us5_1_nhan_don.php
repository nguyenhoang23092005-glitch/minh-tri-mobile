<?php
// EPIC 5 - US5.1: Hàng đợi đơn của Sale, nhận xử lý đơn và đo thời gian gọi xác nhận (FR64-FR68)
// Tin nhắn báo đơn mới gửi từ services/order_service.php (notify_sale); nhắc quá hạn ở services/jobs.php.

// GET /admin/orders  - danh sách đơn kèm thời gian chờ để hiển thị SLA
route('GET', '/admin/orders', function ($req) {
    auth('SALE', 'KHO', 'THUNGAN');
    $list = [];
    foreach (db_all('SELECT id FROM customer_order ORDER BY id DESC LIMIT 200') as $row) {
        $o = get_order($row['id']);
        $waiting = $o['notified_at'] && !$o['called_at'] && in_array($o['status'], ['DA_COC', 'DA_THANH_TOAN'], true);
        $list[] = [
            'id' => $o['id'], 'code' => $o['code'], 'customer_name' => $o['customer_name'], 'phone' => $o['phone'],
            'delivery_type' => $o['delivery_type'], 'address' => $o['address'],
            'status' => $o['status'], 'status_label' => $o['status_label'], 'total' => $o['total'], 'paid' => $o['paid'], 'remaining' => $o['remaining'],
            'items' => $o['items'], 'claimed_by' => $o['claimed_by'], 'notified_at' => $o['notified_at'], 'called_at' => $o['called_at'],
            'created_at' => $o['created_at'],
            'waiting_seconds' => $waiting ? time() - to_time($o['notified_at']) : null,
            'sla_seconds' => $o['called_at'] && $o['notified_at'] ? to_time($o['called_at']) - to_time($o['notified_at']) : null,
        ];
    }
    return ['sla_minutes' => config('SALE_SLA_MINUTES'), 'orders' => $list];
});

// POST /orders/:id/claim  - Sale bấm "Nhận xử lý đơn"; chỉ người bấm đầu tiên nhận được (FR66)
route('POST', '/orders/:id/claim', function ($req) {
    $user = auth('SALE');
    $id = parse_code($req['params']['id']);
    // Một câu UPDATE có điều kiện: CSDL bảo đảm chỉ một người ghi được tên mình vào đơn còn trống
    $changed = db_run('UPDATE customer_order SET claimed_by = ?
                       WHERE id = ? AND claimed_by IS NULL', [$user['username'], $id]);
    if ($changed === 0) {
        $order = get_order($id);     // báo 404 nếu không có đơn
        throw new AppError(409, 'ALREADY_CLAIMED', "Đơn đã có người nhận xử lý ({$order['claimed_by']})");
    }
    audit($user['username'], 'ORDER_CLAIM', order_code($id), 'Nhận xử lý đơn');
    return ['ok' => true, 'claimed_by' => $user['username']];
});

// POST /orders/:id/called  - Sale bấm "Đã gọi xác nhận"; hệ thống đo thời gian phản hồi (FR67)
route('POST', '/orders/:id/called', function ($req) {
    $user = auth('SALE');
    return db_transaction(function () use ($req, $user) {
        $order = get_order(parse_code($req['params']['id']), true);
        if ($order['claimed_by'] !== $user['username'] && $user['role'] !== 'ADMIN') {
            throw new AppError(403, 'FORBIDDEN', 'Bạn cần bấm "Nhận xử lý đơn" trước khi xác nhận đã gọi');
        }
        change_status($order['id'], 'DA_XAC_NHAN', $user['username'], 'Đã gọi xác nhận với khách');
        db_run('UPDATE customer_order SET called_at = ? WHERE id = ?', [now(), $order['id']]);
        $seconds = time() - to_time($order['notified_at']);
        return ['ok' => true, 'sla_seconds' => $seconds, 'within_sla' => $seconds <= config('SALE_SLA_MINUTES') * 60];
    });
});
