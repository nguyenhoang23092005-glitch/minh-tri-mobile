<?php
// Bổ sung v1.9.0 - Theo dõi và sao lưu hệ thống khi vận hành (NFR04, NFR06).

// GET /health  - kiểm tra nhanh hệ thống còn chạy không, ai gọi cũng được nên không trả thông tin nhạy cảm.
// Mất kết nối MySQL thì yêu cầu bị chặn từ public/api/index.php với mã 503, không chạy tới đây.
route('GET', '/health', function ($req) {
    return ['status' => 'ok', 'version' => APP_VERSION, 'time' => now(),
            'last_job' => db_value('SELECT last_run FROM job_state WHERE id = 1')];
});

// Những cấu hình chỉ hợp khi demo. Còn mục nào ở đây thì chưa nên nhận khách thật.
function demo_warnings() {
    $list = [];
    if (config('ENABLE_SIMULATOR')) {
        $list[] = 'Trang giả lập đang mở: ai cũng đọc được tin nhắn (kể cả mã OTP) và giả chuyển khoản được. Tắt simulator trong config.php khi demo xong.';
    }
    if (config('ENABLE_QUICK_LOGIN')) {
        $list[] = 'Ô điền nhanh tài khoản ở trang đăng nhập đang mở. Tắt quick_login trong config.php khi demo xong.';
    }
    foreach (['admin' => 'admin123', 'sale1' => '123456', 'kho1' => '123456', 'thungan1' => '123456', 'mkt1' => '123456'] as $username => $password) {
        $hash = db_value('SELECT password_hash FROM staff_user WHERE username = ? AND active = 1', [$username]);
        if ($hash && password_verify($password, $hash)) $list[] = "Tài khoản $username vẫn dùng mật khẩu mẫu. Đổi ở trang Nhân viên.";
    }
    return $list;
}

// GET /admin/system  - tình trạng hệ thống cho trang Tổng quan của Chủ cửa hàng
route('GET', '/admin/system', function ($req) {
    auth('ADMIN');
    return [
        'version' => APP_VERSION,
        'php' => PHP_VERSION,
        'mysql' => db_value('SELECT VERSION()'),
        'last_job' => db_value('SELECT last_run FROM job_state WHERE id = 1'),
        'errors_24h' => db_value("SELECT COUNT(*) FROM app_log WHERE level = 'ERROR' AND ts > ?", [add_minutes(-24 * 60)]),
        'warnings' => demo_warnings(),
        'backups' => backup_files(),
        'logs' => db_all('SELECT level, message, ts FROM app_log ORDER BY id DESC LIMIT 50'),
    ];
});

// POST /admin/backups  - sao lưu ngay (ví dụ trước khi cập nhật phiên bản mới)
route('POST', '/admin/backups', function ($req) {
    $user = auth('ADMIN');
    $file = backup_database();
    audit($user['username'], 'BACKUP', $file, 'Sao lưu CSDL');
    http_response_code(201);
    return ['file' => $file];
});

// GET /admin/backups/:file  - tải một bản sao lưu về máy
route('GET', '/admin/backups/:file', function ($req) {
    $user = auth('ADMIN');
    // Chỉ nhận tên có trong danh sách, nên không ai lợi dụng được đường dẫn này để đọc tệp khác trên máy chủ
    if (!in_array($req['params']['file'], array_column(backup_files(), 'name'), true)) {
        throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy bản sao lưu');
    }
    $file = $req['params']['file'];
    audit($user['username'], 'BACKUP_DOWNLOAD', $file, 'Tải bản sao lưu về máy');
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    readfile(backup_dir() . '/' . $file);
    exit;                                   // đã trả về tệp nên không trả thêm JSON
});
