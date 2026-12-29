<?php
// Kiểm thử tự động theo Acceptance Criteria (AC) ở Bước 2.   Chạy:  php tests/test_ac.php
// Script tự bật một máy chủ thử nghiệm (cổng 8999, CSDL riêng "<tên CSDL>_test", thời gian chờ rút ngắn),
// gọi API giống như trình duyệt, so kết quả với AC rồi in ĐẠT / KHÔNG ĐẠT.
// CSDL đang dùng để demo không bị đụng tới.

if (PHP_SAPI !== 'cli') exit('Chi chay bang dong lenh');
if (!extension_loaded('curl') || !extension_loaded('pdo_mysql')) {
    echo "Can bat extension curl va pdo_mysql trong php.ini de chay kiem thu\n";
    exit(1);
}
if (function_exists('sapi_windows_cp_set')) sapi_windows_cp_set(65001);     // để cửa sổ lệnh Windows hiện đúng tiếng Việt
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);     // phép kiểm đọc phải trường không có thì tính là KHÔNG ĐẠT, không in cảnh báo

$ROOT = dirname(__DIR__);
$config = require $ROOT . '/config.php';

const PORT = 8999;
const BASE = 'http://127.0.0.1:' . PORT . '/api/v1';
define('TEST_DB', $config['DB_NAME'] . '_test');
define('TEST_BACKUP_DIR', sys_get_temp_dir() . '/mtm-test-backup');     // bản sao lưu lúc kiểm thử không lẫn với bản thật

$passed = 0;
$failed = 0;

function check($name, $condition) {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo '  ĐẠT        ' . $name . "\n";
    } else {
        $failed++;
        echo '  KHÔNG ĐẠT  ' . $name . "\n";
    }
}

