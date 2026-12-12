<?php
// Tài khoản khách hàng (bổ sung ở bản v1.1.0, nằm ngoài 6 Epic của Phase 1).
// Tài khoản là TÙY CHỌN: khách vẫn đặt hàng và tra cứu đơn bằng OTP như cũ khi không đăng nhập.
// Có tài khoản thì: tự điền thông tin khi đặt hàng, xem "Đơn hàng của tôi" và hủy đơn không cần OTP.

// Hai bảng của tài khoản khách. CSDL tạo từ bản v1.0.x chưa có hai bảng này nên chương trình tự tạo khi cần,
// người dùng không phải nạp lại CSDL. (CSDL cài mới đã có sẵn từ database/minhtri_mobile.sql.)
// Lưu ý: CREATE TABLE tự kết thúc transaction đang mở, nên hàm này chỉ được gọi TRƯỚC khi mở transaction.
function customer_schema() {
    static $ready = false;
    if ($ready) return;
    if (!db()->query("SHOW TABLES LIKE 'customer_account_order'")->fetch()) {
        db()->exec("CREATE TABLE IF NOT EXISTS customer_account (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            phone         VARCHAR(15)  NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            full_name     VARCHAR(100) NOT NULL,
            address       VARCHAR(255) NOT NULL DEFAULT '',
            created_at    DATETIME     NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS customer_account_order (
            order_id    INT PRIMARY KEY,
            customer_id INT NOT NULL,
            KEY idx_customer (customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    $ready = true;
}

// Thông tin tài khoản trả về cho trình duyệt (không bao giờ kèm mật khẩu đã băm)
function customer_info($row) {
    return ['id' => $row['id'], 'phone' => $row['phone'], 'full_name' => $row['full_name'],
            'address' => $row['address'], 'created_at' => $row['created_at']];
}

// Token của khách là JWT có 'kind' => 'customer'. Hàm auth() của nhân viên từ chối loại token này,
// nên tài khoản khách không thể gọi được API quản trị.
function customer_token($row) {
    // pwc: thời điểm đổi mật khẩu gần nhất lúc cấp token. Đổi mật khẩu thì token cũ không còn khớp (v1.7.0).
    return jwt_encode(['kind' => 'customer', 'customer_id' => $row['id'], 'pwc' => (string) ($row['password_changed_at'] ?? ''),
                       'iat' => time(), 'exp' => time() + config('CUSTOMER_LOGIN_DAYS') * 86400]);
}

// Khách đang đăng nhập (đọc header "X-Customer-Token"), không đăng nhập thì trả về null.
// Dùng header riêng để không lẫn với token của nhân viên ở header Authorization.
function current_customer() {
    $payload = jwt_decode($_SERVER['HTTP_X_CUSTOMER_TOKEN'] ?? '');
    if (!$payload || ($payload['kind'] ?? '') !== 'customer') return null;
    login_schema();
    $row = db_one('SELECT * FROM customer_account WHERE id = ?', [(int) ($payload['customer_id'] ?? 0)]);
    // Đã đổi hoặc lấy lại mật khẩu sau khi token này được cấp (ví dụ máy cũ bị mất): coi như chưa đăng nhập (v1.7.0)
    if ($row && token_outdated($payload, $row['password_changed_at'])) return null;
    return $row;
}

// Dùng ở dòng đầu các API chỉ dành cho khách đã đăng nhập
function require_customer() {
    $customer = current_customer();
    if (!$customer) {
        throw new AppError(401, 'CUSTOMER_UNAUTHENTICATED', 'Vui lòng đăng nhập tài khoản khách hàng');
    }
    return $customer;
}

// Mã đơn (MTM-1001) -> id của đơn, chỉ khi đơn đó được đặt bằng tài khoản này.
// Đơn không tồn tại và đơn của người khác đều báo chung "Không tìm thấy" để không làm lộ thông tin.
function customer_order_id($customer, $code) {
    $id = parse_code($code);
    $owned = db_value('SELECT 1 FROM customer_account_order WHERE order_id = ? AND customer_id = ?', [$id, $customer['id']]);
    if (!$owned) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy đơn hàng');
    return $id;
}
