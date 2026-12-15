<?php
// Bổ sung v1.7.0 - Đăng nhập chung và lấy lại mật khẩu.
//
// Khách và nhân viên đăng nhập ở cùng một form (public/login.html). Máy chủ nhận ra loại tài khoản theo dạng chữ:
// số điện thoại 10 số (0xxxxxxxxx) là khách, còn lại là tên đăng nhập của nhân viên (tên này bắt buộc có chữ cái).
// Sau khi đăng nhập, trang web tự chuyển: khách về trang trước đó, nhân viên vào trang quản trị đúng vai trò.
//
// Quên mật khẩu:
//   Khách        nhận OTP qua SMS về số điện thoại của tài khoản rồi tự đặt mật khẩu mới.
//   Nhân viên    gửi yêu cầu; Chủ cửa hàng xác nhận đúng người rồi duyệt, hệ thống cấp mật khẩu tạm
//                (chỉ Chủ cửa hàng thấy, đọc cho nhân viên). Nhân viên phải đổi mật khẩu ngay lần đăng nhập đầu.
//   Chủ cửa hàng nhờ Chủ cửa hàng khác duyệt như trên, hoặc dùng một mã khôi phục đã tạo và cất sẵn.
//
// Các API cũ /auth/login (nhân viên) và /customers/login (khách) vẫn dùng được và cũng có khóa tạm.

const RESET_OTP_MINUTES = 5;          // OTP lấy lại mật khẩu của khách hiệu lực 5 phút
const RESET_OTP_TRIES = 5;            // nhập sai 5 lần thì mã bị hủy, phải xin mã mới
const RESET_OTP_PER_DAY = 5;          // mỗi số điện thoại nhận tối đa 5 mã mỗi ngày, cách nhau ít nhất 1 phút

// POST /auth/login-any  { identifier, password }
// -> { kind: 'customer', token, customer, redirect }  hoặc  { kind: 'staff', token, user, redirect }
route('POST', '/auth/login-any', function ($req) {
    $identifier = trim(str($req['body'], 'identifier'));
    $password = str($req['body'], 'password');
    if ($identifier === '' || $password === '') {
        throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập số điện thoại hoặc tên đăng nhập và mật khẩu');
    }
    // Sai tài khoản hay sai mật khẩu đều báo chung một câu, không cho biết tài khoản nào có thật
    $generic = 'Sai thông tin đăng nhập. Vui lòng kiểm tra lại';
    if (is_phone($identifier)) {
        try {
            $result = customer_sign_in($identifier, $password);
        } catch (AppError $e) {
            if ($e->status === 401) throw new AppError(401, 'UNAUTHENTICATED', $generic);
            throw $e;
        }
        return ['kind' => 'customer', 'redirect' => 'index.html'] + $result;
    }
    try {
        $result = staff_sign_in(strtolower($identifier), $password);
    } catch (AppError $e) {
        // Giữ nguyên câu báo "tài khoản đã bị khóa" và "mật khẩu tạm đã hết hạn": chỉ hiện khi mật khẩu đã đúng
        if ($e->status === 401 && strpos($e->getMessage(), 'Sai tên đăng nhập') === 0) {
            throw new AppError(401, 'UNAUTHENTICATED', $generic);
        }
        throw $e;
    }
    $user = $result['user'];
    $redirect = $user['must_change_password'] ? 'admin/change-password.html' : 'admin/' . STAFF_FIRST_PAGE[$user['role']];
    return ['kind' => 'staff', 'redirect' => $redirect] + $result;
});

// ---------------- Khách quên mật khẩu: OTP qua SMS ----------------

