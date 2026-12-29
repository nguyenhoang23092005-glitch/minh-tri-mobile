<?php
// Các hàm nhỏ dùng chung trong toàn bộ dự án

// Đọc một giá trị trong config.php, ví dụ: config('QR_EXPIRE_MINUTES')
function config($key) {
    static $config = null;
    if ($config === null) $config = require __DIR__ . '/../config.php';
    return $config[$key];
}

// Lỗi nghiệp vụ. Ném ra ở bất kỳ đâu, public/api/index.php sẽ trả về đúng mã HTTP và mã lỗi (mục 3.5.C của báo cáo)
class AppError extends Exception {
    public $status;        // mã HTTP: 400, 401, 403, 404, 409, 422...
    public $errorCode;     // mã lỗi dạng chữ: VALIDATION_ERROR, NOT_FOUND, INVALID_STATE...

    public function __construct($status, $errorCode, $message) {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
    }
}

// ---------------- Thời gian ----------------
// Thời gian được lưu kiểu DATETIME theo giờ UTC và do PHP tạo ra (không dùng NOW() của MySQL),
// nên kết quả không phụ thuộc múi giờ cài trên máy chủ CSDL. Chuỗi 'YYYY-MM-DD HH:MM:SS' so sánh được trực tiếp.
function now() {
    return gmdate('Y-m-d H:i:s');
}

function add_minutes($minutes) {
    return gmdate('Y-m-d H:i:s', time() + (int) round($minutes * 60));
}

// Đổi chuỗi thời gian trong CSDL thành số giây (Unix time) để tính khoảng cách giữa hai thời điểm
function to_time($datetime) {
    return $datetime ? strtotime($datetime . ' UTC') : 0;
}

// Ngày theo giờ Việt Nam (UTC+7) của một thời điểm trong CSDL: '2026-12-28 18:30:00' (UTC) -> '2026-12-29'
function vn_day($datetime) {
    return gmdate('Y-m-d', to_time($datetime) + 7 * 3600);
}

// Lúc 0 giờ của một ngày theo giờ Việt Nam, đổi ra giờ UTC để so sánh với CSDL: '2026-12-29' -> '2026-12-28 17:00:00'
function vn_midnight($day) {
    return gmdate('Y-m-d H:i:s', strtotime($day . ' 00:00:00 UTC') - 7 * 3600);
}

// ---------------- Kiểm tra và định dạng dữ liệu ----------------

// Số điện thoại Việt Nam: 10 chữ số, bắt đầu bằng 0
function is_phone($text) {
    return is_string($text) && preg_match('/^0\d{9}$/D', $text) === 1;
}

// IMEI gồm đúng 15 chữ số
function is_imei($text) {
    return is_string($text) && preg_match('/^\d{15}$/D', $text) === 1;
}

// Định dạng tiền: 25000000 -> '25.000.000đ'
function vnd($amount) {
    return number_format($amount, 0, ',', '.') . 'đ';
}

// Đường dẫn tới một trang của Website để đưa vào tin nhắn gửi khách và nhân viên.
// Website đặt trong thư mục con (ví dụ http://localhost/minh-tri-mobile-php/) thì đường dẫn phải kèm thư mục đó:
//   site_path('/payment.html?order=1001')  ->  '/minh-tri-mobile-php/payment.html?order=1001'
function site_path($path) {
    $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $at = strpos($uri, '/api/v1');
    return ($at === false ? '' : substr($uri, 0, $at)) . $path;
}

// ---------------- Đọc dữ liệu trình duyệt gửi lên ----------------

// Lấy một trường dạng chuỗi; không có trường đó (hoặc không phải chuỗi/số) thì trả về chuỗi rỗng
function str($data, $key) {
    $value = is_array($data) && isset($data[$key]) ? $data[$key] : '';
    return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
}

// Đổi một giá trị thành số, giống Number() của JavaScript: '24500000' -> 24500000; không phải số thì trả về null
function num($value) {
    if (is_int($value) || is_float($value)) return $value;
    return is_string($value) && is_numeric($value) ? $value + 0 : null;
}

// Chặn chuỗi dài hơn độ rộng của cột trong CSDL (đếm theo ký tự, chữ có dấu tính là 1 ký tự)
function limit($text, $max, $label) {
    $length = preg_match_all('/./us', $text);
    if ($length === false || $length > $max) {
        throw new AppError(400, 'VALIDATION_ERROR', "$label không được dài quá $max ký tự");
    }
    return $text;
}

// Cắt bớt chuỗi cho vừa cột khi ghi nhật ký (không làm vỡ chữ có dấu)
function cut($text, $max) {
    return preg_match('/^.{0,' . $max . '}/us', (string) $text, $match) ? $match[0] : '';
}

// Kiểm tra danh sách IMEI gửi lên: đủ số lượng máy trong đơn, mỗi IMEI đúng 15 chữ số
function valid_imeis($imeis, $order) {
    if (!is_array($imeis) || count($imeis) !== count($order['items'])) return false;
    foreach ($imeis as $imei) {
        if (!is_imei($imei)) return false;
    }
    return true;
}
