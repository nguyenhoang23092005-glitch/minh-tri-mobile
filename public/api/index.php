<?php
// Điểm vào của mọi API:  /api/v1/...
// File .htaccess (Apache) hoặc server.php (máy chủ có sẵn của PHP) chuyển các đường dẫn /api/v1/... về file này.

// Trả kết quả dạng JSON cho trình duyệt
function send_json($data, $status = 0) {
    if ($status) http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    // Thời gian trong CSDL có dạng 'YYYY-MM-DD HH:MM:SS' (giờ UTC) -> đổi sang chuẩn ISO 8601 '...T...Z'
    // để JavaScript trên trình duyệt hiểu đúng và tự đổi sang giờ địa phương
    array_walk_recursive($data, function (&$value) {
        if (is_string($value) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $value)) {
            $value = str_replace(' ', 'T', $value) . 'Z';
        }
    });
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

// Kiểm tra môi trường trước khi nạp mã nguồn, để báo lỗi dễ hiểu thay vì trang trắng
if (PHP_VERSION_ID < 70400) {
    send_json(array('error' => array('code' => 'INTERNAL_ERROR', 'message' => 'Website cần PHP 7.4 trở lên, máy đang chạy PHP ' . PHP_VERSION)), 500);
    exit;
}
foreach (array('pdo_mysql', 'openssl') as $extension) {
    if (!extension_loaded($extension)) {
        send_json(array('error' => array('code' => 'INTERNAL_ERROR',
            'message' => "PHP chưa bật extension $extension. Mở file php.ini, bỏ dấu ; trước dòng extension=$extension rồi khởi động lại máy chủ")), 500);
        exit;
    }
}

ini_set('display_errors', '0');             // không in cảnh báo của PHP lẫn vào dữ liệu JSON
// Cảnh báo của PHP (đọc biến chưa có, sai kiểu...) được đổi thành ngoại lệ để xử lý chung một chỗ ở cuối file
set_error_handler(function ($level, $message, $file, $line) {
    if ($level === E_DEPRECATED || $level === E_USER_DEPRECATED) return false;
    if (!(error_reporting() & $level)) return true;          // lệnh có dấu @ phía trước: nơi gọi đã tự kiểm tra kết quả và báo lỗi riêng
    throw new ErrorException($message, 0, $level, $file, $line);
});

require __DIR__ . '/../../lib/bootstrap.php';

// Khai báo các API (mục 3.5 của báo cáo). Thư mục routes/ chia theo Epic, mỗi User Story một file:
//   routes/epic1_san_pham/us1_1_xem_san_pham.php, routes/epic3_dat_hang/us3_2_thanh_toan_qr.php, ...
$routes = __DIR__ . '/../../routes';
foreach (glob($routes . '/epic*/us*.php') as $file) {
    require $file;
}
foreach (glob($routes . '/bo_sung/*.php') as $file) {                  // chức năng bổ sung ngoài 6 Epic: tài khoản, vận hành
    require $file;
}
if (config('ENABLE_SIMULATOR')) require $routes . '/simulator.php';     // giả lập POS, ngân hàng (không thuộc Epic nào)

try {
    // '/minh-tri-mobile-php/api/v1/orders/1001/public?x=1'  ->  '/orders/1001/public'
    $uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $path = substr($uri, strpos($uri, '/api/v1') + strlen('/api/v1'));

    // Đọc JSON trình duyệt gửi lên. Giữ lại nội dung gốc (raw) để kiểm tra chữ ký Webhook.
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    $req = ['params' => [], 'query' => $_GET, 'body' => is_array($body) ? $body : [], 'raw' => $raw];

    upgrade_database();                     // CSDL tạo từ bản cũ: tự thêm cột, thêm bảng còn thiếu (lib/db.php)
    run_jobs_if_due();                      // job nền: hết hạn QR, nhắc SLA, hết hạn tìm hàng, sao lưu mỗi ngày (services/jobs.php)

    send_json(dispatch($_SERVER['REQUEST_METHOD'], $path, $req));

} catch (AppError $e) {
    // Lỗi nghiệp vụ: trả về theo một định dạng thống nhất { error: { code, message } }
    send_json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->status);

} catch (Throwable $e) {
    if ($e instanceof PDOException && strpos((string) $e->getCode(), '22') === 0) {
        // SQLSTATE nhóm 22: dữ liệu sai kiểu hoặc vượt quá giới hạn của cột
        send_json(['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Dữ liệu gửi lên không hợp lệ hoặc vượt quá giới hạn cho phép']], 400);
    } else {
        // Người dùng chỉ thấy câu báo chung; chi tiết lỗi nằm trong nhật ký để Chủ cửa hàng và nhóm phát triển xem
        app_log('ERROR', $_SERVER['REQUEST_METHOD'] . ' ' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) . ': '
            . $e->getMessage() . ' (' . basename($e->getFile()) . ', dòng ' . $e->getLine() . ')');
        send_json(['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Lỗi hệ thống, vui lòng thử lại']], 500);
    }
}