// ---------------- Gọi API ----------------
function request($method, $url, $body, $headers) {
    $ch = curl_init(BASE . $url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    return $ch;
}
function result($ch, $text) {
    return ['status' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'data' => json_decode((string) $text, true)];
}
function to_json($body) {
    return $body === null ? null : ($body === [] ? '{}' : json_encode($body));
}
function call($method, $url, $body = null, $token = null) {
    $ch = request($method, $url, to_json($body), $token ? ['Authorization: Bearer ' . $token] : []);
    return result($ch, curl_exec($ch));
}
// Gọi API với tư cách khách hàng đã đăng nhập (token của khách nằm ở header X-Customer-Token)
function customer_call($method, $url, $body, $customerToken) {
    $ch = request($method, $url, to_json($body), $customerToken ? ['X-Customer-Token: ' . $customerToken] : []);
    return result($ch, curl_exec($ch));
}
function get($url, $token = null) {
    return call('GET', $url, null, $token);
}
function post($url, $body = [], $token = null) {
    return call('POST', $url, $body, $token);
}
// Gửi nhiều yêu cầu POST cùng một lúc (để thử trường hợp hai khách bấm cùng lúc)
function post_together($urls) {
    $multi = curl_multi_init();
    $handles = [];
    foreach ($urls as $url) {
        $handles[] = $ch = request('POST', $url, '{}', []);
        curl_multi_add_handle($multi, $ch);
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running > 0);
    $results = [];
    foreach ($handles as $ch) $results[] = result($ch, curl_multi_getcontent($ch));
    return $results;
}
// Gọi thẳng một Webhook qua HTTP với chữ ký tự tính (đóng vai POS/ngân hàng thật)
function webhook($name, $payload, $secret, $age = 0, $signed = true) {
    $body = json_encode($payload);
    $timestamp = (string) (time() - $age);
    $headers = $signed ? ['X-Timestamp: ' . $timestamp, 'X-Signature: sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret)] : [];
    $ch = request('POST', '/webhooks/' . $name, $body, $headers);
    return result($ch, curl_exec($ch));
}
// Đóng vai phần mềm POS: báo giá hoặc tồn kho mới của một SKU
function pos_price($sku, $price, $secret = null) {
    global $config;
    return webhook('pos', ['event' => 'price_changed', 'sku' => $sku, 'price' => $price], $secret ?? $config['WEBHOOK_SECRET']);
}
function pos_stock($sku, $stock) {
    global $config;
    return webhook('pos', ['event' => 'stock_changed', 'sku' => $sku, 'stock' => $stock], $config['WEBHOOK_SECRET']);
}

// ---------------- Hàm phụ ----------------
function login($username, $password) {
    return post('/auth/login', ['username' => $username, 'password' => $password])['data']['token'];
}
function variant_of($productId, $sku) {
    return get("/products/$productId/variants/$sku")['data'];
}
function messages_to($recipient) {
    return get('/sim/messages?recipient=' . rawurlencode($recipient))['data'];
}
// Có tin nhắn nào gửi tới $recipient chứa đủ các đoạn chữ $parts hay không
function has_message($recipient, ...$parts) {
    foreach (messages_to($recipient) as $m) {
        $ok = true;
        foreach ($parts as $part) $ok = $ok && strpos($m['content'], (string) $part) !== false;
        if ($ok) return true;
    }
    return false;
}
// Đọc mã OTP trong tin nhắn SMS gửi tới số điện thoại
function otp_of($phone) {
    foreach (messages_to($phone) as $m) {
        if (preg_match('/OTP.* là (\d{6})/u', $m['content'], $match)) return $match[1];
    }
    return '';
}
// Tìm phần tử đầu tiên trong danh sách có $key = $value
function find($list, $key, $value) {
    foreach ((array) $list as $item) {
        if ($item[$key] === $value) return $item;
    }
    return null;
}
// Đặt hàng + tạo QR + giả lập chuyển khoản đúng số tiền
function order_and_pay($input) {
    $order = post('/orders', $input)['data'];
    $qr = post("/orders/{$order['order_id']}/payments/qr")['data'];
    post('/sim/bank', ['order_code' => $order['order_code'], 'amount' => $qr['amount']]);
    return $order;
}
function ms($since) {
    return (int) round((microtime(true) - $since) * 1000);
}

function main($config) {
    $admin = login('admin', 'admin123');
    $sale1 = login('sale1', '123456');
    $sale2 = login('sale2', '123456');
    $kho = login('kho1', '123456');
    $cashier = login('thungan1', '123456');
    $mkt = login('mkt1', '123456');

    // ================================================================
    echo "\nSPRINT 1 - Danh mục, đồng bộ POS, phân quyền, nội dung\n";
    // ================================================================

    // ---- US6.1 / AC6.1.1: phân quyền, ẩn giá nhập ----
    $r = post('/auth/login', ['username' => 'sale1', 'password' => 'sai-mat-khau']);
    check('US6.1  Đăng nhập sai mật khẩu bị từ chối (401)', $r['status'] === 401);
    $r = get('/admin/products');
    check('US6.1  Chưa đăng nhập không vào được trang quản trị (401)', $r['status'] === 401);
    $r = get('/admin/products', $sale1);
    $hidden = $r['status'] === 200;
    foreach ($r['data'] as $p) {
        foreach ($p['variants'] as $v) $hidden = $hidden && !array_key_exists('cost_price', $v) && !array_key_exists('gross_profit', $v);
    }
    check('AC6.1.1  Sale không nhận được trường cost_price', $hidden);
    $r = get('/admin/reports/profit', $sale1);
    check('AC6.1.1  Sale gọi báo cáo lợi nhuận nhận 403', $r['status'] === 403 && $r['data']['error']['code'] === 'FORBIDDEN');
    $r = get('/admin/reports/profit', $kho);
    check('AC6.1.1  Kho gọi báo cáo lợi nhuận nhận 403', $r['status'] === 403);
    $r = get('/admin/products', $admin);
    check('AC6.1.1  Admin thấy giá nhập và lợi nhuận gộp', $r['data'][0]['variants'][0]['cost_price'] > 0 && array_key_exists('gross_profit', $r['data'][0]['variants'][0]));

    // ---- US1.1 / AC1.1.1, AC1.1.2 ----
    $r = get('/products/1');
    $v256 = find($r['data']['variants'], 'sku', 'IP15PM-256-TN');
    $v512 = find($r['data']['variants'], 'sku', 'IP15PM-512-TN');
    check('AC1.1.1  Biến thể 256GB giá 25.000.000đ, 512GB giá 30.000.000đ', $v256['price'] === 25000000 && $v512['price'] === 30000000);
    check('AC1.1.1  Mỗi biến thể có nhãn tồn kho riêng', $v256['stock_label'] === 'Còn hàng tại cửa hàng' && $v256['atp'] === 3);
    check('BR06     API công khai không lộ giá nhập', strpos(json_encode($r['data']), 'cost_price') === false);
    $r = get('/products?brand=Apple&condition=' . rawurlencode('Likenew 99%') . '&price_min=20000000&price_max=30000000');
    check('AC1.1.2  Lọc Apple + Likenew 99% + 20-30 triệu chỉ trả SKU đúng điều kiện',
        count($r['data']) === 1 && count($r['data'][0]['variants']) === 1 && $r['data'][0]['variants'][0]['sku'] === 'IP15PM-256-TD-LN' && $r['data'][0]['variants'][0]['battery'] === 92);
    $r = get('/products?brand=Nokia');
    check('AC1.1.2  Không có kết quả thì trả danh sách rỗng', is_array($r['data']) && count($r['data']) === 0);

    // ---- US1.2 / AC1.2.1, AC1.2.2 ----
    $orderA = post('/orders', ['items' => [['sku' => 'IP15PM-256-TN', 'qty' => 1]], 'customer_name' => 'Khách A', 'phone' => '0900000001', 'delivery_type' => 'PICKUP', 'pay_option' => 'FULL'])['data'];
    $t0 = microtime(true);
    $r = pos_price('IP15PM-256-TN', 24500000);
    $priceNow = variant_of(1, 'IP15PM-256-TN')['price'];
    check('AC1.2.1  Đổi giá trên POS -> Website cập nhật (' . ms($t0) . ' ms, yêu cầu dưới 5 giây)', $r['status'] === 200 && $priceNow === 24500000 && ms($t0) < 5000);
    $r = get("/orders/{$orderA['order_id']}/public");
    check('AC1.2.1  Đơn đã tạo vẫn giữ giá 25.000.000đ (BR07)', $r['data']['total'] === 25000000);
    $r = get('/admin/sync-logs', $admin);
    $logged = false;
    foreach ($r['data'] as $l) $logged = $logged || ($l['event'] === 'price_changed' && $l['status'] === 'OK');
    check('FR09     Có ghi Sync Log cho lần đổi giá', $logged);
    $r = pos_price('IP15PM-256-TN', 1000, 'khoa-gia-mao');
    check('AC1.2.2  Webhook POS sai chữ ký bị từ chối (401), giá không đổi', $r['status'] === 401 && variant_of(1, 'IP15PM-256-TN')['price'] === 24500000);
    check('AC1.2.2  Có cảnh báo gửi Chủ cửa hàng', has_message('Chủ cửa hàng', 'Webhook POS sai chữ ký'));
    $r = pos_price('IP15PM-256-TN', 0);
    check('AC1.2.2  Giá <= 0 bị từ chối (400 VALIDATION_ERROR)', $r['status'] === 400 && $r['data']['error']['code'] === 'VALIDATION_ERROR');
    $r = pos_stock('IP15PM-256-TN', -1);
    check('AC1.2.2  Tồn kho âm bị từ chối (400)', $r['status'] === 400);
    pos_price('IP15PM-256-TN', 25000000);

    // ---- US1.4 / AC1.4.1 ----
    $r = call('PUT', '/admin/products/6/content', ['description' => 'Mô tả mới do Marketing cập nhật'], $mkt);
    check('AC1.4.1  Marketing cập nhật mô tả sản phẩm thành công', $r['status'] === 200 && get('/products/6')['data']['description'] === 'Mô tả mới do Marketing cập nhật');
    $r = call('PUT', '/admin/products/6/content', ['price' => 1], $mkt);
    check('AC1.4.1  Marketing sửa giá bị từ chối (403), giá không đổi', $r['status'] === 403 && variant_of(6, 'RENO11-256-XANH')['price'] === 9500000);
    $r = call('PUT', '/admin/products/6/content', ['description' => 'x'], $sale1);
    check('US1.4    Sale không có quyền sửa nội dung (403)', $r['status'] === 403);
    $r = get('/admin/audit-logs', $admin);
    $logged = false;
    foreach ($r['data'] as $l) $logged = $logged || ($l['action'] === 'PRODUCT_CONTENT' && $l['username'] === 'mkt1');
    check('FR83     Thay đổi nội dung được ghi Audit Log', $logged);

    // ================================================================
    echo "\nSPRINT 2 - Đặt hàng, VietQR, thông báo, tìm nguồn hàng, tra cứu/hủy đơn\n";
    // ================================================================

    // ---- US3.1 / AC3.1.1 ----
    $provinceInput = ['items' => [['sku' => 'IP15PM-256-TD-LN', 'qty' => 1]], 'customer_name' => 'Khách Tỉnh', 'phone' => '0900000002', 'delivery_type' => 'PROVINCE', 'address' => 'Đà Nẵng'];
    $r = post('/orders', $provinceInput);
    check('AC3.1.1  Đơn đi tỉnh phải đồng ý quy định đồng kiểm (400 nếu chưa tích)', $r['status'] === 400);
    $r = post('/orders/quote', $provinceInput);
    check('AC3.1.1  Máy 20.000.000đ đi tỉnh: cọc 1.000.000đ (5%), còn lại 19.000.000đ + phí vận chuyển', $r['data']['deposit_amount'] === 1000000 && $r['data']['later_amount'] === 19000000 + $r['data']['shipping_fee']);
    $orderB = post('/orders', $provinceInput + ['accept_terms' => true])['data'];
    check('AC3.1.1  Tạo đơn thành công, mã đơn dạng MTM-xxxx', preg_match('/^MTM-\d{4}$/', $orderB['order_code']) === 1 && $orderB['deposit_amount'] === 1000000);
    $r = post('/orders', ['items' => [['sku' => 'IP15PM-256-TN', 'qty' => 1]], 'customer_name' => 'A', 'phone' => '123']);
    check('US3.1    Số điện thoại sai định dạng bị từ chối (400)', $r['status'] === 400);

    // ---- US3.2 / AC3.2.1 ----
    $atpBefore = variant_of(1, 'IP15PM-256-TD-LN')['atp'];
    $qrB = post("/orders/{$orderB['order_id']}/payments/qr")['data'];
    check('AC3.2.1  Mã QR khóa đúng số tiền 1.000.000đ và nội dung gắn mã đơn',
        $qrB['amount'] === 1000000 && $qrB['content'] === 'MTM' . $orderB['order_id']
        && strpos($qrB['qr_text'], 'So tien: 1000000 VND') !== false && strpos($qrB['qr_text'], 'Noi dung: MTM' . $orderB['order_id']) !== false);
    check('BR05     Tồn khả dụng bị trừ ngay khi sinh mã QR', variant_of(1, 'IP15PM-256-TD-LN')['atp'] === $atpBefore - 1);
    $r = post('/sim/bank', ['order_code' => $orderB['order_code'], 'amount' => 1000000, 'bad_signature' => true]);
    check('AC3.2.1  Webhook ngân hàng sai chữ ký bị từ chối (401), đơn chưa đổi trạng thái', $r['data']['http_status'] === 401 && get("/orders/{$orderB['order_id']}/public")['data']['status'] === 'CHO_THANH_TOAN');
    $t0 = microtime(true);
    $r = post('/sim/bank', ['order_code' => $orderB['order_code'], 'amount' => 1000000, 'bank_txn_id' => 'FT-TEST-001']);
    $statusB = get("/orders/{$orderB['order_id']}/public")['data'];
    check('AC3.2.1  Chuyển đúng tiền -> gạch nợ tự động, đơn "Đã cọc" (' . ms($t0) . ' ms, yêu cầu dưới 5 giây)', $r['data']['response']['status'] === 'deposited' && $statusB['status'] === 'DA_COC' && $statusB['paid'] === 1000000);
    $r = post('/sim/bank', ['order_code' => $orderB['order_code'], 'amount' => 1000000, 'bank_txn_id' => 'FT-TEST-001']);
    check('AC3.2.1  Gói tin gửi lặp chỉ ghi nhận một lần (idempotent)', $r['data']['response']['status'] === 'duplicate_ignored' && get("/orders/{$orderB['order_id']}/public")['data']['paid'] === 1000000);

    // ---- FR46: thanh toán lệch ----
    $orderC = post('/orders', ['items' => [['sku' => 'A55-128-XANH', 'qty' => 1]], 'customer_name' => 'Khách C', 'phone' => '0900000003', 'delivery_type' => 'PICKUP'])['data'];
    $qrC = post("/orders/{$orderC['order_id']}/payments/qr")['data'];
    $r = post('/sim/bank', ['order_code' => $orderC['order_code'], 'amount' => $qrC['amount'] - 50000]);
    check('FR46     Chuyển thiếu -> đơn "Thanh toán lệch", ghi đúng số tiền thực nhận', $r['data']['response']['status'] === 'amount_mismatch' && get("/orders/{$orderC['order_id']}/public")['data']['status'] === 'THANH_TOAN_LECH');
    $r = get('/cashier/orders?q=' . $orderC['order_code'], $cashier)['data'][0];
    $mismatch = find($r['payments'], 'status', 'MISMATCH');
    $r = post("/cashier/payments/{$mismatch['id']}/confirm", [], $cashier);
    check('FR46     Thu ngân xác nhận -> đơn "Đã cọc" với số tiền thực nhận', $r['data']['status'] === 'DA_COC' && $r['data']['paid'] === $qrC['amount'] - 50000);

    // ---- NFR04 / PoC TC2: hai khách cùng giữ máy cuối cùng ----
    $d1 = post('/orders', ['items' => [['sku' => 'IP15PM-512-TN', 'qty' => 1]], 'customer_name' => 'Khách D1', 'phone' => '0900000004', 'delivery_type' => 'PICKUP'])['data'];
    $d2 = post('/orders', ['items' => [['sku' => 'IP15PM-512-TN', 'qty' => 1]], 'customer_name' => 'Khách D2', 'phone' => '0900000005', 'delivery_type' => 'PICKUP'])['data'];
    $both = post_together(["/orders/{$d1['order_id']}/payments/qr", "/orders/{$d2['order_id']}/payments/qr"]);
    $codes = [$both[0]['status'], $both[1]['status']];
    sort($codes);
    check('NFR04    Còn 1 máy, 2 khách cùng đặt: chỉ 1 người giữ được máy, người kia nhận 409', $codes === [200, 409] && variant_of(1, 'IP15PM-512-TN')['atp'] === 0);
    $winner = $both[0]['status'] === 200 ? $d1 : $d2;
    post('/sim/bank', ['order_code' => $winner['order_code'], 'amount' => $both[0]['status'] === 200 ? $both[0]['data']['amount'] : $both[1]['data']['amount']]);

    // ---- US5.1 / AC5.1.1 ----
    check('AC5.1.1  Đơn cọc thành công -> có thông báo gửi nhóm Sale kèm mã đơn và link', has_message('Nhóm Sale', $orderB['order_code'], '/admin/orders.html'));
    $r = post("/orders/{$orderB['order_id']}/claim", [], $sale1);
    check('AC5.1.1  Sale 1 bấm "Nhận xử lý đơn" thành công', $r['status'] === 200);
    $r = post("/orders/{$orderB['order_id']}/claim", [], $sale2);
    check('FR66     Sale 2 nhận cùng đơn bị từ chối (409)', $r['status'] === 409 && $r['data']['error']['code'] === 'ALREADY_CLAIMED');
    $r = post("/orders/{$orderB['order_id']}/called", [], $sale2);
    check('FR66     Sale 2 không được xác nhận đơn của Sale 1 (403)', $r['status'] === 403);
    $r = post("/orders/{$orderB['order_id']}/called", [], $sale1);
    check('FR67     "Đã gọi xác nhận" -> đo được thời gian phản hồi, đơn chuyển trạng thái', $r['status'] === 200 && $r['data']['within_sla'] === true && get("/orders/{$orderB['order_id']}/public")['data']['status'] === 'DA_XAC_NHAN');

    // ---- BR05: hết hạn giữ hàng; AC5.1.1: nhắc lần 2 (cùng chờ) ----
    $orderE = post('/orders', ['items' => [['sku' => 'MI14-256-DEN', 'qty' => 1]], 'customer_name' => 'Khách E', 'phone' => '0900000006', 'delivery_type' => 'PICKUP'])['data'];
    post("/orders/{$orderE['order_id']}/payments/qr");
    $atpHeld = variant_of(5, 'MI14-256-DEN')['atp'];
    echo "  ... chờ 9 giây để kiểm tra hết hạn QR và nhắc SLA (thời gian đã rút ngắn cho kiểm thử)\n";
    sleep(9);
    $r = get("/orders/{$orderE['order_id']}/public")['data'];
    check('BR05     Quá hạn chưa chuyển khoản -> đơn tự hủy, máy trả về tồn khả dụng', $r['status'] === 'DA_HUY' && variant_of(5, 'MI14-256-DEN')['atp'] === $atpHeld + 1);
    check('AC5.1.1  Quá SLA chưa gọi -> Bot nhắc lần 2, gắn thẻ Trưởng nhóm Sale và Chủ cửa hàng', has_message('Nhóm Sale', 'NHẮC LẦN 2', $orderC['order_code'], '@ChuCuaHang'));

    // ---- US1.3 / AC1.3.1 - AC1.3.4 ----
    $t0 = microtime(true);
    pos_stock('IP15-128-HONG', 0);
    $r = variant_of(2, 'IP15-128-HONG');
    check('AC1.3.1  POS bán máy cuối -> nhãn đổi sang "Tạm hết", hiện nút tìm nguồn hàng (' . ms($t0) . ' ms)', $r['atp'] === 0 && strpos($r['stock_label'], 'Tạm hết') === 0);
    $r = post('/sourcing-requests', ['sku' => 'IP15PM-256-TN', 'name' => 'Khách', 'phone' => '0901111111']);
    check('US1.3    Máy còn hàng thì không nhận yêu cầu tìm nguồn hàng (400)', $r['status'] === 400);
    $req1 = post('/sourcing-requests', ['sku' => 'IP15-128-HONG', 'name' => 'Khách Tìm Hàng', 'phone' => '0901111111']);
    check('AC1.3.2  Gửi yêu cầu -> tạo bản ghi có hạn SLA', $req1['status'] === 201 && strtotime($req1['data']['sla_deadline']) > time());
    check('AC1.3.2  Cảnh báo ưu tiên cao gửi nhóm Kho + Sale', has_message('Nhóm Kho + Sale', 'KHẨN', '#' . $req1['data']['id']));
    $r = post('/sourcing-requests', ['sku' => 'IP15-128-HONG', 'name' => 'Khách Tìm Hàng', 'phone' => '0901111111']);
    check('BR10     Yêu cầu trùng (cùng SĐT, cùng biến thể) được gộp', $r['data']['merged'] === true && $r['data']['id'] === $req1['data']['id']);
    $r = call('PATCH', "/sourcing-requests/{$req1['data']['id']}", ['status' => 'found'], $kho);
    check('AC1.3.3  Kho xác nhận tìm được hàng -> tạo đơn giữ máy cho khách', $r['data']['status'] === 'FOUND' && strpos($r['data']['order_code'], 'MTM-') === 0);
    check('AC1.3.3  Khách nhận tin Zalo kèm link đặt cọc', has_message('0901111111', '/payment.html?order=' . $r['data']['order_id']));
    check('AC1.3.3  Máy vừa tìm được đang được giữ cho khách (ATP = 0)', variant_of(2, 'IP15-128-HONG')['atp'] === 0);

    $req2 = post('/sourcing-requests', ['sku' => 'IP15-128-XANH', 'name' => 'Khách Hai', 'phone' => '0902222222']);
    $r = call('PATCH', "/sourcing-requests/{$req2['data']['id']}", ['status' => 'not_found'], $kho);
    $voucher = $r['data']['voucher_code'];
    check('AC1.3.4  Kho báo hết nguồn -> tự sinh voucher xin lỗi', $r['data']['status'] === 'NOT_FOUND' && preg_match('/^XL[0-9A-F]{6}$/', (string) $voucher) === 1);
    check('AC1.3.4  Khách nhận tin xin lỗi kèm mã voucher và mức giảm', has_message('0902222222', $voucher, 'giảm 300.000đ', 'hạn dùng đến'));
    $req3 = post('/sourcing-requests', ['sku' => 'MI14-512-TRANG', 'name' => 'Khách Ba', 'phone' => '0903333333']);
    $req4 = post('/sourcing-requests', ['sku' => 'MI14-512-TRANG', 'name' => 'Khách Hai', 'phone' => '0902222222']);
    echo "  ... chờ 5 giây để kiểm tra quá hạn SLA tìm nguồn hàng\n";
    sleep(5);
    $r = get("/sourcing-requests/{$req3['data']['id']}")['data'];
    check('AC1.3.4  Quá hạn SLA -> hệ thống tự đóng yêu cầu và tặng voucher', $r['status'] === 'EXPIRED' && !empty($r['voucher_code']) && $r['voucher_value'] === 300000);
    $r = get("/sourcing-requests/{$req4['data']['id']}")['data'];
    check('BR10     Cùng SĐT trong 30 ngày không nhận voucher đền bù lần 2', $r['status'] === 'EXPIRED' && $r['voucher_code'] === null);
    $cart = ['items' => [['sku' => 'A55-256-TIM', 'qty' => 1]], 'delivery_type' => 'PICKUP'];
    $r = post('/orders/quote', $cart + ['phone' => '0902222222', 'voucher_code' => $voucher]);
    check('BR10     Áp voucher đúng SĐT -> giảm 300.000đ', $r['status'] === 200 && $r['data']['discount'] === 300000 && $r['data']['total'] === 9900000 - 300000);
    $r = post('/orders/quote', $cart + ['phone' => '0909999999', 'voucher_code' => $voucher]);
    check('BR10     Voucher dùng sai SĐT bị từ chối (400)', $r['status'] === 400 && $r['data']['error']['code'] === 'VOUCHER_INVALID');

    // ---- US3.4 / AC3.4.1, AC3.4.2 ----
    $r = post('/orders/track/otp', ['order_code' => $orderC['order_code'], 'phone' => '0909999999']);
    check('AC3.4.1  Mã đơn và SĐT không khớp -> "Không tìm thấy đơn hàng" (404)', $r['status'] === 404);
    post('/orders/track/otp', ['order_code' => $orderC['order_code'], 'phone' => '0900000003']);
    $otp = otp_of('0900000003');
    $r = get("/orders/track?order_code={$orderC['order_code']}&otp=000000");
    check('AC3.4.1  Sai OTP bị từ chối (401)', $r['status'] === 401);
    $r = get("/orders/track?order_code={$orderC['order_code']}&otp=$otp");
    check('AC3.4.1  Đúng OTP -> xem trạng thái và dòng thời gian xử lý', $r['status'] === 200 && $r['data']['status'] === 'DA_COC' && count($r['data']['history']) >= 4 && $r['data']['can_cancel'] === true);
    $atpC = variant_of(4, 'A55-128-XANH')['atp'];
    $r = post("/orders/{$orderC['order_id']}/cancel", ['otp' => $otp, 'reason' => 'Đổi ý']);
    check('AC3.4.2  Hủy đơn đã cọc chưa xuất kho -> "Đã hủy", tạo yêu cầu hoàn đúng số tiền đã thu', $r['status'] === 200 && $r['data']['refund_amount'] === $qrC['amount'] - 50000);
    check('AC3.4.2  Máy được trả về tồn khả dụng', variant_of(4, 'A55-128-XANH')['atp'] === $atpC + 1);
    $r = find(get('/cashier/refunds', $cashier)['data'], 'order_code', $orderC['order_code']);
    check('AC3.4.2  Thu ngân thấy yêu cầu "Chờ hoàn tiền"', $r !== null && $r['status'] === 'PENDING');
    $r = post("/cashier/refunds/{$r['id']}/done", [], $cashier);
    check('BR08     Thu ngân xác nhận đã hoàn tiền, khách nhận tin nhắn', $r['status'] === 200 && has_message('0900000003', 'đã hoàn'));

    // ================================================================
    echo "\nSPRINT 3 - Trả góp, thu ngân tại quầy, đóng gói cơ bản\n";
    // ================================================================

    // ---- US2.1 / AC2.1.1 ----
    $r = post('/installments/estimate', ['price' => 25000000, 'type' => 'FINANCE', 'down_pct' => 30, 'term' => 6]);
    check('AC2.1.1  Giá 25.000.000đ, trả trước 30%: trả trước 7.500.000đ, vay 17.500.000đ', $r['data']['down'] === 7500000 && $r['data']['loan'] === 17500000);
    $higher = count($r['data']['offers']) === 3;
    foreach ($r['data']['offers'] as $o) $higher = $higher && $o['monthly'] > 17500000 / 6;
    check('AC2.1.1  Bảng so sánh 3 công ty tài chính kèm dòng lưu ý', $higher && strpos($r['data']['disclaimer'], 'Tổ chức tín dụng') !== false);
    $hc = find($r['data']['offers'], 'code', 'HOMECREDIT');
    check('US2.1    Công thức: gốc/kỳ + lãi phẳng + phí thu hộ', $hc['monthly'] === (int) round(17500000 / 6 + 17500000 * $hc['rate'] / 100 + $hc['fee']));

    // ---- US2.2 / AC2.2.1 ----
    $r = post('/installments/estimate', ['price' => 25000000, 'type' => 'CARD', 'bank' => 'TECHCOMBANK', 'term' => 12]);
    check('AC2.2.1  Trả góp thẻ 12 tháng: 25.000.000đ / 12 = 2.083.333đ/tháng, có phí chuyển đổi', $r['data']['monthly'] === 2083333 && $r['data']['fee'] === 1000000 && $r['data']['diff'] === $r['data']['fee']);

    // ---- FR21: Admin cấu hình lãi suất ----
    $hc6 = null;
    foreach (get('/admin/creditor-rates', $admin)['data'] as $x) {
        if ($x['code'] === 'HOMECREDIT' && $x['term'] === 6) $hc6 = $x;
    }
    $r = call('PUT', "/admin/creditor-rates/{$hc6['id']}", ['rate' => 2, 'fee' => $hc6['fee']], $admin);
    $after = find(post('/installments/estimate', ['price' => 25000000, 'type' => 'FINANCE', 'down_pct' => 30, 'term' => 6])['data']['offers'], 'code', 'HOMECREDIT');
    check('FR21     Admin đổi lãi suất trên trang quản trị -> bảng tính dùng lãi suất mới', $r['status'] === 200 && $after['rate'] == 2 && $after['monthly'] > $hc['monthly']);
    $r = call('PUT', "/admin/creditor-rates/{$hc6['id']}", ['rate' => 1], $sale1);
    check('FR21     Sale không được sửa lãi suất (403)', $r['status'] === 403);

    // ---- US2.3 / AC2.3.1 ----
    $applyInput = ['sku' => 'S24U-256-XAM', 'name' => 'Khách Trả Góp', 'phone' => '0904444444', 'cccd' => '012345678901', 'creditor' => 'HDSAISON', 'down_pct' => 30, 'term' => 6, 'call_time' => '9h-11h', 'consent' => true];
    $r = post('/installments/applications', ['cccd' => '123'] + $applyInput);
    check('US2.3    Số CCCD sai định dạng bị từ chối (400)', $r['status'] === 400);
    $r = post('/installments/applications', ['consent' => false] + $applyInput);
    check('R07      Khách chưa đồng ý chuyển thông tin cá nhân cho TCTD thì không nhận hồ sơ (400)', $r['status'] === 400);
    $app1 = post('/installments/applications', $applyInput);
    $appId = $app1['data']['application_id'];
    check('AC2.3.1  Gửi hồ sơ -> trạng thái "Chờ thẩm định"', $app1['status'] === 201 && $app1['data']['status'] === 'PENDING' && $app1['data']['loan_amount'] === 16800000);
    check('AC2.3.1  Hồ sơ được chuyển cho HD Saison và báo đội Sale', has_message('HD Saison', '#' . $appId) && has_message('Nhóm Sale', 'HỒ SƠ TRẢ GÓP #' . $appId));
    // Đọc thẳng trong CSDL để chắc chắn số CCCD không được lưu ở dạng rõ
    $pdo = new PDO("mysql:host={$config['DB_HOST']};port={$config['DB_PORT']};charset=utf8mb4", $config['DB_USER'], $config['DB_PASS']);
    $enc = (string) $pdo->query('SELECT cccd_enc FROM `' . TEST_DB . '`.installment_application WHERE id = ' . (int) $appId)->fetchColumn();
    check('NFR02    Số CCCD lưu trong CSDL đã được mã hóa (không còn dạng rõ)', strpos($enc, '012345678901') === false && strpos($enc, ':') !== false);
    $r = find(get('/admin/installments', $sale1)['data'], 'id', $appId);
    check('NFR02    Nhân viên chỉ thấy 3 số cuối CCCD', $r['cccd_masked'] === '*********901' && !array_key_exists('cccd_enc', $r));
    call('PATCH', "/installments/applications/$appId", ['status' => 'REJECTED'], $sale1);
    $r = call('PATCH', "/installments/applications/$appId", ['creditor_switch_to' => 'FECREDIT'], $sale1);
    check('FR31     TCTD A từ chối -> chuyển nhanh hồ sơ sang TCTD B', $r['data']['status'] === 'PENDING' && $r['data']['creditor_code'] === 'FECREDIT' && count(messages_to('FE Credit')) === 1);
    $atpS24 = variant_of(3, 'S24U-256-XAM')['atp'];
    $r = call('PATCH', "/installments/applications/$appId", ['status' => 'APPROVED'], $sale1);
    check('FR30     Hồ sơ được duyệt -> tạo đơn, giữ máy trong kho, nhắn khách đến cửa hàng', strpos((string) $r['data']['order_code'], 'MTM-') === 0 && variant_of(3, 'S24U-256-XAM')['atp'] === $atpS24 - 1 && has_message('0904444444', 'đã được duyệt'));

    // ---- US3.3 / AC3.3.1, AC3.3.2 ----
    $orderF = order_and_pay(['items' => [['sku' => 'IP15PM-256-TD-LN', 'qty' => 1]], 'customer_name' => 'Khách F', 'phone' => '0900000007', 'delivery_type' => 'PICKUP']);
    post("/orders/{$orderF['order_id']}/claim", [], $sale1);
    post("/orders/{$orderF['order_id']}/called", [], $sale1);
    $appF = post('/installments/applications', ['sku' => 'IP15PM-256-TD-LN', 'name' => 'Khách F', 'phone' => '0900000007', 'cccd' => '098765432109', 'creditor' => 'HOMECREDIT', 'down_pct' => 30, 'term' => 12, 'order_code' => $orderF['order_code'], 'consent' => true]);
    call('PATCH', "/installments/applications/{$appF['data']['application_id']}", ['status' => 'APPROVED'], $sale1);
    $r = get('/cashier/orders?q=0900000007', $cashier)['data'][0];
    check('AC3.3.1  Nhập SĐT -> 20.000.000 - cọc 1.000.000 - giải ngân 14.000.000 = còn thu 5.000.000đ',
        $r['code'] === $orderF['order_code'] && $r['total'] === 20000000 && $r['paid'] === 15000000 && $r['remaining'] === 5000000);
    $r = post("/cashier/orders/{$orderF['order_id']}/complete", ['imeis' => ['356789012345678']], $cashier);
    check('AC3.3.2  Chưa thu đủ tiền thì không hoàn tất được (422)', $r['status'] === 422);
    post("/orders/{$orderF['order_id']}/payments", ['method' => 'CASH', 'amount' => 2000000], $cashier);
    $r = post("/orders/{$orderF['order_id']}/payments", ['method' => 'CARD', 'amount' => 3000000, 'ref' => 'CHUANCHI-778899'], $cashier);
    check('FR49     Thanh toán nhiều phương thức (tiền mặt + quẹt thẻ) trên cùng một đơn', $r['status'] === 201 && $r['data']['remaining'] === 0 && count($r['data']['payments']) === 4);
    $r = post("/orders/{$orderF['order_id']}/payments", ['method' => 'CASH', 'amount' => 1000], $cashier);
    check('BR09     Không cho thu vượt số tiền còn phải thu (422)', $r['status'] === 422);
    $r = post("/cashier/orders/{$orderF['order_id']}/complete", ['imeis' => ['123']], $cashier);
    check('US3.3    IMEI không đủ 15 chữ số bị từ chối (400)', $r['status'] === 400);
    $stockBefore = find(get('/admin/products', $admin)['data'][0]['variants'], 'sku', 'IP15PM-256-TD-LN')['stock'];
    $r = post("/cashier/orders/{$orderF['order_id']}/complete", ['imeis' => ['356789012345678']], $cashier);
    $stockAfter = find(get('/admin/products', $admin)['data'][0]['variants'], 'sku', 'IP15PM-256-TD-LN')['stock'];
    check('AC3.3.2  Thu đủ + quét IMEI -> đơn "Hoàn tất", kích hoạt bảo hành, xuất kho', $r['data']['status'] === 'HOAN_TAT' && $r['data']['items'][0]['imei'] === '356789012345678' && !empty($r['data']['items'][0]['warranty_until']) && $stockAfter === $stockBefore - 1);
    $r = post('/cashier/orders', ['sku' => 'A55-256-TIM', 'customer_name' => 'Khách Vãng Lai', 'phone' => '0900000008'], $sale1);
    check('US6.1    Sale không được tạo hóa đơn tại quầy (403)', $r['status'] === 403);
    $counter = post('/cashier/orders', ['sku' => 'A55-256-TIM', 'customer_name' => 'Khách Vãng Lai', 'phone' => '0900000008'], $cashier)['data'];
    $qrCounter = post("/cashier/orders/{$counter['id']}/qr", [], $cashier)['data'];
    post('/sim/bank', ['order_code' => $counter['code'], 'amount' => $qrCounter['amount']]);
    $r = post("/cashier/orders/{$counter['id']}/complete", ['imeis' => ['490154203237518']], $cashier);
    check('FR50     Khách mua tại quầy quét QR động -> gạch nợ tự động, hoàn tất đơn', $qrCounter['amount'] === 9900000 && $r['data']['status'] === 'HOAN_TAT' && $r['data']['remaining'] === 0);

    // ---- US5.2 (cơ bản) + AC3.4.3 + BR11 ----
    $r = post("/orders/{$orderB['order_id']}/shipments", ['imeis' => ['356789012345679'], 'carrier' => 'GHTK', 'tracking_no' => 'GHTK123456'], $kho);
    check('BR01     Đơn đi tỉnh thiếu video đóng gói thì không tạo được vận đơn (400)', $r['status'] === 400);
    $r = post("/orders/{$orderB['order_id']}/shipments", ['imeis' => ['356789012345679'], 'packing_video_url' => 'https://drive.example/video-mtm.mp4', 'carrier' => 'GHTK', 'tracking_no' => 'GHTK123456'], $kho);
    check('US5.2    Có IMEI + video + mã vận đơn -> đơn "Đang giao", khách nhận mã vận đơn', $r['data']['status'] === 'DANG_GIAO' && has_message('0900000002', 'GHTK123456'));
    post('/orders/track/otp', ['order_code' => $orderB['order_code'], 'phone' => '0900000002']);
    $otpB = otp_of('0900000002');
    $r = post("/orders/{$orderB['order_id']}/cancel", ['otp' => $otpB]);
    check('AC3.4.3  Đơn đang giao: khách không tự hủy được (409)', $r['status'] === 409 && $r['data']['error']['code'] === 'INVALID_STATE');
    $r = post("/orders/{$orderB['order_id']}/delivered", [], $kho);
    $doneB = get("/orders/{$orderB['order_id']}/public")['data'];
    check('US5.2    Giao thành công -> "Hoàn tất", ghi nhận thu hộ COD phần còn lại', $r['status'] === 200 && $doneB['status'] === 'HOAN_TAT' && $doneB['remaining'] === 0);
    $r = post("/orders/{$orderB['order_id']}/called", [], $admin);
    check('BR11     Chuyển trạng thái không hợp lệ bị từ chối (409)', $r['status'] === 409 && $r['data']['error']['code'] === 'INVALID_STATE');
    $r = get('/admin/reports/profit', $admin);
    check('FR80     Admin xem được doanh thu, giá vốn, lợi nhuận gộp của đơn hoàn tất', $r['status'] === 200 && $r['data']['orders'] === 3 && $r['data']['gross_profit'] === $r['data']['revenue'] - $r['data']['cost'] && $r['data']['revenue'] === 20000000 + 9900000 + 20000000);

    // ================================================================
    echo "\nBỔ SUNG - gọi thẳng Webhook qua HTTP (không qua trang giả lập)\n";
    // ================================================================
    // Trang giả lập ngân hàng gọi hàm xử lý Webhook ngay trong máy chủ, nên các phép kiểm dưới đây
    // gửi gói tin tới đúng địa chỉ /webhooks/... như POS và ngân hàng thật sẽ làm.
    $secret = $config['WEBHOOK_SECRET'];
    $r = webhook('pos', ['event' => 'price_changed', 'sku' => 'RENO11-256-XANH', 'price' => 9400000], $secret);
    check('HTTP     Webhook POS ký đúng -> 200, giá trên Website được cập nhật', $r['status'] === 200 && variant_of(6, 'RENO11-256-XANH')['price'] === 9400000);
    $r = webhook('pos', ['event' => 'price_changed', 'sku' => 'RENO11-256-XANH', 'price' => 9500000], $secret, 600);
    check('HTTP     Webhook POS ký đúng nhưng cũ hơn 5 phút bị từ chối (401) - chống phát lại', $r['status'] === 401 && variant_of(6, 'RENO11-256-XANH')['price'] === 9400000);
    $r = webhook('bank', ['bank_txn_id' => 'FT-HTTP-001', 'amount' => 1000, 'content' => 'MTM' . $orderA['order_id']], $secret, 0, false);
    check('HTTP     Webhook ngân hàng không có chữ ký bị từ chối (401)', $r['status'] === 401 && $r['data']['error']['code'] === 'UNAUTHENTICATED');
    $r = webhook('bank', ['bank_txn_id' => 'FT-HTTP-002', 'amount' => 1000, 'content' => 'MTM' . $orderA['order_id']], $secret);
    check('HTTP     Webhook ngân hàng ký đúng, không khớp mã QR nào -> "unmatched", báo Thu ngân', $r['status'] === 200 && $r['data']['status'] === 'unmatched' && has_message('Thu ngân', 'không khớp mã QR nào'));
    webhook('pos', ['event' => 'price_changed', 'sku' => 'RENO11-256-XANH', 'price' => 9500000], $secret);
    // ---- Các lỗi đã sửa ở bản v1.0.1 ----
    echo "\nSỬA LỖI v1.0.1 - kiểm thử hồi quy cho các lỗi đã sửa\n";
    $now = variant_of(6, 'RENO11-256-XANH');
    $r = post('/sim/pos', ['sku' => 'RENO11-256-XANH', 'price' => 1000, 'stock' => 0]);
    check('US1.2    Trang giả lập không sửa được giá, tồn kho (404, dữ liệu không đổi)', $r['status'] === 404 && variant_of(6, 'RENO11-256-XANH') == $now);
    $r = get('/sim/state');
    $v = find($r['data']['variants'], 'sku', 'RENO11-256-XANH');
    check('US1.2    POS giả lập hiện đúng giá, số lượng và không lộ giá nhập', $v['price'] === $now['price'] && $v['atp'] === $now['atp'] && strpos(json_encode($r['data']['variants']), 'cost_price') === false);

    $free = null;                                         // một mẫu máy đang còn hàng
    foreach (get('/products')['data'] as $p) {
        foreach ($p['variants'] as $v) {
            if ($v['atp'] > 0 && !$free) $free = $v;
        }
    }
    $orderG = post('/orders', ['items' => [['sku' => $free['sku'], 'qty' => 1]], 'customer_name' => 'Khách G', 'phone' => '0900000099', 'delivery_type' => 'PICKUP'])['data'];
    $qrG = post("/orders/{$orderG['order_id']}/payments/qr")['data'];
    $r = post("/orders/{$orderG['order_id']}/payments", ['method' => 'CASH', 'amount' => 100000], $cashier);
    check('US3.3    Đơn chưa thanh toán trước thì chưa thu tiền tại quầy được (409)', $r['status'] === 409 && $r['data']['error']['code'] === 'INVALID_STATE');
    post('/sim/bank', ['order_code' => $orderG['order_code'], 'amount' => $qrG['amount']]);
    $r = post("/orders/{$orderG['order_id']}/payments", ['method' => 'CASH', 'amount' => $orderG['total'] - $qrG['amount']], $cashier);
    $paidG = $r['status'] === 201 && $r['data']['remaining'] === 0;
    $r = post("/cashier/orders/{$orderG['order_id']}/complete", ['imeis' => ['356789012345670']], $cashier);
    check('BR11     Thu ngân hoàn tất khi Sale chưa gọi xác nhận -> 409 kèm hướng dẫn việc cần làm',
        $paidG && $r['status'] === 409 && strpos($r['data']['error']['message'], 'Sale chưa gọi xác nhận') !== false);
    check('AC5.1.1  Đường dẫn trong tin nhắn báo đơn mới trỏ đúng trang Đơn hàng', has_message('Nhóm Sale', $orderG['order_code'], "/admin/orders.html#{$orderG['order_code']}"));
    post('/orders/track/otp', ['order_code' => $orderG['order_code'], 'phone' => '0900000099']);
    $otpG = otp_of('0900000099');
    $r = get("/orders/track?order_code={$orderG['order_code']}&otp=$otpG");
    check('US3.4    Tra cứu đơn trả về mã máy để khách đăng ký trả góp phần còn lại',
        $r['data']['items'][0]['sku'] === $free['sku'] && $r['data']['items'][0]['product_id'] === $free['product_id'] && $r['data']['refund_amount'] === 0);
    post("/orders/{$orderG['order_id']}/cancel", ['otp' => $otpG, 'reason' => 'Đổi ý']);
    $r = get("/orders/track?order_code={$orderG['order_code']}&otp=$otpG");
    check('BR08     Đơn đã hủy: tra cứu hiện số tiền sẽ hoàn (cọc + tiền đã thu tại quầy)',
        $r['data']['status'] === 'DA_HUY' && $r['data']['refund_amount'] === $orderG['total'] && $r['data']['refund_done'] === false);
    // ---- Tài khoản khách hàng (bổ sung ở bản v1.1.0, nằm ngoài 6 Epic) ----
    echo "\nTÀI KHOẢN KHÁCH HÀNG (bổ sung v1.1.0)\n";
    $r = post('/customers/register', ['full_name' => 'Nguyễn Thị Khách', 'phone' => '0977000111', 'password' => 'matkhau1']);
    $ctoken = $r['data']['token'] ?? '';
    check('TK01     Tạo tài khoản bằng SĐT + mật khẩu -> 201, nhận token, không trả về mật khẩu',
        $r['status'] === 201 && $ctoken !== '' && $r['data']['customer']['phone'] === '0977000111' && !isset($r['data']['customer']['password_hash']));
    $r = post('/customers/register', ['full_name' => 'Người Khác', 'phone' => '0977000111', 'password' => 'matkhau2']);
    check('TK02     SĐT đã có tài khoản -> 409 PHONE_TAKEN', $r['status'] === 409 && $r['data']['error']['code'] === 'PHONE_TAKEN');
    $r1 = post('/customers/register', ['full_name' => 'An', 'phone' => '12345', 'password' => 'matkhau1']);
    $r2 = post('/customers/register', ['full_name' => 'An', 'phone' => '0977000222', 'password' => '123']);
    check('TK03     SĐT sai định dạng hoặc mật khẩu dưới 6 ký tự -> 400', $r1['status'] === 400 && $r2['status'] === 400);
    $r1 = post('/customers/login', ['phone' => '0977000111', 'password' => 'sai-mat-khau']);
    $r2 = post('/customers/login', ['phone' => '0977000111', 'password' => 'matkhau1']);
    check('TK04     Đăng nhập: sai mật khẩu -> 401, đúng -> nhận token', $r1['status'] === 401 && $r2['status'] === 200 && !empty($r2['data']['token']));
    $r1 = get('/customers/me');
    $r2 = customer_call('GET', '/customers/me', null, $ctoken);
    check('TK05     Hồ sơ: chưa đăng nhập -> 401, đã đăng nhập -> đúng tài khoản', $r1['status'] === 401 && $r2['status'] === 200 && $r2['data']['full_name'] === 'Nguyễn Thị Khách');
    $r1 = get('/admin/orders', $ctoken);
    $r2 = get('/admin/products', $ctoken);
    check('TK06     Token của khách không dùng được cho API quản trị (401)', $r1['status'] === 401 && $r2['status'] === 401);

    $buy = ['items' => [['sku' => $free['sku'], 'qty' => 1]], 'customer_name' => 'Nguyễn Thị Khách', 'phone' => '0977000111',
            'delivery_type' => 'CITY', 'address' => '12 Lê Lợi, Quận 1'];
    $mine = customer_call('POST', '/orders', $buy, $ctoken)['data'];
    $guest = post('/orders', ['delivery_type' => 'PICKUP'] + $buy)['data'];          // cùng SĐT nhưng không đăng nhập
    $list = customer_call('GET', '/customers/me/orders', null, $ctoken);
    check('TK07     "Đơn hàng của tôi" chỉ gồm đơn đặt khi đang đăng nhập',
        $list['status'] === 200 && count($list['data']) === 1 && $list['data'][0]['order_code'] === $mine['order_code']);
    check('TK08     Địa chỉ giao hàng lần đầu được nhớ vào tài khoản', customer_call('GET', '/customers/me', null, $ctoken)['data']['address'] === '12 Lê Lợi, Quận 1');
    $r1 = customer_call('GET', "/customers/me/orders/{$mine['order_code']}", null, $ctoken);
    $r2 = customer_call('GET', "/customers/me/orders/{$guest['order_code']}", null, $ctoken);
    check('TK09     Xem chi tiết đơn của mình không cần OTP; đơn không thuộc tài khoản -> 404',
        $r1['status'] === 200 && $r1['data']['status'] === 'MOI_TAO' && count($r1['data']['history']) >= 1 && $r2['status'] === 404);
    $other = post('/customers/register', ['full_name' => 'Trần Văn Lạ', 'phone' => '0977000333', 'password' => 'matkhau3'])['data']['token'];
    $r1 = customer_call('POST', "/customers/me/orders/{$mine['order_code']}/cancel", ['reason' => 'Thử'], $other);
    $r2 = customer_call('POST', "/customers/me/orders/{$mine['order_code']}/cancel", ['reason' => 'Đổi ý'], $ctoken);
    $r3 = customer_call('GET', "/customers/me/orders/{$mine['order_code']}", null, $ctoken);
    check('TK10     Hủy đơn của mình không cần OTP; tài khoản khác không hủy được (404)',
        $r1['status'] === 404 && $r2['status'] === 200 && $r3['data']['status'] === 'DA_HUY');
    $r = customer_call('PATCH', '/customers/me', ['full_name' => 'Nguyễn Thị Khách Mới', 'address' => '5 Trần Phú'], $ctoken);
    check('TK11     Sửa họ tên và địa chỉ mặc định', $r['status'] === 200 && $r['data']['full_name'] === 'Nguyễn Thị Khách Mới' && $r['data']['address'] === '5 Trần Phú');
    $r1 = customer_call('POST', '/customers/me/password', ['old_password' => 'sai', 'new_password' => 'matkhaumoi'], $ctoken);
    $r2 = customer_call('POST', '/customers/me/password', ['old_password' => 'matkhau1', 'new_password' => 'matkhaumoi'], $ctoken);
    $r3 = post('/customers/login', ['phone' => '0977000111', 'password' => 'matkhaumoi']);
    check('TK12     Đổi mật khẩu: phải đúng mật khẩu hiện tại; đăng nhập được bằng mật khẩu mới',
        $r1['status'] === 400 && $r2['status'] === 200 && $r3['status'] === 200);
    // ---- Quản lý nhân viên (bổ sung ở bản v1.2.0, chỉ Chủ cửa hàng) ----
    echo "\nQUẢN LÝ NHÂN VIÊN (bổ sung v1.2.0)\n";
    $staffApi = function ($method, $url, $body, $token) {
        $ch = request($method, $url, to_json($body), $token ? ['Authorization: Bearer ' . $token] : []);
        return result($ch, curl_exec($ch));
    };
    $r1 = get('/admin/staff', $sale1);
    $r2 = get('/admin/staff', $admin);
    check('NV01     Danh sách nhân viên: Sale -> 403, Chủ cửa hàng xem được, không lộ mật khẩu',
        $r1['status'] === 403 && $r2['status'] === 200 && count($r2['data']) >= 6 && !isset($r2['data'][0]['password_hash']));
    $r = post('/admin/staff', ['username' => 'sale9', 'full_name' => 'Lê Văn Mới', 'role' => 'SALE', 'password' => 'matkhau9'], $admin);
    $newId = $r['data']['id'] ?? 0;
    $t9 = login('sale9', 'matkhau9');
    check('NV02     Tạo tài khoản nhân viên mới -> 201, đăng nhập được, dùng được quyền Sale',
        $r['status'] === 201 && $r['data']['active'] === true && $t9 && get('/admin/installments', $t9)['status'] === 200);
    $r1 = post('/admin/staff', ['username' => 'sale9', 'full_name' => 'Trùng Tên', 'role' => 'KHO', 'password' => 'matkhau9'], $admin);
    $r2 = post('/admin/staff', ['username' => 'Tên Có Dấu', 'full_name' => 'A B', 'role' => 'KHO', 'password' => 'matkhau9'], $admin);
    $r3 = post('/admin/staff', ['username' => 'kho9', 'full_name' => 'A B', 'role' => 'GIAMDOC', 'password' => 'matkhau9'], $admin);
    $r4 = post('/admin/staff', ['username' => 'kho9', 'full_name' => 'A B', 'role' => 'KHO', 'password' => '123'], $admin);
    $r5 = post('/admin/staff', ['username' => 'kho9', 'full_name' => 'A B', 'role' => 'KHO', 'password' => 'matkhau9'], $sale1);
    check('NV03     Trùng tên đăng nhập -> 409; tên, vai trò, mật khẩu sai -> 400; Sale tạo tài khoản -> 403',
        $r1['status'] === 409 && $r1['data']['error']['code'] === 'USERNAME_TAKEN' && $r2['status'] === 400 && $r3['status'] === 400 && $r4['status'] === 400 && $r5['status'] === 403);
    $r = $staffApi('PATCH', "/admin/staff/$newId", ['role' => 'THUNGAN'], $admin);
    check('NV04     Đổi vai trò có hiệu lực ngay với token đang dùng (Sale -> Thu ngân: mất quyền hồ sơ trả góp, có quyền hoàn tiền)',
        $r['status'] === 200 && $r['data']['role'] === 'THUNGAN' && get('/admin/installments', $t9)['status'] === 403 && get('/cashier/refunds', $t9)['status'] === 200);
    $r = $staffApi('PATCH', "/admin/staff/$newId", ['password' => 'matkhaumoi9'], $admin);
    check('NV05     Đặt lại mật khẩu: mật khẩu cũ hết dùng được, mật khẩu mới đăng nhập được',
        $r['status'] === 200 && post('/auth/login', ['username' => 'sale9', 'password' => 'matkhau9'])['status'] === 401 && login('sale9', 'matkhaumoi9'));
    $r = $staffApi('PATCH', "/admin/staff/$newId", ['active' => false], $admin);
    $r1 = post('/auth/login', ['username' => 'sale9', 'password' => 'matkhaumoi9']);
    $r2 = get('/cashier/refunds', $t9);
    check('NV06     Khóa tài khoản: không đăng nhập được và token đang dùng bị từ chối ngay (401)',
        $r['status'] === 200 && $r['data']['active'] === false && $r1['status'] === 401 && $r2['status'] === 401);
    $r = $staffApi('PATCH', "/admin/staff/$newId", ['active' => true], $admin);
    check('NV07     Mở khóa: đăng nhập lại được', $r['status'] === 200 && (bool) login('sale9', 'matkhaumoi9'));
    $adminId = 0;
    foreach (get('/admin/staff', $admin)['data'] as $row) {
        if ($row['username'] === 'admin') $adminId = $row['id'];
    }
    $r1 = $staffApi('PATCH', "/admin/staff/$adminId", ['active' => false], $admin);
    $r2 = $staffApi('PATCH', "/admin/staff/$adminId", ['role' => 'SALE'], $admin);
    check('NV08     Chủ cửa hàng không tự khóa và không tự hạ vai trò của mình (409)', $r1['status'] === 409 && $r2['status'] === 409);
    $logs = get('/admin/audit-logs', $admin)['data'];
    $actions = array_column($logs, 'action');
    $details = implode(' | ', array_column($logs, 'detail'));
    check('NV09     Nhật ký ghi việc tạo, đổi vai trò, khóa, đặt lại mật khẩu và không chứa mật khẩu',
        in_array('STAFF_CREATE', $actions, true) && in_array('STAFF_UPDATE', $actions, true)
        && strpos($details, 'Khóa tài khoản') !== false && strpos($details, 'Đặt lại mật khẩu') !== false && strpos($details, 'matkhaumoi9') === false);
    $staffApi('PATCH', "/admin/staff/$newId", ['active' => false], $admin);
    $quick = get('/auth/quick-logins');
    $names = array_column((array) $quick['data'], 'username');
    check('NV10     Danh sách cho ô điền nhanh: chỉ tên đăng nhập và vai trò, không có tài khoản bị khóa, không có mật khẩu',
        $quick['status'] === 200 && in_array('admin', $names, true) && !in_array('sale9', $names, true)
        && array_keys($quick['data'][0]) === ['username', 'role']);
    $list = get('/admin/staff', $admin)['data'];
    $sale9 = find($list, 'username', 'sale9');
    $seed = find($list, 'username', 'kho1');
    check('NV11     Danh sách có ngày thêm tài khoản (v1.7.2): tài khoản mới là hôm nay, tài khoản mẫu có ngày cài đặt',
        substr((string) $sale9['created_at'], 0, 10) === gmdate('Y-m-d') && !empty($seed['created_at']));

    // ---- Quản lý sản phẩm (bổ sung ở bản v1.3.0, chỉ Chủ cửa hàng thêm, xóa, ngừng kinh doanh) ----
    echo "\nQUẢN LÝ SẢN PHẨM (bổ sung v1.3.0)\n";
    $productApi = function ($method, $url, $body, $token) {
        $ch = request($method, $url, $body === null ? null : to_json($body), $token ? ['Authorization: Bearer ' . $token] : []);
        return result($ch, curl_exec($ch));
    };
    $pixel = ['brand' => 'Google', 'model' => 'Pixel 9 Pro', 'description' => 'Máy mới chính hãng, bảo hành 12 tháng.', 'specs' => 'Chip: Tensor G4',
        'variants' => [
            ['sku' => 'px9p-256-den', 'storage' => '256GB', 'color' => 'Đen', 'color_hex' => '#222222', 'condition' => 'Mới Fullbox',
             'price' => 22000000, 'cost_price' => 20000000, 'stock' => 2],
            ['sku' => 'PX9P-128-TRANG', 'storage' => '128GB', 'color' => 'Trắng', 'color_hex' => '#EEEEEE', 'condition' => 'Likenew 99%',
             'battery' => 95, 'price' => 15000000, 'cost_price' => 13000000, 'stock' => 1],
        ]];
    $r1 = post('/admin/products', $pixel, $mkt);
    $r2 = post('/admin/products', $pixel, $sale1);
    $r = post('/admin/products', $pixel, $admin);
    $pid = $r['data']['id'] ?? 0;
    $pub = get("/products/$pid");
    $listed = array_column(get('/products')['data'], 'id');
    check('SP01     Chỉ Chủ cửa hàng thêm được sản phẩm (Marketing, Sale -> 403); khách thấy ngay, không có giá nhập',
        $r1['status'] === 403 && $r2['status'] === 403 && $r['status'] === 201 && $pub['status'] === 200 && in_array($pid, $listed, true)
        && count($pub['data']['variants']) === 2 && find($pub['data']['variants'], 'sku', 'PX9P-256-DEN')
        && !array_key_exists('cost_price', $pub['data']['variants'][0]));

    $bad = function ($change) use ($pixel) {
        $input = $pixel;
        $input['model'] = 'Pixel Thử';
        $input['variants'][0] = array_merge($input['variants'][0], ['sku' => 'PXT-1'], $change);
        $input['variants'] = [$input['variants'][0]];
        return $input;
    };
    $codes = [
        post('/admin/products', array_merge($pixel, ['model' => 'Pixel Thử', 'variants' => []]), $admin)['status'],
        post('/admin/products', $bad(['condition' => 'Likenew 99%']), $admin)['status'],          // Likenew thiếu % pin
        post('/admin/products', $bad(['sku' => 'ab']), $admin)['status'],
        post('/admin/products', $bad(['price' => 0]), $admin)['status'],
        post('/admin/products', $bad(['color_hex' => 'đen']), $admin)['status'],
    ];
    $dupProduct = post('/admin/products', array_merge($pixel, ['brand' => 'google', 'model' => 'PIXEL 9 PRO']), $admin);
    $dupSku = post('/admin/products', $bad(['sku' => 'IP15PM-256-TN']), $admin);
    check('SP02     Thiếu phiên bản, Likenew thiếu % pin, SKU, giá, mã màu sai -> 400; trùng dòng máy hoặc trùng SKU -> 409',
        $codes === [400, 400, 400, 400, 400] && $dupProduct['status'] === 409 && $dupProduct['data']['error']['code'] === 'PRODUCT_TAKEN'
        && $dupSku['status'] === 409 && $dupSku['data']['error']['code'] === 'SKU_TAKEN' && get('/products?q=' . rawurlencode('Pixel Thử'))['data'] === []);

    $v512 = ['sku' => 'PX9P-512-DEN', 'storage' => '512GB', 'color' => 'Đen', 'color_hex' => '#222222', 'condition' => 'Mới Fullbox',
             'price' => 27000000, 'cost_price' => 25000000, 'stock' => 1];
    $r1 = post("/admin/products/$pid/variants", $v512, $mkt);
    $r2 = post("/admin/products/$pid/variants", $v512, $admin);
    $r3 = post("/admin/products/$pid/variants", $v512, $admin);
    check('SP03     Thêm phiên bản cho sản phẩm đã có -> 201, khách thấy; Marketing -> 403; trùng SKU -> 409',
        $r1['status'] === 403 && $r2['status'] === 201 && $r3['status'] === 409 && count(get("/products/$pid")['data']['variants']) === 3);

    $r = webhook('pos', ['event' => 'price_changed', 'sku' => 'PX9P-256-DEN', 'price' => 21500000], $config['WEBHOOK_SECRET']);
    check('SP04     POS đồng bộ được giá của phiên bản vừa thêm', $r['status'] === 200 && variant_of($pid, 'PX9P-256-DEN')['price'] === 21500000);

    $r1 = $productApi('DELETE', "/admin/products/$pid/variants/PX9P-512-DEN", null, $mkt);
    $r2 = $productApi('DELETE', "/admin/products/$pid/variants/PX9P-512-DEN", null, $admin);
    $single = post('/admin/products', $bad(['sku' => 'PXT-XOA']), $admin)['data']['id'] ?? 0;
    $r3 = $productApi('DELETE', "/admin/products/$single/variants/PXT-XOA", null, $admin);
    $r4 = $productApi('DELETE', "/admin/products/$single", null, $admin);
    check('SP05     Xóa phiên bản và sản phẩm chưa từng bán -> 200 (Marketing -> 403); không xóa phiên bản cuối cùng (409)',
        $r1['status'] === 403 && $r2['status'] === 200 && count(get("/products/$pid")['data']['variants']) === 2
        && $r3['status'] === 409 && $r4['status'] === 200 && get("/products/$single")['status'] === 404);

    $sold = post('/orders', ['items' => [['sku' => 'PX9P-256-DEN', 'qty' => 1]], 'customer_name' => 'Khách Pixel', 'phone' => '0900000077',
        'delivery_type' => 'PICKUP'])['data'];
    $adminRow = find(get('/admin/products', $admin)['data'], 'id', $pid);
    $r1 = $productApi('DELETE', "/admin/products/$pid", null, $admin);
    $r2 = $productApi('DELETE', "/admin/products/$pid/variants/PX9P-256-DEN", null, $admin);
    check('SP06     Sản phẩm đã có đơn hàng: không xóa hẳn được (409), vẫn còn trong danh sách',
        find($adminRow['variants'], 'sku', 'PX9P-256-DEN')['in_use'] === true && $r1['status'] === 409
        && $r1['data']['error']['code'] === 'PRODUCT_IN_USE' && $r2['status'] === 409 && get("/products/$pid")['status'] === 200);

    $r1 = $productApi('PATCH', "/admin/products/$pid/status", ['discontinued' => true], $mkt);
    $r = $productApi('PATCH', "/admin/products/$pid/status", ['discontinued' => true], $admin);
    $orderInput = ['items' => [['sku' => 'PX9P-128-TRANG', 'qty' => 1]], 'customer_name' => 'Khách Mới', 'phone' => '0900000078', 'delivery_type' => 'PICKUP'];
    $quote = post('/orders/quote', $orderInput);
    $order = post('/orders', $orderInput);
    $sourcing = post('/sourcing-requests', ['sku' => 'PX9P-128-TRANG', 'name' => 'Khách Mới', 'phone' => '0900000078']);
    $apply = post('/installments/applications', ['sku' => 'PX9P-128-TRANG', 'name' => 'Khách Mới', 'phone' => '0900000078', 'cccd' => '012345678999',
        'creditor' => 'HDSAISON', 'down_pct' => 30, 'term' => 6, 'consent' => true]);
    check('SP07     Ngừng kinh doanh (Marketing -> 403): gỡ khỏi Website, khách không đặt, không gửi tìm hàng, trả góp mới được',
        $r1['status'] === 403 && $r['status'] === 200 && !in_array($pid, array_column(get('/products')['data'], 'id'), true)
        && get("/products/$pid")['status'] === 404 && $quote['status'] === 400 && $order['status'] === 400
        && $sourcing['status'] === 409 && $apply['status'] === 409);
    check('SP08     Đơn đặt trước khi ngừng kinh doanh vẫn tra cứu và xử lý bình thường',
        get("/orders/{$sold['order_id']}/public")['status'] === 200 && post("/orders/{$sold['order_id']}/payments/qr")['status'] === 200);

    $r1 = $productApi('PUT', "/admin/products/$pid/content", ['hidden' => false], $mkt);
    $r2 = $productApi('PUT', "/admin/products/$pid/content", ['description' => 'Mô tả mới.'], $mkt);
    check('SP09     Marketing không mở bán lại sản phẩm đã ngừng kinh doanh (409) nhưng vẫn sửa được nội dung',
        $r1['status'] === 409 && $r2['status'] === 200 && find(get('/admin/products', $mkt)['data'], 'id', $pid)['discontinued'] === true);

    $r = $productApi('PATCH', "/admin/products/$pid/status", ['discontinued' => false], $admin);
    check('SP10     Kinh doanh lại -> hiện lại trên Website, khách đặt được',
        $r['status'] === 200 && get("/products/$pid")['status'] === 200 && post('/orders/quote', $orderInput)['status'] === 200);

    $productApi('PUT', "/admin/products/$pid/content", ['hidden' => true], $mkt);
    $quote = post('/orders/quote', $orderInput);
    $counter = post('/cashier/orders', ['sku' => 'PX9P-128-TRANG', 'customer_name' => 'Khách Tại Quầy', 'phone' => '0900000079'], $cashier);
    $productApi('PUT', "/admin/products/$pid/content", ['hidden' => false], $mkt);
    check('SP11     Sản phẩm bị Marketing ẩn: khách không đặt trên Website được (400), Thu ngân vẫn bán tại quầy được',
        $quote['status'] === 400 && $counter['status'] === 201);

    $actions = array_column(get('/admin/audit-logs', $admin)['data'], 'action');
    $need = ['PRODUCT_CREATE', 'VARIANT_CREATE', 'VARIANT_DELETE', 'PRODUCT_DELETE', 'PRODUCT_DISCONTINUE', 'PRODUCT_RESUME'];
    check('SP12     Nhật ký ghi thêm, xóa, ngừng kinh doanh và kinh doanh lại sản phẩm', array_diff($need, $actions) === []);

    // Sửa phiên bản (v1.8.0). PX9P-256-DEN đang có 1 đơn giữ hàng với giá chốt 21.500.000đ; PX9P-128-TRANG đang được giữ cho hóa đơn tại quầy.
    $edit = ['storage' => '256GB', 'color' => 'Đen Nhám', 'color_hex' => '#111111', 'condition' => 'Mới Fullbox',
             'price' => 31000000, 'cost_price' => 28000000, 'stock' => 5];
    $r1 = $productApi('PUT', "/admin/products/$pid/variants/PX9P-256-DEN", $edit, $mkt);
    $r2 = $productApi('PUT', "/admin/products/$pid/variants/PX9P-256-DEN", array_merge($edit, ['price' => 0]), $admin);
    $r3 = $productApi('PUT', "/admin/products/$pid/variants/KHONG-CO", $edit, $admin);
    $r = $productApi('PUT', "/admin/products/$pid/variants/PX9P-256-DEN", array_merge($edit, ['sku' => 'PX9P-DOI-MA']), $admin);
    $after = find(find(get('/admin/products', $admin)['data'], 'id', $pid)['variants'], 'sku', 'PX9P-256-DEN');
    $oldOrder = get("/orders/{$sold['order_id']}/public")['data'];
    check('SP14     Chỉ Chủ cửa hàng sửa được phiên bản (Marketing -> 403); giá sai -> 400, sai mã -> 404; mã SKU giữ nguyên; đơn cũ giữ giá đã chốt',
        $r1['status'] === 403 && $r2['status'] === 400 && $r3['status'] === 404 && $r['status'] === 200 && $r['data']['sku'] === 'PX9P-256-DEN'
        && $after['price'] === 31000000 && $after['cost_price'] === 28000000 && $after['stock'] === 5 && $after['atp'] === 4 && $after['color'] === 'Đen Nhám'
        && variant_of($pid, 'PX9P-256-DEN')['price'] === 31000000 && get("/products/$pid/variants/PX9P-DOI-MA")['status'] === 404
        && $oldOrder['total'] === 21500000);
    $trang = ['storage' => '128GB', 'color' => 'Trắng', 'color_hex' => '#eeeeee', 'condition' => 'Likenew 99%', 'price' => 15000000, 'cost_price' => 13000000];
    $r1 = $productApi('PUT', "/admin/products/$pid/variants/PX9P-128-TRANG", array_merge($trang, ['battery' => 95, 'stock' => 0]), $admin);
    $r2 = $productApi('PUT', "/admin/products/$pid/variants/PX9P-128-TRANG", array_merge($trang, ['stock' => 1]), $admin);          // Likenew thiếu % pin
    $r3 = $productApi('PUT', "/admin/products/$pid/variants/PX9P-128-TRANG", array_merge($trang, ['battery' => 95, 'stock' => 1]), $admin);      // không đổi gì
    $log = find(get('/admin/audit-logs', $admin)['data'], 'action', 'VARIANT_UPDATE');
    check('SP15     Tồn kho không sửa xuống dưới số máy đang giữ cho đơn (409); Likenew thiếu % pin -> 400; nhật ký ghi đúng phần đã đổi',
        $r1['status'] === 409 && $r2['status'] === 400 && $r3['status'] === 200 && $r3['data']['changed'] === 0
        && $log && strpos($log['detail'], 'giá bán 21.500.000đ -> 31.000.000đ') !== false && strpos($log['detail'], 'tồn kho 2 -> 5') !== false
        && strpos($log['detail'], 'dung lượng') === false);

    // Bộ lọc trang chủ (v1.8.0): "Trên 30 triệu" gửi price_min=30000001; "Likenew" lấy mọi mức Likenew
    $over = get('/products?price_min=30000001')['data'];
    $likenew = get('/products?condition=Likenew')['data'];
    $conditions = [];
    foreach ($likenew as $p) foreach ($p['variants'] as $v) $conditions[] = $v['condition'];
    check('SP16     Lọc "Trên 30 triệu" chỉ trả máy giá hơn 30 triệu (máy đúng 30 triệu không vào); lọc "Likenew" chỉ trả máy Likenew',
        count($over) === 1 && count($over[0]['variants']) === 1 && $over[0]['variants'][0]['sku'] === 'PX9P-256-DEN'
        && count($conditions) === 3 && count(array_filter($conditions, fn($c) => strpos($c, 'Likenew') === 0)) === 3
        && count(get('/products?condition=' . rawurlencode('Mới Fullbox'))['data']) >= 6);

    // Hồ sơ trả góp mã hóa CCCD bằng khóa khác (chép CSDL từ máy lên host có AES_KEY mới) không làm lỗi trang Hồ sơ trả góp
    $pdo = new PDO("mysql:host={$config['DB_HOST']};port={$config['DB_PORT']};dbname=" . TEST_DB . ';charset=utf8mb4', $config['DB_USER'], $config['DB_PASS']);
    $iv = random_bytes(16);
    $other = bin2hex($iv) . ':' . bin2hex(openssl_encrypt('012345678901', 'aes-256-cbc', hash('sha256', 'khoa-khac', true), OPENSSL_RAW_DATA, $iv));
    $pdo->prepare('UPDATE installment_application SET cccd_enc = ? WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM installment_application) t)')->execute([$other]);
    $r = get('/admin/installments', $sale1);
    check('HS01     CCCD mã hóa bằng khóa khác: trang Hồ sơ trả góp vẫn mở được, báo không đọc được',
        $r['status'] === 200 && in_array('(không đọc được: mã hóa bằng khóa khác)', array_column($r['data'], 'cccd_masked'), true));

    // CSDL tạo từ bản cũ (chưa có cột discontinued) vẫn dùng được: chương trình tự thêm cột
    $pdo = new PDO("mysql:host={$config['DB_HOST']};port={$config['DB_PORT']};dbname=" . TEST_DB . ';charset=utf8mb4', $config['DB_USER'], $config['DB_PASS']);
    // ---- Tra cứu đơn chỉ bằng số điện thoại (bổ sung ở bản v1.5.0) ----
    echo "\nTRA CỨU ĐƠN BẰNG SỐ ĐIỆN THOẠI (bổ sung v1.5.0)\n";
    $tp = '0900000555';
    $t1 = post('/orders', ['items' => [['sku' => 'IP15-256-DEN', 'qty' => 1]], 'customer_name' => 'Khách Tra Cứu', 'phone' => $tp, 'delivery_type' => 'PICKUP'])['data'];
    $t2 = post('/orders', ['items' => [['sku' => 'A55-128-XANH', 'qty' => 1]], 'customer_name' => 'Khách Tra Cứu', 'phone' => $tp, 'delivery_type' => 'PICKUP'])['data'];
    $otpOf = function ($phone) {
        $sms = array_values(array_filter(get('/sim/messages?recipient=' . rawurlencode($phone))['data'], function ($m) {
            return strpos($m['content'], 'OTP') !== false;
        }));
        return preg_match('/là (\d{6})/', $sms[0]['content'] ?? '', $m) ? $m[1] : '';
    };
    $r1 = post('/orders/track/otp', ['phone' => '0900000556']);
    $r2 = post('/orders/track/otp', ['phone' => 'abc']);
    $r = post('/orders/track/otp', ['phone' => $tp]);
    $otpT = $otpOf($tp);
    check('TC01     Chỉ nhập SĐT: số chưa có đơn -> 404, số sai định dạng -> 400, số có đơn -> gửi một mã OTP về số đó',
        $r1['status'] === 404 && $r2['status'] === 400 && $r['status'] === 200 && strlen($otpT) === 6);
    $list = get("/orders/track?phone=$tp&otp=$otpT");
    check('TC02     SĐT + OTP đúng -> danh sách 2 đơn của số đó, đơn mới nhất trước',
        $list['status'] === 200 && array_column($list['data'], 'order_code') === [$t2['order_code'], $t1['order_code']]
        && $list['data'][0]['items'] !== [] && isset($list['data'][0]['status_label']));
    $wrong = $otpT === '000000' ? '111111' : '000000';
    check('TC03     OTP sai, SĐT khác với mã OTP đó, hoặc thiếu OTP -> 401, không lộ đơn',
        get("/orders/track?phone=$tp&otp=$wrong")['status'] === 401 && get("/orders/track?phone=0900000003&otp=$otpT")['status'] === 401
        && get("/orders/track?phone=$tp")['status'] === 401 && get("/orders/track?phone=$tp&otp[]=1")['status'] === 401);
    $d = get("/orders/track?order_code={$t1['order_code']}&otp=$otpT");
    $c = post("/orders/{$t1['order_code']}/cancel", ['otp' => $otpT, 'reason' => 'Đặt nhầm']);
    $other = get("/orders/track?order_code={$orderC['order_code']}&otp=$otpT");
    check('TC04     Cùng mã OTP: xem chi tiết và hủy từng đơn của mình được; không xem được đơn của số khác',
        $d['status'] === 200 && $d['data']['order_code'] === $t1['order_code'] && $c['status'] === 200 && $other['status'] === 401
        && get("/orders/track?phone=$tp&otp=$otpT")['data'][1]['status'] === 'DA_HUY');

    // ---- Ảnh tải lên, cam kết, thông số chia nhóm (bổ sung ở bản v1.4.0) ----
    echo "\nẢNH SẢN PHẨM VÀ CAM KẾT (bổ sung v1.4.0)\n";
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $tmp = sys_get_temp_dir() . '/mtm_test_' . getmypid();
    file_put_contents("$tmp.png", $png);
    file_put_contents("$tmp.txt", '<?php echo 1;');
    // Gửi multipart/form-data: $files = [[đường dẫn, tên tệp gửi lên], ...]
    $upload = function ($productId, $files, $token) {
        $ch = curl_init(BASE . "/admin/products/$productId/images");
        $fields = [];
        foreach ($files as $i => $f) $fields["images[$i]"] = new CURLFile($f[0], 'image/png', $f[1]);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $token ? ['Authorization: Bearer ' . $token] : []]);
        return result($ch, curl_exec($ch));
    };
    $fetch = function ($url) {                                    // mở tệp tĩnh như trình duyệt
        $ch = curl_init('http://127.0.0.1:' . PORT . $url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $data = curl_exec($ch);
        return ['status' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'data' => $data];
    };
    $gp = post('/admin/products', ['brand' => 'Thử', 'model' => 'Máy Có Ảnh', 'description' => 'Thử ảnh.', 'image_url' => 'https://example.com/a.jpg',
        'specs' => "## Pin & Sạc\nPin: 5000 mAh", 'commitments' => "Bộ sản phẩm gồm: hộp, cáp\n\nBảo hành 12 tháng",
        'variants' => [['sku' => 'ANH-1', 'storage' => '64GB', 'color' => 'Xanh', 'color_hex' => '#0000ff', 'condition' => 'Mới Fullbox',
            'price' => 1000000, 'cost_price' => 900000, 'stock' => 1]]], $admin)['data']['id'] ?? 0;

    $r1 = $upload($gp, [["$tmp.png", 'a.png']], $sale1);
    $r2 = $upload($gp, [["$tmp.png", 'a.png']], null);
    $r3 = $upload($gp, [["$tmp.txt", 'hack.php']], $mkt);
    $r4 = $upload($gp, [["$tmp.png", 'a.png'], ["$tmp.txt", 'b.png']], $mkt);          // một tệp sai -> không lưu tệp nào
    $r5 = $upload($gp, [], $mkt);
    check('AN01     Tải ảnh: Sale -> 403, chưa đăng nhập -> 401, tệp không phải ảnh -> 400 và không lưu gì',
        $r1['status'] === 403 && $r2['status'] === 401 && $r3['status'] === 400 && $r4['status'] === 400 && $r5['status'] === 400
        && find(get('/admin/products', $admin)['data'], 'id', $gp)['images'] === []);

    $r = $upload($gp, [["$tmp.png", '../../evil.php'], ["$tmp.png", 'b.png']], $mkt);
    $imgs = $r['data'] ?? [];
    $file = isset($imgs[0]) ? $fetch($imgs[0]['url']) : ['status' => 0, 'data' => ''];
    check('AN02     Marketing tải 2 ảnh -> 201; tệp lưu tên ngẫu nhiên đuôi .png trong uploads/products, mở được từ trình duyệt',
        $r['status'] === 201 && count($imgs) === 2 && preg_match('#^/uploads/products/' . $gp . '-[0-9a-f]{16}\.png$#', $imgs[0]['url'])
        && $file['status'] === 200 && $file['data'] === $png);

    $pub = get("/products/$gp")['data'];
    $card = find(get('/products')['data'], 'id', $gp);
    check('AN03     Khách thấy nhiều ảnh: 2 ảnh tải lên rồi tới link ảnh; ảnh chính hiện ở danh sách',
        $pub['images'] === [$imgs[0]['url'], $imgs[1]['url'], 'https://example.com/a.jpg'] && $pub['image_url'] === $imgs[0]['url']
        && $card['image_url'] === $imgs[0]['url']);

    $r = $productApi('PATCH', "/admin/products/$gp/images/{$imgs[1]['id']}/cover", null, $mkt);
    $r1 = $productApi('PATCH', "/admin/products/$gp/images/{$imgs[1]['id']}/cover", null, $sale1);
    check('AN04     Đặt ảnh thứ hai làm ảnh chính -> lên đầu ở trang khách (Sale -> 403)',
        $r['status'] === 200 && $r1['status'] === 403 && $r['data'][0]['id'] === $imgs[1]['id'] && get("/products/$gp")['data']['image_url'] === $imgs[1]['url']
        && find(get('/products')['data'], 'id', $gp)['image_url'] === $imgs[1]['url']);

    $six = array_fill(0, 6, ["$tmp.png", 'x.png']);
    $r1 = $upload($gp, array_merge($six, [["$tmp.png", 'y.png']]), $mkt);                // 2 + 7 > 8
    $r2 = $upload($gp, $six, $admin);                                                    // 2 + 6 = 8
    check('AN05     Mỗi sản phẩm tối đa 8 ảnh tải lên: vượt -> 400, vừa đủ -> 201',
        $r1['status'] === 400 && $r2['status'] === 201 && count($r2['data']) === 8);

    $r1 = $productApi('DELETE', "/admin/products/$gp/images/{$imgs[0]['id']}", null, $sale1);
    $r2 = $productApi('DELETE', "/admin/products/$gp/images/{$imgs[0]['id']}", null, $mkt);
    $r3 = $productApi('DELETE', "/admin/products/$gp/images/{$imgs[0]['id']}", null, $mkt);
    $other = $productApi('DELETE', "/admin/products/1/images/{$imgs[1]['id']}", null, $admin);     // ảnh của sản phẩm khác
    check('AN06     Xóa ảnh (Sale -> 403): mất khỏi danh sách và tệp cũng bị xóa; xóa lần hai hoặc sai sản phẩm -> 404',
        $r1['status'] === 403 && $r2['status'] === 200 && count($r2['data']) === 7 && $r3['status'] === 404 && $other['status'] === 404
        && $fetch($imgs[0]['url'])['status'] === 404);

    $own = get("/products/$gp")['data']['commitments'];
    $default = get('/products/1')['data']['commitments'];
    $defaults = get('/admin/product-defaults', $mkt);
    check('AN07     Cam kết: sản phẩm có cam kết riêng thì hiện riêng (bỏ dòng trống); để trống thì hiện cam kết chung',
        $own === ['Bộ sản phẩm gồm: hộp, cáp', 'Bảo hành 12 tháng'] && count($default) === 4 && strpos($default[1], 'Bảo hành 12 tháng') === 0
        && $defaults['data']['commitments'] === implode("\n", $default) && get('/admin/product-defaults', $sale1)['status'] === 403);

    $r = $productApi('PUT', "/admin/products/$gp/content", ['commitments' => '', 'specs' => "## Kết nối\nSIM: 2 Nano SIM"], $mkt);
    $r1 = $productApi('PUT', "/admin/products/$gp/content", ['image_url' => 'javascript:alert(1)'], $mkt);
    $pub = get("/products/$gp")['data'];
    check('AN08     Marketing sửa cam kết và thông số chia nhóm; link ảnh không phải http(s) -> 400',
        $r['status'] === 200 && $r1['status'] === 400 && $pub['commitments'] === $default && $pub['specs'] === "## Kết nối\nSIM: 2 Nano SIM");

    $left = array_column(find(get('/admin/products', $admin)['data'], 'id', $gp)['images'], 'url');
    $r = $productApi('DELETE', "/admin/products/$gp", null, $admin);
    $gone = array_filter($left, function ($url) use ($fetch) { return $fetch($url)['status'] !== 404; });
    check('AN09     Xóa sản phẩm chưa từng bán thì các tệp ảnh của nó cũng bị xóa',
        $r['status'] === 200 && count($left) === 7 && $gone === [] && glob(__DIR__ . "/../public/uploads/products/$gp-*") === []);
    unlink("$tmp.png");
    unlink("$tmp.txt");

    $pdo->exec('DROP TABLE product_image');
    $pdo->exec('ALTER TABLE product DROP COLUMN commitments');
    $pdo->exec('ALTER TABLE product DROP COLUMN discontinued');
    $r = get('/admin/products', $sale1);
    check('SP13     CSDL của bản cũ tự được nâng cấp (cột ngừng kinh doanh, cột cam kết, bảng ảnh) khi mở trang Sản phẩm',
        $r['status'] === 200 && $r['data'][0]['discontinued'] === false && $r['data'][0]['images'] === []
        && (bool) $pdo->query("SHOW COLUMNS FROM product LIKE 'discontinued'")->fetch()
        && (bool) $pdo->query("SHOW COLUMNS FROM product LIKE 'commitments'")->fetch());
    $r = get('/products/1');
    check('AN10     Sau khi nâng cấp CSDL cũ, trang khách vẫn chạy: có cam kết chung, chưa có ảnh',
        $r['status'] === 200 && count($r['data']['commitments']) === 4 && $r['data']['images'] === []);

    // ---- Đăng nhập chung, khóa tạm, quên mật khẩu, mã khôi phục (bổ sung ở bản v1.7.0) ----
    echo "\nĐĂNG NHẬP CHUNG VÀ LẤY LẠI MẬT KHẨU (bổ sung v1.7.0)\n";
    $db = new PDO("mysql:host={$config['DB_HOST']};port={$config['DB_PORT']};dbname=" . TEST_DB . ';charset=utf8mb4', $config['DB_USER'], $config['DB_PASS']);
    $any = function ($identifier, $password) {
        return post('/auth/login-any', ['identifier' => $identifier, 'password' => $password]);
    };
    // Mã trong tin SMS đặt lại mật khẩu mới nhất gửi tới số điện thoại
    $resetOtp = function ($phone) {
        foreach (messages_to($phone) as $m) {
            if (preg_match('/mật khẩu của bạn là (\d{6})/u', $m['content'], $match)) return $match[1];
        }
        return '';
    };
    $admin = login('admin', 'admin123');
    post('/customers/register', ['full_name' => 'Khách Quên Mật Khẩu', 'phone' => '0988777666', 'password' => 'khach123']);

    $r1 = $any('0988777666', 'khach123');
    $r2 = $any('admin', 'admin123');
    $r3 = $any('SALE1', '123456');
    check('DN01     Một form cho cả hai: SĐT -> khách; tên đăng nhập -> nhân viên, chuyển tới trang đầu của đúng vai trò',
        $r1['status'] === 200 && $r1['data']['kind'] === 'customer' && $r1['data']['customer']['phone'] === '0988777666'
        && $r2['data']['kind'] === 'staff' && $r2['data']['redirect'] === 'admin/dashboard.html'
        && $r3['status'] === 200 && $r3['data']['redirect'] === 'admin/orders.html' && $r3['data']['user']['must_change_password'] === false);
    $r1 = $any('khongcoai', 'abcdef');
    $r2 = $any('sale2', 'sai-mat-khau');
    $r3 = $any('0900111222', 'abcdef');
    $r4 = $any('0988777666', 'sai-mat-khau');
    $msgs = array_unique([$r1['data']['error']['message'], $r2['data']['error']['message'], $r3['data']['error']['message'], $r4['data']['error']['message']]);
    check('DN02     Sai tài khoản hay sai mật khẩu, khách hay nhân viên: cùng 401 và cùng một câu báo lỗi',
        $r1['status'] === 401 && $r2['status'] === 401 && $r3['status'] === 401 && $r4['status'] === 401 && count($msgs) === 1);

    post('/admin/staff', ['username' => 'thu8', 'full_name' => 'Thử Khóa Tạm', 'role' => 'KHO', 'password' => 'matkhau8'], $admin);
    for ($i = 0; $i < 5; $i++) $last = $any('thu8', 'sai-mat-khau');
    $r1 = $any('thu8', 'matkhau8');
    $r2 = post('/auth/login', ['username' => 'thu8', 'password' => 'matkhau8']);
    $r3 = $any('kho1', '123456');
    check('DN03     Sai 5 lần -> khóa 15 phút (429), kể cả mật khẩu đúng và API cũ; tài khoản khác không bị ảnh hưởng',
        $last['status'] === 401 && $r1['status'] === 429 && $r1['data']['error']['code'] === 'TOO_MANY_ATTEMPTS'
        && strpos($r1['data']['error']['message'], '15 phút') !== false && $r2['status'] === 429 && $r3['status'] === 200);
    $db->exec("UPDATE login_attempt SET locked_until = '2000-01-01 00:00:00' WHERE account = 'thu8'");
    $r1 = $any('thu8', 'matkhau8');
    $logs = array_column(get('/admin/audit-logs', $admin)['data'], 'action');
    check('DN04     Hết 15 phút thì đăng nhập lại được; nhật ký ghi lần khóa tạm', $r1['status'] === 200 && in_array('LOGIN_LOCKED', $logs, true));
    $r1 = post('/admin/staff', ['username' => '0912345678', 'full_name' => 'A B', 'role' => 'KHO', 'password' => 'matkhau9'], $admin);
    $r2 = post('/admin/staff', ['username' => '2024', 'full_name' => 'A B', 'role' => 'KHO', 'password' => 'matkhau9'], $admin);
    check('DN05     Tên đăng nhập nhân viên toàn số (dễ nhầm với SĐT của khách) -> 400', $r1['status'] === 400 && $r2['status'] === 400);

    // Khách quên mật khẩu
    $oldCustomerToken = $any('0988777666', 'khach123')['data']['token'];
    $r1 = post('/customers/password/otp', ['phone' => '0988777666']);
    $r2 = post('/customers/password/otp', ['phone' => '0900111222']);
    $otp1 = $resetOtp('0988777666');
    $r3 = post('/customers/password/otp', ['phone' => '0988777666']);            // gửi lại ngay trong 1 phút
    check('DN06     Khách quên mật khẩu: số có hay không có tài khoản đều cùng câu trả lời; chỉ số có tài khoản nhận SMS; gửi lại trong 1 phút không ra mã mới',
        $r1['status'] === 200 && $r2['status'] === 200 && $r1['data']['message'] === $r2['data']['message'] && $otp1 !== ''
        && messages_to('0900111222') === [] && $r3['data']['message'] === $r1['data']['message'] && $resetOtp('0988777666') === $otp1
        && count(messages_to('0988777666')) === 1);
    $wrong = $otp1 === '000000' ? '111111' : '000000';
    $r1 = post('/customers/password/reset', ['phone' => '0988777666', 'otp' => $wrong, 'new_password' => 'khachmoi1']);
    $r2 = post('/customers/password/reset', ['phone' => '0988777666', 'otp' => $otp1, 'new_password' => '123']);
    $r3 = post('/customers/password/reset', ['phone' => '0988777666', 'otp' => $otp1, 'new_password' => 'khachmoi1']);
    $r4 = post('/customers/password/reset', ['phone' => '0988777666', 'otp' => $otp1, 'new_password' => 'khachmoi2']);
    check('DN07     Đặt lại bằng OTP: sai mã -> 401, mật khẩu quá ngắn -> 400; đúng -> đăng nhập luôn; mã đã dùng không dùng lại được',
        $r1['status'] === 401 && $r2['status'] === 400 && $r3['status'] === 200 && !empty($r3['data']['token']) && $r4['status'] === 401);
    check('DN08     Sau khi đặt lại: mật khẩu cũ hết dùng được, mật khẩu mới dùng được, máy đang đăng nhập bằng token cũ bị đăng xuất (401)',
        $any('0988777666', 'khach123')['status'] === 401 && $any('0988777666', 'khachmoi1')['status'] === 200
        && customer_call('GET', '/customers/me', null, $oldCustomerToken)['status'] === 401
        && customer_call('GET', '/customers/me', null, $r3['data']['token'])['status'] === 200);
    $db->exec("UPDATE customer_account SET reset_sent_at = '2000-01-01 00:00:00' WHERE phone = '0988777666'");
    post('/customers/password/otp', ['phone' => '0988777666']);
    $otp2 = $resetOtp('0988777666');
    $wrong = $otp2 === '000000' ? '111111' : '000000';
    for ($i = 0; $i < 5; $i++) post('/customers/password/reset', ['phone' => '0988777666', 'otp' => $wrong, 'new_password' => 'khachmoi3']);
    $r1 = post('/customers/password/reset', ['phone' => '0988777666', 'otp' => $otp2, 'new_password' => 'khachmoi3']);
    $db->exec("UPDATE customer_account SET reset_sent_at = '2000-01-01 00:00:00', reset_sent_count = 5 WHERE phone = '0988777666'");
    $before = count(messages_to('0988777666'));
    post('/customers/password/otp', ['phone' => '0988777666']);
    check('DN09     Nhập sai OTP 5 lần thì mã bị hủy (mã đúng cũng không dùng được nữa); quá 5 mã mỗi ngày thì không gửi thêm',
        $otp2 !== '' && $otp2 !== $otp1 && $r1['status'] === 401 && count(messages_to('0988777666')) === $before);
    $t1 = $any('0988777666', 'khachmoi1')['data']['token'];
    $t2 = $any('0988777666', 'khachmoi1')['data']['token'];
    $r = customer_call('POST', '/customers/me/password', ['old_password' => 'khachmoi1', 'new_password' => 'khachmoi4'], $t1);
    check('DN10     Khách tự đổi mật khẩu: nhận token mới dùng được, máy khác đang đăng nhập bị đăng xuất',
        $r['status'] === 200 && customer_call('GET', '/customers/me', null, $r['data']['token'])['status'] === 200
        && customer_call('GET', '/customers/me', null, $t2)['status'] === 401);

    // Hai lần đổi mật khẩu trong cùng một giây (v1.8.0): chờ sang đầu giây mới rồi đổi liền hai lần
    usleep((int) ((1 - fmod(microtime(true), 1)) * 1000000) + 20000);
    $first = customer_call('POST', '/customers/me/password', ['old_password' => 'khachmoi4', 'new_password' => 'khachmoi5'], $r['data']['token']);
    $second = customer_call('POST', '/customers/me/password', ['old_password' => 'khachmoi5', 'new_password' => 'khachmoi4'], $first['data']['token']);
    check('DN21     Đổi mật khẩu hai lần liền trong cùng một giây: token cấp sau lần đổi đầu vẫn hết hiệu lực sau lần đổi thứ hai',
        $first['status'] === 200 && $second['status'] === 200 && customer_call('GET', '/customers/me', null, $first['data']['token'])['status'] === 401
        && customer_call('GET', '/customers/me', null, $second['data']['token'])['status'] === 200);

    // Nhân viên quên mật khẩu: Chủ cửa hàng duyệt
    $sale2Old = login('sale2', '123456');
    $r1 = post('/auth/forgot', ['username' => 'sale2']);
    $r2 = post('/auth/forgot', ['username' => 'khongcoai']);
    post('/auth/forgot', ['username' => 'sale2']);                            // gửi lại: không tạo thêm yêu cầu
    $list = get('/admin/password-requests', $admin);
    $sale2Requests = array_values(array_filter((array) $list['data'], function ($x) { return $x['username'] === 'sale2'; }));
    check('DN11     Nhân viên gửi yêu cầu: tên có hay không có thật đều cùng câu trả lời; Chủ cửa hàng thấy đúng 1 yêu cầu; Sale không xem được (403)',
        $r1['status'] === 200 && $r1['data']['message'] === $r2['data']['message'] && $list['status'] === 200
        && count($sale2Requests) === 1 && count($list['data']) === 1 && get('/admin/password-requests', $sale1)['status'] === 403);
    $reqId = $sale2Requests[0]['id'] ?? 0;
    $r1 = post("/admin/password-requests/$reqId/approve", [], $sale1);
    $r2 = post("/admin/password-requests/$reqId/approve", [], $admin);
    $temp = $r2['data']['temp_password'] ?? '';
    $r3 = post("/admin/password-requests/$reqId/approve", [], $admin);
    check('DN12     Chủ cửa hàng duyệt -> nhận mật khẩu tạm 1 lần; Sale duyệt -> 403; duyệt lại -> 409; mật khẩu cũ và phiên cũ của nhân viên hết hiệu lực',
        $r1['status'] === 403 && $r2['status'] === 200 && strlen($temp) === 10 && $r3['status'] === 409
        && $any('sale2', '123456')['status'] === 401 && get('/admin/orders', $sale2Old)['status'] === 401
        && get('/admin/password-requests', $admin)['data'] === []);
    $r = $any('sale2', $temp);
    $tempToken = $r['data']['token'] ?? '';
    $r1 = get('/admin/orders', $tempToken);
    $r2 = get('/auth/me', $tempToken);
    check('DN13     Đăng nhập bằng mật khẩu tạm -> chuyển tới trang đổi mật khẩu; các API khác báo 403 PASSWORD_CHANGE_REQUIRED',
        $r['status'] === 200 && $r['data']['redirect'] === 'admin/change-password.html' && $r1['status'] === 403
        && $r1['data']['error']['code'] === 'PASSWORD_CHANGE_REQUIRED' && $r2['status'] === 200 && $r2['data']['must_change_password'] === true);
    $r1 = post('/auth/change-password', ['old_password' => 'sai', 'new_password' => 'sale2moi'], $tempToken);
    $r2 = post('/auth/change-password', ['old_password' => $temp, 'new_password' => $temp], $tempToken);
    $r3 = post('/auth/change-password', ['old_password' => $temp, 'new_password' => 'sale2moi'], $tempToken);
    $newToken = $r3['data']['token'] ?? '';
    check('DN14     Đổi mật khẩu: sai mật khẩu hiện tại hoặc trùng mật khẩu cũ -> 400; đổi xong làm việc bình thường, mật khẩu tạm hết dùng được',
        $r1['status'] === 400 && $r2['status'] === 400 && $r3['status'] === 200 && $r3['data']['redirect'] === 'admin/orders.html'
        && get('/admin/orders', $newToken)['status'] === 200 && $any('sale2', $temp)['status'] === 401
        && $any('sale2', 'sale2moi')['status'] === 200);

    post('/auth/forgot', ['username' => 'kho1']);
    post('/auth/forgot', ['username' => 'admin']);
    $list = get('/admin/password-requests', $admin)['data'];
    $khoReq = find($list, 'username', 'kho1');
    $adminReq = find($list, 'username', 'admin');
    $r1 = post("/admin/password-requests/{$khoReq['id']}/reject", [], $admin);
    $r2 = post("/admin/password-requests/{$adminReq['id']}/approve", [], $admin);
    check('DN15     Từ chối yêu cầu -> mật khẩu giữ nguyên; Chủ cửa hàng không tự duyệt yêu cầu của chính mình (409)',
        $r1['status'] === 200 && $any('kho1', '123456')['status'] === 200 && $r2['status'] === 409);
    $db->exec("UPDATE password_reset_request SET created_at = '2000-01-01 00:00:00' WHERE username = 'admin'");
    $r1 = get('/admin/password-requests', $admin)['data'];
    post('/auth/forgot', ['username' => 'thungan1']);
    $tq = find(get('/admin/password-requests', $admin)['data'], 'username', 'thungan1');
    $temp2 = post("/admin/password-requests/{$tq['id']}/approve", [], $admin)['data']['temp_password'];
    $db->exec("UPDATE staff_user SET temp_expires_at = '2000-01-01 00:00:00' WHERE username = 'thungan1'");
    $r2 = $any('thungan1', $temp2);
    check('DN16     Yêu cầu quá 24 giờ tự hết hạn; mật khẩu tạm quá 24 giờ không đăng nhập được',
        $r1 === [] && $r2['status'] === 401 && strpos($r2['data']['error']['message'], 'hết hạn') !== false);
    $r = $staffApi('PATCH', '/admin/staff/' . find(get('/admin/staff', $admin)['data'], 'username', 'thu8')['id'], ['password' => 'datlai88'], $admin);
    $r1 = $any('thu8', 'datlai88');
    check('DN17     Chủ cửa hàng đặt lại mật khẩu ở trang Nhân viên cũng là mật khẩu tạm: nhân viên phải đổi ở lần đăng nhập đầu',
        $r['status'] === 200 && $r['data']['must_change_password'] === true && $r1['data']['redirect'] === 'admin/change-password.html');

    // Chủ cửa hàng: mã khôi phục
    $r0 = get('/admin/recovery-codes', $admin);
    $r1 = post('/admin/recovery-codes', [], $sale1);
    $r2 = post('/admin/recovery-codes', [], $admin);
    $codes = $r2['data']['codes'] ?? [];
    $r3 = get('/admin/recovery-codes', $admin);
    check('DN18     Tạo 8 mã khôi phục (chỉ Chủ cửa hàng); trang Nhân viên biết còn 8 mã và cửa hàng chỉ có 1 Chủ cửa hàng',
        $r0['data']['remaining'] === 0 && $r0['data']['only_admin'] === true && $r1['status'] === 403 && $r2['status'] === 200
        && count(array_unique($codes)) === 8 && preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $codes[0]) === 1 && $r3['data']['remaining'] === 8);
    $adminOld = $admin;
    $r1 = post('/auth/recover', ['username' => 'admin', 'code' => 'AAAA-BBBB', 'new_password' => 'adminmoi1']);
    $r2 = post('/auth/recover', ['username' => 'sale1', 'code' => $codes[0], 'new_password' => 'adminmoi1']);
    $r3 = post('/auth/recover', ['username' => 'admin', 'code' => strtolower(str_replace('-', ' ', $codes[0])), 'new_password' => 'adminmoi1']);
    $r4 = post('/auth/recover', ['username' => 'admin', 'code' => $codes[0], 'new_password' => 'adminmoi2']);
    $admin = $r3['data']['token'] ?? '';
    check('DN19     Dùng mã khôi phục: mã sai hoặc tên không phải Chủ cửa hàng -> 401; mã đúng (không phân biệt hoa thường, dấu gạch) -> đặt mật khẩu mới, đăng nhập luôn; mã đã dùng không dùng lại được',
        $r1['status'] === 401 && $r2['status'] === 401 && $r3['status'] === 200 && $r3['data']['remaining'] === 7 && $r4['status'] === 401
        && $any('admin', 'adminmoi1')['status'] === 200 && get('/admin/staff', $adminOld)['status'] === 401 && get('/admin/staff', $admin)['status'] === 200);
    $all = get('/admin/audit-logs', $admin)['data'];
    $actions = array_column($all, 'action');
    $details = implode(' | ', array_column($all, 'detail'));
    check('DN20     Nhật ký ghi đủ các bước (yêu cầu, duyệt, từ chối, đổi mật khẩu, tạo/dùng mã khôi phục), không chứa mật khẩu tạm hay mã',
        !array_diff(['RESET_REQUEST', 'RESET_APPROVE', 'RESET_REJECT', 'PASSWORD_CHANGE', 'RECOVERY_CODES', 'RECOVERY_CODE_USED'], $actions)
        && strpos($details, $temp) === false && strpos($details, $codes[1]) === false);
}

