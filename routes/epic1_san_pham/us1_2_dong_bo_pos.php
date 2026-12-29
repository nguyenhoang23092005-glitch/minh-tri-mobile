<?php
// EPIC 1 - US1.2: Đồng bộ giá bán và tồn kho từ POS qua Webhook (FR06-FR09)
// Chỉ phần mềm POS có khóa bí mật mới gửi được. Trang giả lập không gửi gói tin này (chỉ xem giá, tồn kho);
// tests/test_ac.php đóng vai POS, tự ký gói tin rồi gửi tới đúng địa chỉ /webhooks/pos.

// ---------------------------------------------------------------------
// POST /webhooks/pos   { event: 'price_changed', sku, price }  hoặc  { event: 'stock_changed', sku, stock }
// ---------------------------------------------------------------------
route('POST', '/webhooks/pos', function ($req) {
    return webhook_pos($req['raw'], $_SERVER['HTTP_X_TIMESTAMP'] ?? '', $_SERVER['HTTP_X_SIGNATURE'] ?? '');
});

function webhook_pos($rawBody, $timestamp, $signature) {
    $data = json_decode($rawBody, true);
    $event = str($data, 'event');
    $sku = str($data, 'sku');

    // 1. Kiểm tra chữ ký HMAC: sai chữ ký thì bỏ qua gói tin và cảnh báo Admin (AC1.2.2)
    if (!verify_webhook($rawBody, $timestamp, $signature)) {
        sync_log('POS', $event ?: '?', 'REJECTED', 'Sai chữ ký');
        app_log('WARN', 'Webhook POS sai chữ ký, đã từ chối');
        notify('TELEGRAM', 'Chủ cửa hàng', 'CẢNH BÁO: Webhook POS sai chữ ký, gói tin đã bị bỏ qua');
        throw new AppError(401, 'UNAUTHENTICATED', 'Chữ ký Webhook không hợp lệ');
    }

    // 2. Kiểm tra dữ liệu
    $variant = db_one('SELECT * FROM product_variant WHERE sku = ?', [$sku]);
    if (!$variant) {
        sync_log('POS', $event ?: '?', 'ERROR', "Không có SKU $sku");
        throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy SKU');
    }

    // 3. Cập nhật giá hoặc tồn kho và ghi lịch sử đồng bộ (FR06, FR07, FR09)
    if ($event === 'price_changed') {
        $price = $data['price'] ?? null;
        if (!is_int($price) || $price <= 0) {
            sync_log('POS', $event, 'ERROR', "$sku: giá không hợp lệ (" . json_encode($price) . ')');
            throw new AppError(400, 'VALIDATION_ERROR', 'Giá bán phải là số nguyên lớn hơn 0');
        }
        db_run('UPDATE product_variant SET price = ? WHERE sku = ?', [$price, $sku]);
        sync_log('POS', $event, 'OK', "$sku: " . vnd($variant['price']) . ' -> ' . vnd($price));
    } elseif ($event === 'stock_changed') {
        $newStock = $data['stock'] ?? null;
        if (!is_int($newStock) || $newStock < 0) {
            sync_log('POS', $event, 'ERROR', "$sku: tồn kho không hợp lệ (" . json_encode($newStock) . ')');
            throw new AppError(400, 'VALIDATION_ERROR', 'Tồn kho phải là số nguyên không âm');
        }
        db_run('UPDATE product_variant SET stock = ? WHERE sku = ?', [$newStock, $sku]);
        sync_log('POS', $event, 'OK', "$sku: tồn {$variant['stock']} -> $newStock");
    } else {
        throw new AppError(400, 'VALIDATION_ERROR', 'Loại sự kiện không được hỗ trợ');
    }

    return ['ok' => true, 'sku' => $sku, 'atp' => max(0, stock_atp($sku))];
}

// GET /admin/sync-logs  - lịch sử đồng bộ POS (FR09)
route('GET', '/admin/sync-logs', function ($req) {
    auth('ADMIN');
    return db_all('SELECT * FROM sync_log ORDER BY id DESC LIMIT 100');
});
