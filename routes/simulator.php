<?php
// CÔNG CỤ GIẢ LẬP dùng khi demo và kiểm thử (không thuộc sản phẩm thật).
// - Phần mềm POS: nhân viên tìm máy để XEM giá và tồn kho, không sửa được gì (dữ liệu lấy từ GET /sim/state).
// - Ngân hàng: tự ký gói tin bằng khóa bí mật rồi đưa vào hàm webhook_bank (US3.2), với cùng nội dung
//   và chữ ký mà ngân hàng thật sẽ gửi tới /api/v1/webhooks/bank.
// - Tin nhắn: hiện các tin mà hệ thống đã gửi.

// Ký gói tin rồi giao cho hàm xử lý Webhook ngân hàng. Kết quả gồm mã HTTP và nội dung mà ngân hàng sẽ nhận được.
// (Gọi thẳng hàm thay vì gửi qua mạng, vì máy chủ thử nghiệm "php -S" mỗi lúc chỉ phục vụ được một yêu cầu.)
function send_bank_webhook($payload, $badSignature) {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $timestamp = (string) time();
    $signature = $badSignature ? 'chu-ky-gia-mao' : sign($timestamp, $body);
    try {
        return ['http_status' => 200, 'response' => webhook_bank($body, $timestamp, 'sha256=' . $signature)];
    } catch (AppError $e) {
        return ['http_status' => $e->status, 'response' => ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]];
    }
}

// POST /sim/bank  { order_code, amount, bank_txn_id, bad_signature }  - "khách chuyển khoản thành công"
route('POST', '/sim/bank', function ($req) {
    $body = $req['body'];
    $payload = [
        'bank_txn_id' => str($body, 'bank_txn_id') ?: 'FT' . (int) (microtime(true) * 1000) . random_int(100, 999),
        'amount' => num($body['amount'] ?? null),
        'content' => 'MTM' . parse_code($body['order_code'] ?? ''),
        'paid_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    $result = send_bank_webhook($payload, !empty($body['bad_signature']));
    $result['sent'] = $payload;
    return $result;
});

// GET /sim/state  - dữ liệu cho trang giả lập: giá và tồn kho từng biến thể (chỉ xem), mã QR đang chờ, tin nhắn đã gửi
route('GET', '/sim/state', function ($req) {
    $variants = db_all('SELECT v.sku, p.brand, p.model, v.storage, v.color, v.`condition`, v.battery, v.price, v.stock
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
