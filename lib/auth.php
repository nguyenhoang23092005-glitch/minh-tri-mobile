<?php
// Kiểm tra đăng nhập (JWT) và phân quyền theo vai trò - RBAC (US6.1, FR79)

// ---------------- JWT (JSON Web Token) chuẩn HS256 ----------------
// Token gồm 3 phần nối bằng dấu chấm:  header.payload.chữ_ký
//   chữ_ký = HMAC-SHA256(khóa bí mật, "header.payload")
// Người dùng đọc được nội dung token nhưng không sửa được, vì sửa thì chữ ký không còn khớp.

function base64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode($text) {
    return base64_decode(strtr($text, '-_', '+/'));
}

function jwt_encode($payload) {
    $header = base64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body = base64url_encode(json_encode($payload, JSON_UNESCAPED_UNICODE));
    $signature = base64url_encode(hash_hmac('sha256', "$header.$body", config('JWT_SECRET'), true));
    return "$header.$body.$signature";
}

// Token đúng chữ ký và còn hạn thì trả về nội dung, ngược lại trả về null
function jwt_decode($token) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    list($header, $body, $signature) = $parts;

    $expected = base64url_encode(hash_hmac('sha256', "$header.$body", config('JWT_SECRET'), true));
    if (!hash_equals($expected, $signature)) return null;

    $payload = json_decode(base64url_decode($body), true);
    if (!is_array($payload) || !isset($payload['exp']) || $payload['exp'] < time()) return null;
    return $payload;
}

// Đọc header "Authorization: Bearer <token>". Tùy cách cài PHP mà header nằm ở các biến khác nhau.
function bearer_token() {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strtolower($name) === 'authorization') $header = $value;
        }
    }
    return str_replace('Bearer ', '', $header);
}

// Cột staff_user.active (khóa tài khoản) có từ bản v1.2.0. CSDL tạo từ bản cũ chưa có cột này nên chương trình
// tự thêm khi cần, người dùng không phải nạp lại CSDL. ALTER TABLE tự kết thúc transaction đang mở,
// vì vậy hàm này chỉ được gọi ở đầu yêu cầu (trong auth() và khi đăng nhập), trước mọi transaction.
function staff_schema() {
    static $ready = false;
    if ($ready) return;
    if (!db()->query("SHOW COLUMNS FROM staff_user LIKE 'active'")->fetch()) {
        db()->exec('ALTER TABLE staff_user ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1');
    }
    // Ngày thêm tài khoản (v1.7.2, để sắp xếp ở trang Nhân viên). CSDL cũ: lấy từ nhật ký STAFF_CREATE nếu có,
    // tài khoản mẫu và tài khoản không có trong nhật ký thì để trống (hiện "Không rõ").
    if (!db()->query("SHOW COLUMNS FROM staff_user LIKE 'created_at'")->fetch()) {
        db()->exec('ALTER TABLE staff_user ADD COLUMN created_at DATETIME NULL');
        db()->exec("UPDATE staff_user s JOIN (SELECT entity, MIN(ts) AS ts FROM audit_log WHERE action = 'STAFF_CREATE' GROUP BY entity) a
                    ON a.entity = s.username SET s.created_at = a.ts");
    }
    $ready = true;
}

// Nhân viên của token đang gửi lên, đọc lại từ CSDL ở mỗi yêu cầu: Chủ cửa hàng vừa khóa tài khoản hay đổi vai trò
// (trang Nhân viên) thì có hiệu lực ngay, không phải chờ token hết hạn sau 8 giờ.
// Từ v1.7.0: token cấp trước lần đổi/đặt lại mật khẩu gần nhất cũng bị từ chối.
function staff_session() {
    $token = jwt_decode(bearer_token());
    // Token của tài khoản khách hàng (kind = customer, xem services/customer.php) không dùng được cho API quản trị
    if (!$token || isset($token['kind']) || !isset($token['role'])) {
        throw new AppError(401, 'UNAUTHENTICATED', 'Chưa đăng nhập hoặc phiên làm việc đã hết hạn');
    }
    login_schema();
    $user = db_one('SELECT id, username, full_name, role, active, must_change_password, password_changed_at FROM staff_user WHERE username = ?',
        [$token['username'] ?? '']);
    if (!$user || !$user['active']) {
        throw new AppError(401, 'UNAUTHENTICATED', 'Tài khoản đã bị khóa hoặc không còn tồn tại');
    }
    if (token_outdated($token, $user['password_changed_at'])) {
        throw new AppError(401, 'UNAUTHENTICATED', 'Mật khẩu vừa được đổi. Vui lòng đăng nhập lại');
    }
    return ['username' => $user['username'], 'full_name' => $user['full_name'], 'role' => $user['role'],
            'must_change_password' => (bool) $user['must_change_password'], 'id' => (int) $user['id']];
}

// ---------------- Phân quyền ----------------
// Gọi ở dòng đầu của hàm xử lý API cần đăng nhập:
//   $user = auth();                 chỉ cần đăng nhập
//   $user = auth('SALE', 'KHO');    phải có vai trò SALE hoặc KHO
// ADMIN (Chủ cửa hàng) luôn được phép. Hàm trả về ['username' => ..., 'full_name' => ..., 'role' => ...]
function auth(...$roles) {
    $user = staff_session();
    // Đang dùng mật khẩu tạm (v1.7.0): chỉ được đổi mật khẩu, chưa được làm việc khác
    if ($user['must_change_password']) {
        throw new AppError(403, 'PASSWORD_CHANGE_REQUIRED', 'Bạn đang dùng mật khẩu tạm. Vui lòng đổi mật khẩu trước khi tiếp tục');
    }
    unset($user['must_change_password'], $user['id']);
    $allowed = count($roles) === 0 || $user['role'] === 'ADMIN' || in_array($user['role'], $roles, true);
    if (!$allowed) {
        throw new AppError(403, 'FORBIDDEN', 'Tài khoản không có quyền thực hiện chức năng này');
    }
    return $user;
}
