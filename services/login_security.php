<?php
// Bảo vệ đăng nhập và lấy lại mật khẩu (bổ sung v1.7.0):
//  - Khóa tạm sau nhiều lần đăng nhập sai (thiết kế ở Bước 3 có, nay mới làm).
//  - Mật khẩu tạm của nhân viên (Chủ cửa hàng cấp khi duyệt yêu cầu "Quên mật khẩu") phải đổi ngay lần đăng nhập đầu.
//  - Đổi hoặc đặt lại mật khẩu thì các phiên đăng nhập cũ (token cấp trước thời điểm đó) hết hiệu lực.
//  - Mã khôi phục dùng một lần cho Chủ cửa hàng.

const LOGIN_MAX_FAILS = 5;            // sai liên tiếp bấy nhiêu lần thì khóa tạm
const LOGIN_LOCK_MINUTES = 15;        // thời gian khóa tạm
const RESET_HOURS = 24;               // yêu cầu đặt lại mật khẩu và mật khẩu tạm hết hạn sau 24 giờ
const RECOVERY_CODE_COUNT = 8;        // số mã khôi phục mỗi lần tạo

// Trang đầu tiên của từng vai trò sau khi đăng nhập (giống FIRST_PAGE trong public/js/common.js)
const STAFF_FIRST_PAGE = ['ADMIN' => 'dashboard.html', 'SALE' => 'orders.html', 'KHO' => 'sourcing.html',
                          'THUNGAN' => 'cashier.html', 'MARKETING' => 'products.html'];

