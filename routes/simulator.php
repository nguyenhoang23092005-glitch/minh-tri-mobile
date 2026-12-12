<?php
// CÔNG CỤ GIẢ LẬP dùng khi demo và kiểm thử (không thuộc sản phẩm thật).
// Vì đồ án không có phần mềm POS và tài khoản ngân hàng thật, module này đóng vai "hệ thống bên ngoài":
// tự ký gói tin bằng khóa bí mật rồi đưa vào đúng hàm xử lý Webhook của Website (webhook_pos ở US1.2, webhook_bank ở US3.2),
// với cùng nội dung và chữ ký mà POS/ngân hàng thật sẽ gửi tới /api/v1/webhooks/pos và /api/v1/webhooks/bank.

// Ký một gói tin rồi giao cho hàm xử lý Webhook. Kết quả gồm mã HTTP và nội dung mà bên gửi sẽ nhận được.
// (Gọi thẳng hàm thay vì gửi qua mạng, vì máy chủ thử nghiệm "php -S" mỗi lúc chỉ phục vụ được một yêu cầu.)
function send_webhook($name, $payload, $badSignature) {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $timestamp = (string) time();
    $signature = $badSignature ? 'chu-ky-gia-mao' : sign($timestamp, $body);
    try {
        $response = $name === 'pos'
            ? webhook_pos($body, $timestamp, 'sha256=' . $signature)
            : webhook_bank($body, $timestamp, 'sha256=' . $signature);
        return ['http_status' => 200, 'response' => $response];
    } catch (AppError $e) {
        return ['http_status' => $e->status, 'response' => ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]];
    }
}

// POST /sim/pos  { sku, price, stock, bad_signature }  - "nhân viên đổi giá/tồn kho trên POS"
route('POST', '/sim/pos', function ($req) {
    $body = $req['body'];
    $sku = str($body, 'sku');
    $bad = !empty($body['bad_signature']);
    $current = db_one('SELECT price, stock FROM product_variant WHERE sku = ?', [$sku]);
    $has = function ($key) use ($body) {
        return isset($body[$key]) && $body[$key] !== '';
    };

    if (!$has('price') && !$has('stock')) throw new AppError(400, 'VALIDATION_ERROR', 'Hãy nhập giá bán mới hoặc tồn kho mới');

    // Gửi một sự kiện; kết quả kèm theo gói tin đã gửi (sent) để trang giả lập hiển thị
    $send = function ($payload) use ($bad) {
        return send_webhook('pos', $payload, $bad) + ['sent' => $payload];
    };
    $priceEvent = ['event' => 'price_changed', 'sku' => $sku, 'price' => num($body['price'] ?? null)];
    $stockEvent = ['event' => 'stock_changed', 'sku' => $sku, 'stock' => num($body['stock'] ?? null)];

    // Thử trường hợp giả mạo: luôn gửi đúng một gói tin sai chữ ký (kể cả khi giá, tồn kho không đổi) để xem Website từ chối
    if ($bad) return [$send($has('price') ? $priceEvent : $stockEvent)];

    $results = [];
    // POS chỉ gửi sự kiện cho giá trị thật sự thay đổi
    if ($has('price') && (!$current || $priceEvent['price'] !== $current['price'])) $results[] = $send($priceEvent);
    if ($has('stock') && (!$current || $stockEvent['stock'] !== $current['stock'])) $results[] = $send($stockEvent);
    return $results;         // danh sách rỗng: giá và tồn kho giống hiện tại nên POS không gửi sự kiện nào
});

// POST /sim/bank  { order_code, amount, bank_txn_id, bad_signature }  - "khách chuyển khoản thành công"
route('POST', '/sim/bank', function ($req) {
    $body = $req['body'];
    $payload = [
        'bank_txn_id' => str($body, 'bank_txn_id') ?: 'FT' . (int) (microtime(true) * 1000) . random_int(100, 999),
        'amount' => num($body['amount'] ?? null),
        'content' => 'MTM' . parse_code($body['order_code'] ?? ''),
        'paid_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $result = send_webhook('bank', $payload, !empty($body['bad_signature']));
    $result['sent'] = $payload;
    return $result;
});

// GET /sim/state  - dữ liệu cho trang giả lập: biến thể, mã QR đang chờ, tin nhắn đã gửi
route('GET', '/sim/state', function ($req) {
    $variants = db_all('SELECT v.sku, p.model, v.storage, v.color, v.price, v.stock
                        FROM product_variant v JOIN product p ON p.id = v.product_id ORDER BY p.id, v.price, v.sku');
    foreach ($variants as $i => $v) {
        $variants[$i]['atp'] = max(0, stock_atp($v['sku']));
    }
    $pending = db_all("SELECT id, order_id, amount, expires_at FROM payment
                       WHERE method = 'QR' AND status = 'PENDING' ORDER BY id DESC");
    foreach ($pending as $i => $p) {
        $pending[$i]['order_code'] = order_code($p['order_id']);
    }
    $messages = db_all('SELECT * FROM message_log ORDER BY id DESC LIMIT 40');
    return ['variants' => $variants, 'pending' => $pending, 'messages' => $messages];
});

// GET /sim/messages?recipient=  - tin nhắn gửi tới một người nhận (dùng cho kiểm thử, ví dụ đọc OTP)
route('GET', '/sim/messages', function ($req) {
    return db_all('SELECT * FROM message_log WHERE recipient = ? ORDER BY id DESC LIMIT 20', [str($req['query'], 'recipient')]);
});
