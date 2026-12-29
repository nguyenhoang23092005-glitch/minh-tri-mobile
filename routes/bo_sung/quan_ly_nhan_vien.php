<?php
// BỔ SUNG (v1.2.0) - Quản lý tài khoản nhân viên, chỉ Chủ cửa hàng (ADMIN) dùng được.
// Ứng với dòng "Người dùng và Vai trò" của ma trận phân quyền ở Bước 3 của báo cáo: tạo tài khoản, đổi vai trò,
// đặt lại mật khẩu, khóa và mở khóa. Không có xóa hẳn: tên nhân viên còn nằm trong lịch sử đơn hàng và
// nhật ký thao tác, nên nhân viên nghỉ việc thì KHÓA tài khoản.

const STAFF_ROLES = ['ADMIN', 'SALE', 'KHO', 'THUNGAN', 'MARKETING'];

// Thông tin tài khoản trả về cho trình duyệt (không bao giờ kèm mật khẩu đã băm)
function staff_info($row) {
    return ['id' => $row['id'], 'username' => $row['username'], 'full_name' => $row['full_name'],
            'role' => $row['role'], 'active' => (bool) $row['active'],
            'must_change_password' => !empty($row['must_change_password']),
            'created_at' => $row['created_at'] ?? null];                         // ngày thêm tài khoản (v1.7.2), có thể trống   // đang dùng mật khẩu tạm (v1.7.0)
}

function staff_name_input($body) {
    $name = limit(trim(str($body, 'full_name')), 100, 'Họ tên');
    if (preg_match_all('/./us', $name) < 2) throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập họ tên nhân viên');
    return $name;
}
function staff_role_input($body) {
    $role = str($body, 'role');
    if (!in_array($role, STAFF_ROLES, true)) throw new AppError(400, 'VALIDATION_ERROR', 'Vai trò không hợp lệ');
    return $role;
}
function staff_password_input($body) {
    $password = str($body, 'password');
    if (strlen($password) < 6 || strlen($password) > 72) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Mật khẩu phải có từ 6 ký tự trở lên');
    }
    return $password;
}

// Số Chủ cửa hàng còn hoạt động, không tính tài khoản $exceptId. Dùng để không bao giờ khóa hết quản trị viên.
function other_active_admins($exceptId) {
    return (int) db_value("SELECT COUNT(*) FROM staff_user WHERE role = 'ADMIN' AND active = 1 AND id <> ?", [$exceptId]);
}

// GET /auth/quick-logins  - tên đăng nhập và vai trò của các tài khoản đang hoạt động, cho ô "Điền nhanh tài khoản"
// ở trang đăng nhập. KHÔNG trả về mật khẩu (máy chủ chỉ có mật khẩu đã băm). API này không cần đăng nhập nên chỉ bật
// khi demo: đặt ENABLE_QUICK_LOGIN = false trong config.php thì API báo 404 và trang đăng nhập tự ẩn ô điền nhanh.
route('GET', '/auth/quick-logins', function ($req) {
    if (!config('ENABLE_QUICK_LOGIN')) throw new AppError(404, 'NOT_FOUND', 'Chức năng điền nhanh tài khoản đang tắt');
    staff_schema();
    return db_all('SELECT username, role FROM staff_user WHERE active = 1 ORDER BY id');
});

// GET /admin/staff  - danh sách tài khoản nhân viên
route('GET', '/admin/staff', function ($req) {
    auth('ADMIN');
    return array_map('staff_info', db_all('SELECT * FROM staff_user ORDER BY id'));
});

// POST /admin/staff  { username, full_name, role, password }  - tạo tài khoản cho nhân viên mới
route('POST', '/admin/staff', function ($req) {
    $admin = auth('ADMIN');
    $username = strtolower(trim(str($req['body'], 'username')));
    if (!preg_match('/^[a-z0-9_.]{3,30}$/', $username)) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Tên đăng nhập gồm 3-30 ký tự: chữ thường không dấu, số, dấu chấm hoặc gạch dưới');
    }
    // Form đăng nhập chung phân biệt khách (số điện thoại) với nhân viên (tên đăng nhập) theo dạng chữ (v1.7.0)
    if (!preg_match('/[a-z]/', $username)) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Tên đăng nhập phải có ít nhất một chữ cái, để không trùng dạng số điện thoại của khách');
    }
    $name = staff_name_input($req['body']);
    $role = staff_role_input($req['body']);
    $password = staff_password_input($req['body']);

    if (db_value('SELECT 1 FROM staff_user WHERE username = ?', [$username])) {
        throw new AppError(409, 'USERNAME_TAKEN', 'Tên đăng nhập này đã có người dùng');
    }
    // Mật khẩu được băm bằng bcrypt; CSDL không lưu mật khẩu gốc
    $id = db_insert('INSERT INTO staff_user (username, password_hash, full_name, role, active, created_at) VALUES (?, ?, ?, ?, 1, ?)',
        [$username, password_hash($password, PASSWORD_BCRYPT), $name, $role, now()]);
    audit($admin['username'], 'STAFF_CREATE', $username, "Tạo tài khoản $name, vai trò $role");

    http_response_code(201);
    return staff_info(db_one('SELECT * FROM staff_user WHERE id = ?', [$id]));
});