// Bảng và cột mới của v1.7.0. CSDL tạo từ bản cũ được tự nâng cấp khi cần, không phải nạp lại.
// Bảng recovery_code được tạo sau cùng nên "đã có bảng này" nghĩa là CSDL đã đủ.
// ALTER/CREATE tự kết thúc transaction đang mở, nên hàm này chỉ được gọi trước mọi transaction.
function login_schema() {
    static $ready = false;
    if ($ready) return;
    staff_schema();
    if (!db()->query("SHOW TABLES LIKE 'recovery_code'")->fetch()) {
        customer_schema();
        $add = function ($table, $column, $definition) {
            if (!db()->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch()) {
                db()->exec("ALTER TABLE $table ADD COLUMN $column $definition");
            }
        };
        $add('staff_user', 'must_change_password', 'TINYINT(1) NOT NULL DEFAULT 0');
        $add('staff_user', 'temp_expires_at', 'DATETIME NULL');
        $add('staff_user', 'password_changed_at', 'DATETIME NULL');
        $add('customer_account', 'password_changed_at', 'DATETIME NULL');
        $add('customer_account', 'reset_otp_hash', 'VARCHAR(255) NULL');
        $add('customer_account', 'reset_otp_expires_at', 'DATETIME NULL');
        $add('customer_account', 'reset_otp_tries', 'INT NOT NULL DEFAULT 0');
        $add('customer_account', 'reset_sent_at', 'DATETIME NULL');
        $add('customer_account', 'reset_sent_day', 'DATE NULL');
        $add('customer_account', 'reset_sent_count', 'INT NOT NULL DEFAULT 0');
        db()->exec("CREATE TABLE IF NOT EXISTS login_attempt (
            account      VARCHAR(80) PRIMARY KEY,
            failed       INT NOT NULL DEFAULT 0,
            last_failed  DATETIME NULL,
            locked_until DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS password_reset_request (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            staff_id   INT NOT NULL,
            username   VARCHAR(50) NOT NULL,
            status     ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
            created_at DATETIME NOT NULL,
            decided_at DATETIME NULL,
            decided_by VARCHAR(50) NULL,
            KEY idx_reset_staff (staff_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS recovery_code (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            staff_id   INT NOT NULL,
            code_hash  VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL,
            used_at    DATETIME NULL,
            KEY idx_recovery_staff (staff_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    $ready = true;
}

// ---------------- Khóa tạm khi đăng nhập sai nhiều lần ----------------
// $account: tên đăng nhập hoặc số điện thoại (không trùng nhau vì tên đăng nhập nhân viên không được có dạng số điện thoại),
// hoặc 'recover:<tên>' cho mã khôi phục. Khóa theo tài khoản, kể cả tài khoản không tồn tại, để không lộ tên nào có thật.

function lock_key($account) {
    return mb_substr(mb_strtolower(trim((string) $account)), 0, 80);
}

// Đang bị khóa thì báo 429 kèm số phút còn lại
function check_login_lock($account) {
    login_schema();
    $row = db_one('SELECT locked_until FROM login_attempt WHERE account = ?', [lock_key($account)]);
    if ($row && $row['locked_until'] !== null && $row['locked_until'] > now()) {
        $minutes = max(1, (int) ceil((strtotime($row['locked_until'] . ' UTC') - time()) / 60));
        throw new AppError(429, 'TOO_MANY_ATTEMPTS', "Bạn đã nhập sai quá " . LOGIN_MAX_FAILS . " lần. Vui lòng thử lại sau $minutes phút");
    }
}

// Ghi một lần sai. Sai đủ LOGIN_MAX_FAILS lần trong vòng LOGIN_LOCK_MINUTES phút thì khóa tạm và ghi nhật ký.
function record_login_failure($account) {
    $key = lock_key($account);
    $row = db_one('SELECT * FROM login_attempt WHERE account = ?', [$key]);
    $stale = !$row || $row['last_failed'] === null || $row['last_failed'] < add_minutes(-LOGIN_LOCK_MINUTES)
        || ($row['locked_until'] !== null && $row['locked_until'] <= now());
    $failed = ($stale ? 0 : (int) $row['failed']) + 1;
    $locked = $failed >= LOGIN_MAX_FAILS ? add_minutes(LOGIN_LOCK_MINUTES) : null;
    db_run('INSERT INTO login_attempt (account, failed, last_failed, locked_until) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE failed = VALUES(failed), last_failed = VALUES(last_failed), locked_until = VALUES(locked_until)',
        [$key, $locked ? 0 : $failed, now(), $locked]);
    if ($locked) audit('Hệ thống', 'LOGIN_LOCKED', $key, 'Sai ' . LOGIN_MAX_FAILS . ' lần liên tiếp, khóa tạm ' . LOGIN_LOCK_MINUTES . ' phút');
}

function clear_login_failures($account) {
    login_schema();
    db_run('DELETE FROM login_attempt WHERE account = ?', [lock_key($account)]);
}

// ---------------- Phiên cũ hết hiệu lực sau khi đổi mật khẩu ----------------
// Mỗi token ghi lại thời điểm đổi mật khẩu gần nhất lúc được cấp (pwc). Đổi hoặc đặt lại mật khẩu thì thời điểm này đổi,
// nên mọi token cấp trước đó không còn khớp và bị từ chối. Token cấp trước v1.7.0 không có pwc: chỉ hợp lệ khi chưa đổi lần nào.
function token_outdated($payload, $changedAt) {
    return (string) ($payload['pwc'] ?? '') !== (string) ($changedAt ?? '');
}

// ---------------- Mật khẩu tạm và mã khôi phục ----------------
// Bỏ các ký tự dễ đọc nhầm (0/O, 1/l/I) để Chủ cửa hàng đọc cho nhân viên qua điện thoại không bị sai
function readable_secret($length) {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $text = '';
    for ($i = 0; $i < $length; $i++) $text .= $chars[random_int(0, strlen($chars) - 1)];
    return $text;
}

// Mốc "đổi mật khẩu" mới cho một tài khoản, luôn muộn hơn mốc đang lưu. Token chỉ còn hiệu lực khi mang đúng mốc này
// (xem token_outdated), nên hai lần đổi trong cùng một giây vẫn phải ra hai mốc khác nhau; nếu không, token cấp
// giữa hai lần đổi vẫn dùng được sau lần đổi thứ hai. $table: 'staff_user' hoặc 'customer_account'.
function password_stamp($table, $id) {
    $before = to_time(db_value("SELECT password_changed_at FROM $table WHERE id = ?", [$id]));
    return gmdate('Y-m-d H:i:s', max(time(), $before + 1));
}

// Mã khôi phục dạng ABCD-EFGH; khi nhập lại thì bỏ dấu gạch, khoảng trắng và không phân biệt hoa thường
function normalize_recovery_code($code) {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));
}

function staff_token($user) {
    $info = ['username' => $user['username'], 'full_name' => $user['full_name'], 'role' => $user['role']];
    return ['token' => jwt_encode($info + ['pwc' => (string) ($user['password_changed_at'] ?? ''), 'iat' => time(), 'exp' => time() + config('LOGIN_HOURS') * 3600]),
            'user' => $info + ['must_change_password' => (bool) ($user['must_change_password'] ?? false)]];
}

function other_active_admin_count($staffId) {
    return (int) db_value("SELECT COUNT(*) FROM staff_user WHERE role = 'ADMIN' AND active = 1 AND id <> ?", [$staffId]);
}