// POST /customers/password/otp  { phone }
// Luôn trả cùng một câu, dù số đó có tài khoản hay không và dù đã quá giới hạn gửi, để không ai dò được số nào là khách.
route('POST', '/customers/password/otp', function ($req) {
    $phone = trim(str($req['body'], 'phone'));
    if (!is_phone($phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Số điện thoại gồm 10 chữ số, bắt đầu bằng số 0');
    login_schema();
    $row = db_one('SELECT * FROM customer_account WHERE phone = ?', [$phone]);
    if ($row) {
        $today = substr(now(), 0, 10);
        $sentToday = $row['reset_sent_day'] === $today ? (int) $row['reset_sent_count'] : 0;
        $tooSoon = $row['reset_sent_at'] !== null && $row['reset_sent_at'] > add_minutes(-1);
        if (!$tooSoon && $sentToday < RESET_OTP_PER_DAY) {
            $otp = (string) random_int(100000, 999999);
            // Chỉ lưu bản băm của OTP, như mật khẩu
            db_run('UPDATE customer_account SET reset_otp_hash = ?, reset_otp_expires_at = ?, reset_otp_tries = 0,
                    reset_sent_at = ?, reset_sent_day = ?, reset_sent_count = ? WHERE id = ?',
                [password_hash($otp, PASSWORD_BCRYPT), add_minutes(RESET_OTP_MINUTES), now(), $today, $sentToday + 1, $row['id']]);
            notify('SMS', $phone, "Minh Trí Mobile: mã đặt lại mật khẩu của bạn là $otp (hiệu lực " . RESET_OTP_MINUTES
                . ' phút). Không chia sẻ mã này cho bất kỳ ai, kể cả nhân viên cửa hàng.');
        }
    }
    return ['ok' => true, 'message' => 'Nếu số điện thoại này đã có tài khoản, mã OTP sẽ được gửi qua SMS trong giây lát. '
        . 'Mỗi số nhận tối đa ' . RESET_OTP_PER_DAY . ' mã mỗi ngày, cách nhau ít nhất 1 phút.'];
});

// POST /customers/password/reset  { phone, otp, new_password }  -> đặt mật khẩu mới và đăng nhập luôn
// Các máy khác đang đăng nhập tài khoản này bị đăng xuất (phòng trường hợp mất điện thoại hoặc lộ mật khẩu).
route('POST', '/customers/password/reset', function ($req) {
    $phone = trim(str($req['body'], 'phone'));
    $otp = trim(str($req['body'], 'otp'));
    $password = customer_password_input($req['body'], 'new_password');
    login_schema();
    $row = db_one('SELECT * FROM customer_account WHERE phone = ?', [$phone]);
    $invalid = new AppError(401, 'OTP_INVALID', 'Mã OTP không đúng hoặc đã hết hạn. Hãy bấm "Gửi lại mã" để nhận mã mới');
    if (!$row || $row['reset_otp_hash'] === null || $row['reset_otp_expires_at'] < now()) throw $invalid;
    if (!password_verify($otp, $row['reset_otp_hash'])) {
        $tries = (int) $row['reset_otp_tries'] + 1;
        if ($tries >= RESET_OTP_TRIES) {
            db_run('UPDATE customer_account SET reset_otp_hash = NULL, reset_otp_expires_at = NULL, reset_otp_tries = 0 WHERE id = ?', [$row['id']]);
        } else {
            db_run('UPDATE customer_account SET reset_otp_tries = ? WHERE id = ?', [$tries, $row['id']]);
        }
        throw $invalid;
    }
    $row['password_changed_at'] = password_stamp('customer_account', $row['id']);
    db_run('UPDATE customer_account SET password_hash = ?, password_changed_at = ?, reset_otp_hash = NULL,
            reset_otp_expires_at = NULL, reset_otp_tries = 0 WHERE id = ?',
        [password_hash($password, PASSWORD_BCRYPT), $row['password_changed_at'], $row['id']]);
    clear_login_failures($phone);
    notify('SMS', $phone, 'Minh Trí Mobile: mật khẩu tài khoản của bạn vừa được đặt lại. Nếu không phải bạn, hãy gọi hotline của cửa hàng.');
    return ['token' => customer_token($row), 'customer' => customer_info($row)];
});

// ---------------- Nhân viên quên mật khẩu: Chủ cửa hàng duyệt ----------------

// POST /auth/forgot  { username }  - gửi yêu cầu đặt lại mật khẩu cho Chủ cửa hàng duyệt
// Luôn trả cùng một câu, dù tên đăng nhập có thật hay không.
route('POST', '/auth/forgot', function ($req) {
    $username = strtolower(trim(str($req['body'], 'username')));
    if ($username === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập tên đăng nhập');
    login_schema();
    $staff = db_one('SELECT * FROM staff_user WHERE username = ? AND active = 1', [$username]);
    if ($staff) {
        // Mỗi tài khoản chỉ có một yêu cầu đang chờ; yêu cầu quá 24 giờ coi như hết hạn
        $pending = db_value("SELECT 1 FROM password_reset_request WHERE staff_id = ? AND status = 'PENDING' AND created_at >= ?",
            [$staff['id'], add_minutes(-RESET_HOURS * 60)]);
        if (!$pending) {
            db_insert("INSERT INTO password_reset_request (staff_id, username, status, created_at) VALUES (?, ?, 'PENDING', ?)",
                [$staff['id'], $staff['username'], now()]);
            audit($staff['username'], 'RESET_REQUEST', $staff['username'], 'Gửi yêu cầu đặt lại mật khẩu');
        }
    }
    return ['ok' => true, 'message' => 'Đã ghi nhận yêu cầu. Hãy báo Chủ cửa hàng để được xác nhận và nhận mật khẩu tạm. '
        . 'Yêu cầu có hiệu lực trong ' . RESET_HOURS . ' giờ.'];
});

// GET /admin/password-requests  - các yêu cầu đang chờ duyệt (chưa quá 24 giờ)
route('GET', '/admin/password-requests', function ($req) {
    auth('ADMIN');
    return db_all("SELECT r.id, r.username, r.created_at, s.full_name, s.role
                   FROM password_reset_request r JOIN staff_user s ON s.id = r.staff_id
                   WHERE r.status = 'PENDING' AND r.created_at >= ? AND s.active = 1 ORDER BY r.created_at",
        [add_minutes(-RESET_HOURS * 60)]);
});

function pending_reset_request($id) {
    $row = db_one("SELECT * FROM password_reset_request WHERE id = ?", [$id]);
    if (!$row) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy yêu cầu');
    if ($row['status'] !== 'PENDING' || $row['created_at'] < add_minutes(-RESET_HOURS * 60)) {
        throw new AppError(409, 'INVALID_STATE', 'Yêu cầu này đã được xử lý hoặc đã hết hạn');
    }
    return $row;
}

// POST /admin/password-requests/:id/approve  -> { username, temp_password, expires_at }
// Mật khẩu tạm chỉ trả về MỘT lần cho Chủ cửa hàng, CSDL chỉ lưu bản băm. Hết hạn sau 24 giờ nếu chưa dùng.
route('POST', '/admin/password-requests/:id/approve', function ($req) {
    $admin = auth('ADMIN');
    $request = pending_reset_request((int) $req['params']['id']);
    // Chủ cửa hàng không tự duyệt yêu cầu của chính mình: phải nhờ Chủ cửa hàng khác hoặc dùng mã khôi phục
    if ($request['username'] === $admin['username']) {
        throw new AppError(409, 'INVALID_STATE', 'Không thể tự duyệt yêu cầu của chính mình');
    }
    $staff = db_one('SELECT * FROM staff_user WHERE id = ? AND active = 1', [$request['staff_id']]);
    if (!$staff) throw new AppError(409, 'INVALID_STATE', 'Tài khoản này đang bị khóa hoặc không còn tồn tại');

    $temp = readable_secret(10);
    $expires = add_minutes(RESET_HOURS * 60);
    db_transaction(function () use ($staff, $request, $admin, $temp, $expires) {
        db_run('UPDATE staff_user SET password_hash = ?, must_change_password = 1, temp_expires_at = ?, password_changed_at = ? WHERE id = ?',
            [password_hash($temp, PASSWORD_BCRYPT), $expires, password_stamp('staff_user', $staff['id']), $staff['id']]);
        db_run("UPDATE password_reset_request SET status = 'APPROVED', decided_at = ?, decided_by = ? WHERE id = ?",
            [now(), $admin['username'], $request['id']]);
        audit($admin['username'], 'RESET_APPROVE', $staff['username'], 'Duyệt yêu cầu, cấp mật khẩu tạm hiệu lực ' . RESET_HOURS . ' giờ');
    });
    clear_login_failures($staff['username']);
    return ['username' => $staff['username'], 'full_name' => $staff['full_name'], 'temp_password' => $temp, 'expires_at' => $expires];
});

// POST /admin/password-requests/:id/reject  - từ chối (ví dụ không xác nhận được đúng người)
route('POST', '/admin/password-requests/:id/reject', function ($req) {
    $admin = auth('ADMIN');
    $request = pending_reset_request((int) $req['params']['id']);
    db_run("UPDATE password_reset_request SET status = 'REJECTED', decided_at = ?, decided_by = ? WHERE id = ?",
        [now(), $admin['username'], $request['id']]);
    audit($admin['username'], 'RESET_REJECT', $request['username'], 'Từ chối yêu cầu đặt lại mật khẩu');
    return ['ok' => true];
});

// POST /auth/change-password  { old_password, new_password }  -> token mới
// Nhân viên tự đổi mật khẩu; bắt buộc khi đang dùng mật khẩu tạm. Các phiên đăng nhập khác bị đăng xuất.
route('POST', '/auth/change-password', function ($req) {
    $user = staff_session();
    check_login_lock($user['username']);
    $row = db_one('SELECT * FROM staff_user WHERE id = ?', [$user['id']]);
    if (!password_verify(str($req['body'], 'old_password'), $row['password_hash'])) {
        record_login_failure($user['username']);
        throw new AppError(400, 'VALIDATION_ERROR', 'Mật khẩu hiện tại không đúng');
    }
    $password = staff_password_input(['password' => str($req['body'], 'new_password')]);
    if (password_verify($password, $row['password_hash'])) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Mật khẩu mới phải khác mật khẩu hiện tại');
    }
    $row['password_changed_at'] = password_stamp('staff_user', $row['id']);
    db_run('UPDATE staff_user SET password_hash = ?, must_change_password = 0, temp_expires_at = NULL, password_changed_at = ? WHERE id = ?',
        [password_hash($password, PASSWORD_BCRYPT), $row['password_changed_at'], $row['id']]);
    clear_login_failures($user['username']);
    audit($user['username'], 'PASSWORD_CHANGE', $user['username'], 'Tự đổi mật khẩu');
    $row['must_change_password'] = 0;
    $result = staff_token($row);
    return $result + ['redirect' => 'admin/' . STAFF_FIRST_PAGE[$row['role']]];
});

// ---------------- Mã khôi phục của Chủ cửa hàng ----------------

// GET /admin/recovery-codes  -> { remaining, created_at, only_admin }
// only_admin = true khi cửa hàng chỉ có một Chủ cửa hàng: trang Nhân viên nhắc tạo thêm tài khoản dự phòng.
route('GET', '/admin/recovery-codes', function ($req) {
    $admin = auth('ADMIN');
    $id = (int) db_value('SELECT id FROM staff_user WHERE username = ?', [$admin['username']]);
    return ['remaining' => (int) db_value('SELECT COUNT(*) FROM recovery_code WHERE staff_id = ? AND used_at IS NULL', [$id]),
            'created_at' => db_value('SELECT MAX(created_at) FROM recovery_code WHERE staff_id = ?', [$id]),
            'only_admin' => other_active_admin_count($id) === 0];
});

// POST /admin/recovery-codes  -> { codes: [8 mã] }  - tạo bộ mã mới, bộ cũ hết hiệu lực
// Mã chỉ hiện MỘT lần; CSDL chỉ lưu bản băm. Mỗi mã dùng được một lần.
route('POST', '/admin/recovery-codes', function ($req) {
    $admin = auth('ADMIN');
    $id = (int) db_value('SELECT id FROM staff_user WHERE username = ?', [$admin['username']]);
    $codes = [];
    for ($i = 0; $i < RECOVERY_CODE_COUNT; $i++) {
        $raw = readable_secret(8);
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4);
    }
    db_transaction(function () use ($id, $codes, $admin) {
        db_run('DELETE FROM recovery_code WHERE staff_id = ?', [$id]);
        foreach ($codes as $code) {
            db_run('INSERT INTO recovery_code (staff_id, code_hash, created_at) VALUES (?, ?, ?)',
                [$id, password_hash(normalize_recovery_code($code), PASSWORD_BCRYPT), now()]);
        }
        audit($admin['username'], 'RECOVERY_CODES', $admin['username'], 'Tạo bộ ' . count($codes) . ' mã khôi phục mới (bộ cũ hết hiệu lực)');
    });
    return ['codes' => $codes];
});

// POST /auth/recover  { username, code, new_password }  - Chủ cửa hàng quên mật khẩu, dùng một mã khôi phục
// Sai 5 lần thì khóa tạm 15 phút như đăng nhập.
route('POST', '/auth/recover', function ($req) {
    $username = strtolower(trim(str($req['body'], 'username')));
    $code = normalize_recovery_code(str($req['body'], 'code'));
    $password = staff_password_input(['password' => str($req['body'], 'new_password')]);
    login_schema();
    $lockKey = 'recover:' . $username;
    check_login_lock($lockKey);

    $staff = db_one("SELECT * FROM staff_user WHERE username = ? AND role = 'ADMIN' AND active = 1", [$username]);
    $match = null;
    if ($staff && strlen($code) === 8) {
        foreach (db_all('SELECT id, code_hash FROM recovery_code WHERE staff_id = ? AND used_at IS NULL', [$staff['id']]) as $row) {
            if (password_verify($code, $row['code_hash'])) { $match = $row; break; }
        }
    }
    if (!$match) {
        record_login_failure($lockKey);
        throw new AppError(401, 'UNAUTHENTICATED', 'Tên đăng nhập hoặc mã khôi phục không đúng');
    }
    $staff['password_changed_at'] = password_stamp('staff_user', $staff['id']);
    db_transaction(function () use ($staff, $match, $password) {
        db_run('UPDATE recovery_code SET used_at = ? WHERE id = ?', [now(), $match['id']]);
        db_run('UPDATE staff_user SET password_hash = ?, must_change_password = 0, temp_expires_at = NULL, password_changed_at = ? WHERE id = ?',
            [password_hash($password, PASSWORD_BCRYPT), $staff['password_changed_at'], $staff['id']]);
        audit($staff['username'], 'RECOVERY_CODE_USED', $staff['username'], 'Dùng mã khôi phục để đặt lại mật khẩu');
    });
    clear_login_failures($lockKey);
    clear_login_failures($staff['username']);
    $staff['must_change_password'] = 0;
    $remaining = (int) db_value('SELECT COUNT(*) FROM recovery_code WHERE staff_id = ? AND used_at IS NULL', [$staff['id']]);
    return staff_token($staff) + ['remaining' => $remaining, 'redirect' => 'admin/' . STAFF_FIRST_PAGE['ADMIN']];
});
