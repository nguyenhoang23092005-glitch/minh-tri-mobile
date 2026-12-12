<?php
// EPIC 5 - US5.2: Kho đóng gói, gán IMEI, video và bàn giao vận chuyển - mức cơ bản (FR69-FR72, BR01)

// POST /orders/:id/shipments  { imeis: [...], packing_video_url, carrier, tracking_no }
route('POST', '/orders/:id/shipments', function ($req) {
    $user = auth('KHO');
    $body = $req['body'];
    $imeis = isset($body['imeis']) && is_array($body['imeis']) ? array_values($body['imeis']) : null;
    $video = limit(trim(str($body, 'packing_video_url')), 500, 'Link video đóng gói');
    $carrier = limit(trim(str($body, 'carrier')), 50, 'Đơn vị vận chuyển');
    $trackingNo = limit(trim(str($body, 'tracking_no')), 50, 'Mã vận đơn');

    $order = db_transaction(function () use ($req, $user, $imeis, $video, $carrier, $trackingNo) {
        $order = get_order(parse_code($req['params']['id']), true);

        if ($order['delivery_type'] === 'PICKUP') throw new AppError(409, 'INVALID_STATE', 'Đơn nhận tại cửa hàng do Thu ngân hoàn tất');
        // BR01: phải có IMEI của từng máy và video đóng gói trước khi tạo vận đơn
        if (!valid_imeis($imeis, $order)) throw new AppError(400, 'VALIDATION_ERROR', 'Cần nhập IMEI 15 chữ số cho từng máy trong đơn');
        if ($video === '') throw new AppError(400, 'VALIDATION_ERROR', 'Cần đính kèm link video đóng gói (BR01)');
        if ($carrier === '' || $trackingNo === '') throw new AppError(400, 'VALIDATION_ERROR', 'Cần chọn đơn vị vận chuyển và nhập mã vận đơn');

        change_status($order['id'], 'DA_DONG_GOI', $user['username'], 'Đã gán IMEI và video đóng gói');
        foreach ($order['items'] as $i => $item) {
            db_run('UPDATE order_item SET imei = ? WHERE id = ?', [$imeis[$i], $item['id']]);
        }
        db_run('INSERT INTO shipment (order_id, carrier, tracking_no, packing_video_url, created_at) VALUES (?, ?, ?, ?, ?)',
            [$order['id'], $carrier, $trackingNo, $video, now()]);
        stock_sell($order['id']);                                                    // xuất kho: trừ tồn vật lý
        change_status($order['id'], 'DANG_GIAO', $user['username'], "$carrier - $trackingNo");
        return $order;
    });

    // FR72: gửi khách mã vận đơn và link video đóng gói
    notify('ZALO', $order['phone'], "Minh Trí Mobile: đơn {$order['code']} đã bàn giao $carrier, mã vận đơn $trackingNo. Video đóng gói: $video");
    return ['ok' => true, 'status' => 'DANG_GIAO'];
});

// POST /orders/:id/delivered  - giao thành công, đơn vị vận chuyển đã thu hộ phần còn lại (COD)
route('POST', '/orders/:id/delivered', function ($req) {
    $user = auth('KHO');
    $order = db_transaction(function () use ($req, $user) {
        $order = get_order(parse_code($req['params']['id']), true);
        if ($order['status'] !== 'DANG_GIAO') throw new AppError(409, 'INVALID_STATE', 'Chỉ xác nhận giao thành công cho đơn đang giao');
        change_status($order['id'], 'HOAN_TAT', $user['username'], 'Giao thành công, đã đồng kiểm');
        if ($order['remaining'] > 0) {
            db_run("INSERT INTO payment (order_id, method, amount, status, ref, created_at) VALUES (?, 'COD', ?, 'PAID', ?, ?)",
                [$order['id'], $order['remaining'], 'Thu hộ COD', now()]);
        }
        activate_warranty($order['id']);
        return $order;
    });

    notify('ZALO', $order['phone'], "Minh Trí Mobile: đơn {$order['code']} đã giao thành công" .
        ($order['remaining'] > 0 ? ', thu hộ ' . vnd($order['remaining']) . '.' : '.') . ' Cảm ơn bạn đã mua hàng.');
    return ['ok' => true, 'status' => 'HOAN_TAT'];
});