// PATCH /admin/staff/:id  { full_name?, role?, active?, password? }  - chỉ sửa những trường được gửi lên
route('PATCH', '/admin/staff/:id', function ($req) {
    $admin = auth('ADMIN');
    $body = $req['body'];
    $staff = db_one('SELECT * FROM staff_user WHERE id = ?', [(int) $req['params']['id']]);
    if (!$staff) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy tài khoản nhân viên');
    $self = $staff['username'] === $admin['username'];
    $changes = [];                                        // mô tả thay đổi để ghi nhật ký

    if (array_key_exists('full_name', $body)) {
        $name = staff_name_input($body);
        if ($name !== $staff['full_name']) {
            db_run('UPDATE staff_user SET full_name = ? WHERE id = ?', [$name, $staff['id']]);
            $changes[] = "Đổi họ tên thành $name";
        }
    }
    if (array_key_exists('role', $body)) {
        $role = staff_role_input($body);
        if ($role !== $staff['role']) {
            // Không tự hạ quyền của mình và không để cửa hàng hết Chủ cửa hàng
            if ($self) throw new AppError(409, 'INVALID_STATE', 'Không thể tự đổi vai trò của chính mình');
            if ($staff['role'] === 'ADMIN' && $staff['active'] && other_active_admins($staff['id']) === 0) {
                throw new AppError(409, 'INVALID_STATE', 'Phải còn ít nhất một tài khoản Chủ cửa hàng đang hoạt động');
            }
            db_run('UPDATE staff_user SET role = ? WHERE id = ?', [$role, $staff['id']]);
            $changes[] = "Đổi vai trò {$staff['role']} thành $role";
        }
    }
    if (array_key_exists('active', $body)) {
        $active = !empty($body['active']);
        if ($active !== (bool) $staff['active']) {
            if (!$active && $self) throw new AppError(409, 'INVALID_STATE', 'Không thể tự khóa tài khoản của chính mình');
            if (!$active && $staff['role'] === 'ADMIN' && other_active_admins($staff['id']) === 0) {
                throw new AppError(409, 'INVALID_STATE', 'Phải còn ít nhất một tài khoản Chủ cửa hàng đang hoạt động');
            }
            db_run('UPDATE staff_user SET active = ? WHERE id = ?', [$active ? 1 : 0, $staff['id']]);
            $changes[] = $active ? 'Mở khóa tài khoản' : 'Khóa tài khoản';
        }
    }
    if (array_key_exists('password', $body)) {
        $password = staff_password_input($body);
        login_schema();
        // Chủ cửa hàng đặt lại mật khẩu cho người khác: đó là mật khẩu tạm, nhân viên phải đổi ngay lần đăng nhập đầu,
        // để Chủ cửa hàng không biết mật khẩu cuối cùng. Phiên đăng nhập cũ của tài khoản đó hết hiệu lực (v1.7.0).
        db_run('UPDATE staff_user SET password_hash = ?, must_change_password = ?, temp_expires_at = NULL, password_changed_at = ? WHERE id = ?',
            [password_hash($password, PASSWORD_BCRYPT), $self ? 0 : 1, password_stamp('staff_user', $staff['id']), $staff['id']]);
        clear_login_failures($staff['username']);
        $changes[] = 'Đặt lại mật khẩu';                  // nhật ký chỉ ghi việc đã đặt lại, không ghi mật khẩu
    }

    if ($changes) audit($admin['username'], 'STAFF_UPDATE', $staff['username'], implode('; ', $changes));
    return staff_info(db_one('SELECT * FROM staff_user WHERE id = ?', [$staff['id']]));
});