// ================================================================
// BỔ SUNG v1.9.0: hoàn hàng, bảo hành, doanh thu, giới hạn OTP, sao lưu và các lỗi về tiền vừa sửa
// ================================================================
function imei_moi() {
    static $n = 356111000000000;
    return (string) ++$n;
}
// Khách mua trực tiếp tại quầy: tạo hóa đơn, thu đủ tiền mặt, giao máy. Trả về đơn đã hoàn tất.
function ban_tai_quay($sku, $phone, $imei, $cashier) {
    $order = post('/cashier/orders', ['sku' => $sku, 'customer_name' => 'Khách Quầy', 'phone' => $phone], $cashier)['data'];
    post("/orders/{$order['id']}/payments", ['method' => 'CASH', 'amount' => $order['remaining']], $cashier);
    return post("/cashier/orders/{$order['id']}/complete", ['imeis' => [$imei]], $cashier)['data'];
}
// Đơn đi tỉnh đã cọc, Sale đã gọi, Kho đã bàn giao vận chuyển. Trả về đơn đang giao.
function don_dang_giao($sku, $phone, $imei, $sale, $kho) {
    $order = order_and_pay(['items' => [['sku' => $sku, 'qty' => 1]], 'customer_name' => 'Khách Tỉnh', 'phone' => $phone,
        'delivery_type' => 'PROVINCE', 'address' => 'Đà Nẵng', 'accept_terms' => true]);
    post("/orders/{$order['order_id']}/claim", [], $sale);
    post("/orders/{$order['order_id']}/called", [], $sale);
    post("/orders/{$order['order_id']}/shipments", ['imeis' => [$imei], 'packing_video_url' => 'https://drive.example/v.mp4', 'carrier' => 'GHTK', 'tracking_no' => 'GH1'], $kho);
    return $order;
}

