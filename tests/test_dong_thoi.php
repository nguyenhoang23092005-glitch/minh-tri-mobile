<?php
// Thử nghiệm NFR04 (không bán âm) với các yêu cầu THẬT SỰ đồng thời.
// Cần chạy Website trên Apache (XAMPP), vì máy chủ "php -S" mỗi lúc chỉ xử lý một yêu cầu:
//     php tests/test_dong_thoi.php http://localhost/minh-tri-mobile-php
//
// Kịch bản: POS báo một mẫu máy chỉ còn 1 chiếc -> 30 khách cùng bấm thanh toán trong cùng một lúc
//           -> phải có đúng 1 khách giữ được máy, 29 khách còn lại nhận thông báo hết hàng (mã 409).
//
// Lưu ý: script tạo 30 đơn thử trong CSDL đang chạy. Xong có thể nạp lại dữ liệu mẫu bằng: php database/reset.php

if (PHP_SAPI !== 'cli') exit('Chi chay bang dong lenh');
if (!extension_loaded('curl')) {
    echo "Can bat extension curl trong php.ini\n";
    exit(1);
}
if (function_exists('sapi_windows_cp_set')) sapi_windows_cp_set(65001);

$BASE = rtrim($argv[1] ?? 'http://localhost/minh-tri-mobile-php', '/') . '/api/v1';
const CUSTOMERS = 30;
const SKU = 'IP15PM-512-TN';

function request($method, $url, $body = null, $headers = []) {
    global $BASE;
    $ch = curl_init($BASE . $url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    return $ch;
}
function call($method, $url, $body = null) {
    $ch = request($method, $url, $body);
    $text = curl_exec($ch);
    return ['status' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'data' => json_decode((string) $text, true)];
}
// Đóng vai phần mềm POS: gửi gói tin có chữ ký báo tồn kho mới
function pos_stock($sku, $stock) {
    $secret = (require dirname(__DIR__) . '/config.php')['WEBHOOK_SECRET'];
    $body = ['event' => 'stock_changed', 'sku' => $sku, 'stock' => $stock];
    $time = (string) time();
    $signature = hash_hmac('sha256', $time . '.' . json_encode($body), $secret);
    $ch = request('POST', '/webhooks/pos', $body, ['X-Timestamp: ' . $time, 'X-Signature: sha256=' . $signature]);
    curl_exec($ch);
    if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
        echo "Website không nhận gói tin POS. Khóa WEBHOOK_SECRET của script và của Website phải giống nhau.\n";
        exit(1);
    }
}
function variant() {
    $state = call('GET', '/sim/state')['data'];
    foreach ($state['variants'] ?? [] as $v) {
        if ($v['sku'] === SKU) return $v;
    }
    echo "Không đọc được dữ liệu. Kiểm tra lại địa chỉ Website: {$GLOBALS['BASE']}\n";
    exit(1);
}

// 1. Đặt tồn kho trên POS sao cho tồn khả dụng (ATP) của mẫu máy đúng bằng 1
$v = variant();
pos_stock(SKU, $v['stock'] - $v['atp'] + 1);
echo SKU . ': tồn khả dụng trước khi thử = ' . variant()['atp'] . "\n";

// 2. Mỗi khách tạo một đơn (chưa giữ hàng)
$orders = [];
for ($i = 1; $i <= CUSTOMERS; $i++) {
    $r = call('POST', '/orders', [
        'items' => [['sku' => SKU, 'qty' => 1]], 'customer_name' => "Khách thử $i",
        'phone' => sprintf('09%08d', $i), 'delivery_type' => 'PICKUP',
    ]);
    if ($r['status'] !== 201) {
        echo 'Không tạo được đơn thử: ' . ($r['data']['error']['message'] ?? 'lỗi ' . $r['status']) . "\n";
        exit(1);
    }
    $orders[] = $r['data'];
}

// 3. Tất cả cùng bấm "Thanh toán" (tạo mã QR = giữ hàng) trong cùng một lúc
$multi = curl_multi_init();
$handles = [];
foreach ($orders as $order) {
    $handles[] = $ch = request('POST', "/orders/{$order['order_id']}/payments/qr", new stdClass());
    curl_multi_add_handle($multi, $ch);
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.1);
} while ($running > 0);

// 4. Đếm kết quả
$count = [];
foreach ($handles as $ch) {
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $count[$status] = ($count[$status] ?? 0) + 1;
}
$atp = variant()['atp'];
echo 'Số khách giữ được máy (mã 200): ' . ($count[200] ?? 0) . "\n";
echo 'Số khách nhận báo hết hàng (mã 409): ' . ($count[409] ?? 0) . "\n";
echo 'Số yêu cầu lỗi khác: ' . (CUSTOMERS - ($count[200] ?? 0) - ($count[409] ?? 0)) . "\n";
echo "Tồn khả dụng sau khi thử = $atp\n";

$ok = ($count[200] ?? 0) === 1 && ($count[409] ?? 0) === CUSTOMERS - 1 && $atp === 0;
echo $ok ? "KẾT QUẢ: ĐẠT - chỉ 1 khách giữ được máy cuối cùng, không bán âm\n" : "KẾT QUẢ: KHÔNG ĐẠT\n";
exit($ok ? 0 : 1);