function main_v190($config, $pdo) {
    // Các phép kiểm về quên mật khẩu ở trên đã đổi mật khẩu của vài tài khoản: đặt lại mật khẩu mẫu để dùng tiếp
    foreach (['admin' => 'admin123', 'sale1' => '123456', 'kho1' => '123456', 'thungan1' => '123456'] as $username => $password) {
        $pdo->prepare('UPDATE staff_user SET password_hash = ?, must_change_password = 0, temp_expires_at = NULL WHERE username = ?')
            ->execute([password_hash($password, PASSWORD_BCRYPT), $username]);
    }
    $admin = login('admin', 'admin123');
    $sale = login('sale1', '123456');
    $kho = login('kho1', '123456');
    $cashier = login('thungan1', '123456');
    $sku = 'MI14-256-DEN';                                                   // máy dùng để thử, nhập thêm tồn để không bị hết giữa chừng
    pos_stock($sku, 60);
    $orderOf = function ($id) { return get("/orders/$id/public")['data']; };
    $value = function ($sql) use ($pdo) { return $pdo->query($sql)->fetchColumn(); };

    echo "\nHOÀN HÀNG - BR08, BR11 (bổ sung v1.9.0)\n";
    $stock = variant_of(5, $sku)['atp'];
    $imei1 = imei_moi();
    $o1 = don_dang_giao($sku, '0900000901', $imei1, $sale, $kho);
    $r = post("/orders/{$o1['order_id']}/returned", ['reason' => 'Khách từ chối nhận'], $kho);
    check('HH01     Kho không được làm hoàn hàng, chỉ Sale và Chủ cửa hàng (403)', $r['status'] === 403);
    $r = post("/orders/{$o1['order_id']}/returned", ['reason' => 'Khách từ chối nhận'], $sale);
    check('HH02     Khách tỉnh từ chối nhận -> "Hoàn hàng", hoàn cọc trừ phí vận chuyển hai chiều 100.000đ',
        $r['status'] === 200 && $r['data']['refund_amount'] === $o1['deposit_amount'] - 100000 && $orderOf($o1['order_id'])['status'] === 'HOAN_HANG');
    check('HH03     Máy hoàn về được cộng lại vào tồn kho, Thu ngân có yêu cầu hoàn tiền, khách nhận tin nhắn',
        variant_of(5, $sku)['atp'] === $stock && find(get('/cashier/refunds', $cashier)['data'], 'order_code', $o1['order_code'])['status'] === 'PENDING'
        && has_message('0900000901', 'hoàn hàng'));
    $o2 = don_dang_giao($sku, '0900000902', imei_moi(), $sale, $kho);
    $r = post("/orders/{$o2['order_id']}/returned", ['reason' => 'Giao sai máy', 'shop_fault' => true], $sale);
    check('HH04     Do lỗi của cửa hàng -> hoàn đủ tiền cọc', $r['data']['refund_amount'] === $o2['deposit_amount']);
    $r1 = post("/orders/{$o2['order_id']}/returned", ['reason' => 'Bấm lại'], $sale);
    $new = order_and_pay(['items' => [['sku' => $sku, 'qty' => 1]], 'customer_name' => 'Khách Mới', 'phone' => '0900000903', 'delivery_type' => 'PICKUP']);
    $r2 = post("/orders/{$new['order_id']}/returned", ['reason' => 'Chưa giao'], $sale);
    check('HH05     Đơn đã hoàn hàng hoặc chưa giao thì không hoàn hàng được (409)', $r1['status'] === 409 && $r2['status'] === 409);

    echo "\nTIỀN VÀ IMEI - kiểm thử hồi quy cho các lỗi sửa ở v1.9.0\n";
    $imei2 = imei_moi();
    $sold = ban_tai_quay($sku, '0900000910', $imei2, $cashier);
    $before = get('/admin/reports/profit', $admin)['data'];
    $v = find(find(get('/admin/products', $admin)['data'], 'id', 5)['variants'], 'sku', $sku);
    $new190 = $v;
    $new190['cost_price'] = $v['cost_price'] + 1000000;
    call('PUT', "/admin/products/5/variants/$sku", $new190, $admin);
    $after = get('/admin/reports/profit', $admin)['data'];
    call('PUT', "/admin/products/5/variants/$sku", array_merge($v, ['stock' => $new190['stock']]), $admin);
    check('SL01     Sửa giá nhập sau khi bán không làm đổi lợi nhuận của đơn đã bán', $sold['status'] === 'HOAN_TAT' && $before['cost'] > 0 && $before === $after);
    check('SL02     Giá nhập chốt trong đơn không lộ ra API của Sale và Thu ngân (BR06)',
        strpos(json_encode([get('/admin/orders', $sale)['data'], $sold]), 'cost_price') === false);

    $o = post('/cashier/orders', ['sku' => $sku, 'customer_name' => 'Khách QR', 'phone' => '0900000911'], $cashier)['data'];
    $qr = post("/cashier/orders/{$o['id']}/qr", [], $cashier)['data'];
    post("/orders/{$o['id']}/payments", ['method' => 'CASH', 'amount' => $o['remaining']], $cashier);
    $r = post('/sim/bank', ['order_code' => $o['code'], 'amount' => $qr['amount']])['data'];
    check('SL03     Đã thu đủ tiền mặt thì mã QR đang hiện hết hiệu lực, không thu hai lần',
        $r['response']['status'] === 'unmatched' && $orderOf($o['id'])['remaining'] === 0);
    $r = post("/cashier/orders/{$o['id']}/complete", ['imeis' => [$imei2]], $cashier);
    check('SL04     IMEI đã bán ở đơn khác bị từ chối (409 IMEI_SOLD)', $r['status'] === 409 && $r['data']['error']['code'] === 'IMEI_SOLD');
    $r = post("/cashier/orders/{$o['id']}/complete", ['imeis' => [$imei1]], $cashier);
    check('SL05     Máy của đơn hoàn hàng bán lại được với chính IMEI đó', $r['status'] === 200 && $r['data']['status'] === 'HOAN_TAT');
    $two = post('/orders', ['items' => [['sku' => $sku, 'qty' => 2]], 'customer_name' => 'Khách Hai Máy', 'phone' => '0900000912', 'delivery_type' => 'CITY', 'address' => 'Quận 1', 'pay_option' => 'FULL'])['data'];
    $qr = post("/orders/{$two['order_id']}/payments/qr")['data'];
    post('/sim/bank', ['order_code' => $two['order_code'], 'amount' => $qr['amount']]);
    post("/orders/{$two['order_id']}/claim", [], $sale);
    post("/orders/{$two['order_id']}/called", [], $sale);
    $same = imei_moi();
    $r = post("/orders/{$two['order_id']}/shipments", ['imeis' => [$same, $same], 'packing_video_url' => 'https://drive.example/v.mp4', 'carrier' => 'GHTK', 'tracking_no' => 'GH2'], $kho);
    check('SL06     Hai máy trong một đơn không được trùng IMEI (400)', $r['status'] === 400);

    // Trả góp: đơn bị hủy trong lúc chờ thẩm định, và đơn bị hủy sau khi hồ sơ đã duyệt
    $apply = function ($phone) use ($sku) {
        $order = order_and_pay(['items' => [['sku' => $sku, 'qty' => 1]], 'customer_name' => 'Khách Góp', 'phone' => $phone, 'delivery_type' => 'PICKUP']);
        $app = post('/installments/applications', ['sku' => $sku, 'name' => 'Khách Góp', 'phone' => $phone, 'cccd' => '001203004567', 'creditor' => 'HOMECREDIT', 'down_pct' => 30,
            'term' => 6, 'order_code' => $order['order_code'], 'consent' => true])['data'];
        return [$order, $app];
    };
    list($o3, $app3) = $apply('0900000913');
    post("/admin/orders/{$o3['order_id']}/cancel", ['reason' => 'Khách đổi ý'], $sale);
    $r = call('PATCH', "/installments/applications/{$app3['application_id']}", ['status' => 'APPROVED'], $sale);
    check('SL07     Không duyệt được hồ sơ trả góp của đơn đã hủy (409)', $r['status'] === 409 && $orderOf($o3['order_id'])['paid'] === $o3['deposit_amount']);
    list($o4, $app4) = $apply('0900000914');
    $r1 = call('PATCH', "/installments/applications/{$app4['application_id']}", ['status' => 'APPROVED'], $sale);
    $r2 = post("/admin/orders/{$o4['order_id']}/cancel", ['reason' => 'Khách đổi ý'], $sale);
    check('SL08     Hủy đơn đã duyệt trả góp: chỉ hoàn tiền cọc của khách, bỏ khoản giải ngân, báo TCTD dừng hồ sơ',
        $r1['status'] === 200 && $r2['data']['refund_amount'] === $o4['deposit_amount'] && $orderOf($o4['order_id'])['paid'] === $o4['deposit_amount']
        && $value("SELECT COUNT(*) FROM message_log WHERE channel = 'EMAIL' AND content LIKE '%{$o4['order_code']}%dừng giải ngân%'") == 1);

    echo "\nGIỚI HẠN OTP VÀ YÊU CẦU TÌM HÀNG - UC11 luồng 2a, R10 (bổ sung v1.9.0)\n";
    $phone = '0900000920';
    ban_tai_quay($sku, $phone, imei_moi(), $cashier);
    post('/orders/track/otp', ['phone' => $phone]);
    $otp = otp_of($phone);
    $wrong = $otp === '000000' ? '111111' : '000000';
    $codes = [];
    for ($i = 0; $i < 6; $i++) $codes[] = get("/orders/track?phone=$phone&otp=$wrong")['status'];
    check('OT01     Nhập sai OTP 5 lần -> lần thứ 6 bị khóa (429)', $codes === [401, 401, 401, 401, 401, 429]);
    check('OT02     Đang bị khóa thì mã đúng cũng không dùng được', get("/orders/track?phone=$phone&otp=$otp")['status'] === 429);
    $pdo->exec("UPDATE login_attempt SET locked_until = '2020-01-01 00:00:00' WHERE account = 'otp:$phone'");          // giả như 15 phút đã trôi qua
    check('OT03     Hết thời gian khóa thì tra cứu lại bình thường', get("/orders/track?phone=$phone&otp=$otp")['status'] === 200);
    $codes = [];
    for ($i = 0; $i < 5; $i++) $codes[] = post('/orders/track/otp', ['phone' => $phone])['status'];
    check('OT04     Mỗi số nhận tối đa 5 mã trong 15 phút, mã thứ 6 bị từ chối (429)', $codes === [200, 200, 200, 200, 429]);
    $soldOut = array_column($pdo->query('SELECT sku FROM product_variant')->fetchAll(), 'sku');
    $codes = [];
    foreach (array_slice($soldOut, 0, 6) as $s) {
        $pdo->exec("INSERT INTO sourcing_request (sku, customer_name, phone, status, sla_deadline, created_at) SELECT '$s', 'Khách', '0900000921', 'NOT_FOUND', UTC_TIMESTAMP(), UTC_TIMESTAMP()
                    FROM job_state WHERE (SELECT COUNT(*) FROM sourcing_request x WHERE x.phone = '0900000921') < 5");
    }
    pos_stock('IP15-128-HONG', 0);
    $r = post('/sourcing-requests', ['sku' => 'IP15-128-HONG', 'name' => 'Khách', 'phone' => '0900000921']);
    check('OT05     Số điện thoại đã gửi 5 yêu cầu tìm hàng trong 24 giờ thì yêu cầu tiếp theo bị từ chối (429)', $r['status'] === 429);

    echo "\nUS5.3 - Tra cứu bảo hành (bổ sung v1.9.0)\n";
    $phone = '0900000930';
    $imei = imei_moi();
    ban_tai_quay($sku, $phone, $imei, $cashier);
    $r = get("/warranty?imei=$imei");
    check('AC5.3.1  Tra bằng IMEI -> tên máy, ngày nhận, hạn bảo hành 12 tháng, còn hạn',
        $r['status'] === 200 && count($r['data']) === 1 && $r['data'][0]['valid'] === true && strpos($r['data'][0]['product_name'], 'Xiaomi 14') !== false
        && $r['data'][0]['warranty_until'] === date('Y-m-d', strtotime(gmdate('Y-m-d', time() + 7 * 3600) . ' +12 months')));
    check('AC5.3.1  Kết quả tra bằng IMEI không lộ tên và số điện thoại khách', strpos(json_encode($r['data'], JSON_UNESCAPED_UNICODE), $phone) === false
        && strpos(json_encode($r['data'], JSON_UNESCAPED_UNICODE), 'Khách Quầy') === false);
    check('AC5.3.1  IMEI thiếu số -> 400, IMEI không do cửa hàng bán -> 404', get('/warranty?imei=12345')['status'] === 400 && get('/warranty?imei=999999999999999')['status'] === 404);
    $r1 = get("/warranty?phone=$phone");
    post('/orders/track/otp', ['phone' => $phone]);
    $r2 = get("/warranty?phone=$phone&otp=" . otp_of($phone));
    check('AC5.3.2  Tra bằng số điện thoại phải có OTP (thiếu -> 401, đúng -> danh sách máy đã mua)', $r1['status'] === 401 && $r2['status'] === 200 && array_column($r2['data'], 'imei') === [$imei]);
    $r1 = post('/admin/repairs', ['imei' => $imei, 'issue' => 'Loa rè'], $sale);
    $r2 = post('/admin/repairs', ['imei' => '999999999999999', 'issue' => 'Loa rè'], $kho);
    $ticket = post('/admin/repairs', ['imei' => $imei, 'issue' => 'Loa rè'], $kho);
    $r3 = post('/admin/repairs', ['imei' => $imei, 'issue' => 'Loa rè'], $kho);
    check('AC5.3.3  Kho lập phiếu được; Sale -> 403, IMEI lạ -> 404, máy đang có phiếu -> 409',
        $ticket['status'] === 201 && $ticket['data']['in_warranty'] === true && [$r1['status'], $r2['status'], $r3['status']] === [403, 404, 409]);
    $url = '/admin/repairs/' . $ticket['data']['id'];
    $skip = call('PATCH', $url, ['status' => 'DA_XONG', 'note' => 'Xong'], $kho);
    call('PATCH', $url, ['status' => 'DANG_XU_LY'], $kho);
    $seen = get("/warranty?imei=$imei")['data'][0]['repairs'][0];
    check('AC5.3.3  Không nhảy cóc bước (409); khách thấy ngay tiến độ mới', $skip['status'] === 409 && $seen['status'] === 'DANG_XU_LY');
    $noNote = call('PATCH', $url, ['status' => 'DA_XONG'], $kho);
    $done = call('PATCH', $url, ['status' => 'DA_XONG', 'note' => 'Đã thay loa'], $kho);
    check('AC5.3.4  Sửa xong phải ghi kết quả, hệ thống nhắn khách đến nhận máy (FR78)',
        $noNote['status'] === 400 && $done['status'] === 200 && has_message($phone, 'xử lý xong', 'Đã thay loa'));
    $pdo->exec("UPDATE order_item SET warranty_until = '2020-01-01' WHERE imei = '$imei'");
    $late = post('/admin/repairs', ['imei' => $imei, 'issue' => 'Pin yếu'], $kho);
    check('AC5.3.1  Máy hết hạn: khách thấy hết bảo hành, phiếu ghi rõ sửa có phí', get("/warranty?imei=$imei")['data'][0]['valid'] === false && $late['data']['in_warranty'] === false);

    echo "\nUS6.2 - Báo cáo doanh thu (bổ sung v1.9.0)\n";
    $today = gmdate('Y-m-d', time() + 7 * 3600);
    $report = function ($from, $to, $group = 'day') use ($admin) { return get("/admin/reports/revenue?from=$from&to=$to&group_by=$group", $admin); };
    foreach (get('/cashier/refunds', $cashier)['data'] as $refund) {
        if ($refund['order_code'] === $o1['order_code']) post("/cashier/refunds/{$refund['id']}/done", [], $cashier);
    }
    $r = $report($today, $today)['data'];
    check('AC6.2.1  Doanh thu thực thu = tổng các khoản đã xác nhận, không tính khoản chờ hoặc đã hủy',
        $r['collected'] > 0 && $r['collected'] === (int) $value("SELECT SUM(COALESCE(received, amount)) FROM payment WHERE status = 'PAID'"));
    check('AC6.2.1  Tổng theo ngày, theo kênh, theo cách thanh toán đều bằng doanh thu',
        array_sum(array_column($r['by_period'], 'amount')) === $r['collected'] && array_sum($r['by_channel']) === $r['collected'] && array_sum($r['by_method']) === $r['collected']
        && $r['by_channel']['QUAY'] > 0 && $r['by_channel']['ONLINE'] > 0);
    check('AC6.2.1  Đơn hủy, hoàn hàng và số tiền đã hoàn thống kê riêng',
        $r['returned'] === 2 && $r['cancelled'] === (int) $value("SELECT COUNT(*) FROM customer_order WHERE status = 'DA_HUY'")
        && $r['refunded'] === (int) $value("SELECT SUM(amount) FROM refund WHERE status = 'DONE'"));
    $remaining = 0;
    foreach (get('/admin/orders', $admin)['data']['orders'] as $o) {
        if (in_array($o['status'], ['THANH_TOAN_LECH', 'DA_COC', 'DA_THANH_TOAN', 'DA_XAC_NHAN', 'DA_DONG_GOI', 'DANG_GIAO'], true)) $remaining += $o['remaining'];
    }
    check('AC6.2.1  Còn phải thu tính theo BR09, có danh sách máy bán chạy', $r['remaining'] === $remaining && $r['top_products'][0]['sold'] >= $r['top_products'][1]['sold']);
    // Giá trị biên: tiền về lúc 23:59:59 và 00:00:00 giờ Việt Nam phải vào hai ngày khác nhau
    $ids = $pdo->query("SELECT id FROM payment WHERE status = 'PAID' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("UPDATE payment SET paid_at = '2026-03-10 16:59:59' WHERE id = {$ids[0]}");
    $pdo->exec("UPDATE payment SET paid_at = '2026-03-10 17:00:00' WHERE id = {$ids[1]}");
    $days = array_column($report('2026-03-10', '2026-03-11')['data']['by_period'], 'amount', 'period');
    check('AC6.2.1  Khoản thu sát 0 giờ được tính đúng ngày theo giờ Việt Nam', $days['2026-03-10'] > 0 && $days['2026-03-11'] > 0);
    $months = $report('2026-01-15', '2026-03-31', 'month')['data']['by_period'];
    $empty = $report('2025-01-01', '2025-01-31')['data'];
    check('AC6.2.1  Gộp theo tháng đủ các tháng trong kỳ; kỳ không có dữ liệu trả về 0', array_column($months, 'period') === ['2026-01', '2026-02', '2026-03'] && $empty['collected'] === 0 && $empty['orders'] === 0);
    check('AC6.2.1  Vai trò khác Chủ cửa hàng nhận 403', get("/admin/reports/revenue?from=$today&to=$today", $sale)['status'] === 403 && get("/admin/reports/revenue?from=$today&to=$today", $cashier)['status'] === 403);
    check('US6.2    Ngày sai, ngày bắt đầu sau ngày kết thúc, kỳ quá một năm -> 400',
        $report('2026-02-31', $today)['status'] === 400 && $report('2026-03-02', '2026-03-01')['status'] === 400 && $report('2024-01-01', '2026-01-01')['status'] === 400);

    echo "\nVẬN HÀNH - kiểm tra tình trạng, nhật ký, sao lưu và phục hồi (NFR04, NFR06, bổ sung v1.9.0)\n";
    $r = get('/health');
    check('VH01     /health báo hệ thống đang chạy, không trả thông tin nhạy cảm', $r['status'] === 200 && $r['data']['status'] === 'ok' && array_keys($r['data']) === ['status', 'version', 'time', 'last_job']);
    $system = get('/admin/system', $admin)['data'];
    check('VH02     Mỗi ngày tự sao lưu một bản, có ghi nhật ký', count($system['backups']) === 1 && strpos($system['backups'][0]['name'], $today) !== false
        && find($system['logs'], 'message', 'Đã sao lưu CSDL tự động: ' . $system['backups'][0]['name'])['level'] === 'INFO');
    $made = post('/admin/backups', [], $admin);
    check('VH03     Chủ cửa hàng sao lưu ngay được; Sale không xem, không sao lưu, không tải được (403)',
        $made['status'] === 201 && post('/admin/backups', [], $sale)['status'] === 403 && get('/admin/system', $sale)['status'] === 403 && get('/admin/backups/' . $made['data']['file'], $sale)['status'] === 403);
    check('VH04     Không tải được tệp ngoài thư mục sao lưu bằng đường dẫn ../ (404)', get('/admin/backups/..%2F..%2Fconfig.php', $admin)['status'] === 404 && get('/admin/backups/config.php', $admin)['status'] === 404);

    // Diễn tập phục hồi: nạp bản sao lưu vào một CSDL trống rồi so từng bảng với CSDL gốc
    $copy = TEST_DB . '_phuchoi';
    $file = TEST_BACKUP_DIR . '/' . $made['data']['file'];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/database/restore.php') . ' ' . escapeshellarg($file) . ' ' . $copy . ' 2>&1', $output, $exit);
    $different = [];
    $skip = ['job_state', 'message_log', 'audit_log', 'app_log'];                 // các bảng này có thể vừa được ghi thêm sau lúc sao lưu
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $a = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        $b = $pdo->query("SELECT * FROM `$copy`.`$table`")->fetchAll(PDO::FETCH_ASSOC);
        if (!in_array($table, $skip, true) && $a != $b) $different[] = $table;
        if (in_array($table, $skip, true) && count($b) === 0) $different[] = $table;
    }
    $pdo->exec("DROP DATABASE IF EXISTS `$copy`");
    check('VH05     Phục hồi bản sao lưu sang CSDL trống: mọi bảng đơn hàng, thanh toán, sản phẩm giống hệt bản gốc', $exit === 0 && $different === []);

    $pdo->exec('RENAME TABLE voucher TO voucher_tam');                             // cố ý làm hỏng để xem lỗi được ghi lại thế nào
    $r = post('/orders/quote', ['items' => [['sku' => $sku, 'qty' => 1]], 'phone' => '0900000930', 'voucher_code' => 'ABC']);
    $pdo->exec('RENAME TABLE voucher_tam TO voucher');
    $log = get('/admin/system', $admin)['data']['logs'][0];
    check('VH06     Lỗi hệ thống: khách chỉ thấy câu báo chung, chi tiết nằm trong nhật ký mức ERROR',
        $r['status'] === 500 && strpos($r['data']['error']['message'], 'voucher') === false && $log['level'] === 'ERROR' && strpos($log['message'], 'voucher') !== false);

    // CSDL của bản v1.8.x (chưa có cột và bảng mới) được tự nâng cấp, dữ liệu cũ giữ nguyên
    $count = $value('SELECT COUNT(*) FROM customer_order') . '/' . $value('SELECT COUNT(*) FROM payment');
    foreach (['DROP TABLE repair_ticket', 'DROP TABLE app_log', 'ALTER TABLE customer_order DROP COLUMN channel', 'ALTER TABLE order_item DROP COLUMN cost_price, DROP INDEX idx_item_imei',
              'ALTER TABLE payment DROP COLUMN paid_at', 'ALTER TABLE job_state DROP COLUMN backup_day'] as $sql) $pdo->exec($sql);
    $r = get('/health');
    check('VH07     CSDL của bản cũ được tự nâng cấp: giữ nguyên đơn và thanh toán, điền kênh bán, giá nhập, ngày thu tiền',
        $r['status'] === 200 && $count === $value('SELECT COUNT(*) FROM customer_order') . '/' . $value('SELECT COUNT(*) FROM payment')
        && $value("SELECT COUNT(*) FROM customer_order WHERE channel = 'QUAY'") > 0 && $value("SELECT COUNT(*) FROM payment WHERE status = 'PAID' AND paid_at IS NULL") == 0
        && $value("SELECT COUNT(*) FROM order_item i JOIN customer_order o ON o.id = i.order_id WHERE o.status = 'HOAN_TAT' AND i.cost_price IS NULL") == 0);
}

// ---------------- Bật máy chủ thử nghiệm, chạy kiểm thử, tắt máy chủ ----------------
try {
    $mysql = new PDO("mysql:host={$config['DB_HOST']};port={$config['DB_PORT']};charset=utf8mb4", $config['DB_USER'], $config['DB_PASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $mysql->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');      // máy chủ thử nghiệm sẽ tự tạo lại CSDL này với dữ liệu mẫu
} catch (PDOException $e) {
    echo "Không kết nối được MySQL ({$config['DB_HOST']}:{$config['DB_PORT']}). Hãy bật MySQL và kiểm tra config.php rồi chạy lại.\n";
    exit(1);
}

$nowhere = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$serverLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mtm-test-server.log';
$env = array_merge(getenv(), [
    'DB_NAME' => TEST_DB,
    'QR_EXPIRE_MINUTES' => '0.1', 'SALE_SLA_MINUTES' => '0.05', 'SOURCING_SLA_MINUTES' => '0.05', 'JOB_INTERVAL_SECONDS' => '1',
    'BACKUP_DIR' => TEST_BACKUP_DIR,
]);
array_map('unlink', glob(TEST_BACKUP_DIR . '/*.sql') ?: []);             // xóa bản sao lưu của lần kiểm thử trước
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PORT, '-t', $ROOT . '/public', $ROOT . '/server.php'],
    [0 => ['file', $nowhere, 'r'], 1 => ['file', $nowhere, 'w'], 2 => ['file', $serverLog, 'w']], $pipes, $ROOT, $env);

try {
    for ($i = 0; $i < 100; $i++) {           // chờ máy chủ sẵn sàng (yêu cầu đầu tiên cũng là lúc CSDL thử nghiệm được tạo)
        if (get('/products')['status'] === 200) break;
        usleep(200000);
    }
    if ($i === 100) throw new Exception('Máy chủ thử nghiệm không khởi động được. Xem ' . $serverLog . ' và kiểm tra MySQL đã bật chưa.');
    main($config);
    $mysql->exec('USE `' . TEST_DB . '`');
    main_v190($config, $mysql);
} catch (Throwable $e) {
    $failed++;
    echo "\nLỖI KHI CHẠY KIỂM THỬ: " . $e->getMessage() . "\n";
} finally {
    proc_terminate($server);
    proc_close($server);
    $mysql->exec('DROP DATABASE IF EXISTS `' . TEST_DB . '`');
    echo "\nKẾT QUẢ: $passed đạt, $failed không đạt\n";
    exit($failed ? 1 : 0);
}
