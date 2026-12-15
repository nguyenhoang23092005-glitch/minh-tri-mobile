<?php
// BỔ SUNG (v1.1.0) - Tài khoản khách hàng: đăng ký, đăng nhập, hồ sơ, đơn hàng của tôi.
// Chức năng nằm ngoài 6 Epic của Phase 1 nên đặt ở thư mục routes/bo_sung/. Các hàm dùng chung ở services/customer.php.

// Kiểm tra họ tên, địa chỉ, mật khẩu khách nhập
function customer_name_input($body) {
    $name = limit(trim(str($body, 'full_name')), 100, 'Họ tên');
    if (preg_match_all('/./us', $name) < 2) throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập họ tên');
    return $name;
}
function customer_password_input($body, $key = 'password') {
    $password = str($body, $key);
    // bcrypt chỉ dùng 72 byte đầu của mật khẩu nên giới hạn luôn ở đó
    if (strlen($password) < 6 || strlen($password) > 72) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Mật khẩu phải có từ 6 ký tự trở lên');
    }
    return $password;
}

// POST /customers/register  { full_name, phone, password }  ->  { token, customer }
route('POST', '/customers/register', function ($req) {
    customer_schema();
    $name = customer_name_input($req['body']);
    $phone = str($req['body'], 'phone');
    if (!is_phone($phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Số điện thoại phải gồm 10 chữ số và bắt đầu bằng 0');
    $password = customer_password_input($req['body']);

    if (db_value('SELECT 1 FROM customer_account WHERE phone = ?', [$phone])) {
        throw new AppError(409, 'PHONE_TAKEN', 'Số điện thoại này đã có tài khoản. Hãy đăng nhập');
    }
    try {
        // Mật khẩu được băm bằng bcrypt, giống tài khoản nhân viên; CSDL không lưu mật khẩu gốc
        $id = db_insert('INSERT INTO customer_account (phone, password_hash, full_name, created_at) VALUES (?, ?, ?, ?)',
            [$phone, password_hash($password, PASSWORD_BCRYPT), $name, now()]);
    } catch (PDOException $e) {
        // Hai yêu cầu đăng ký cùng một số gửi tới cùng lúc: ràng buộc UNIQUE của cột phone chặn yêu cầu thứ hai
        if (strpos((string) $e->getCode(), '23') !== 0) throw $e;
        throw new AppError(409, 'PHONE_TAKEN', 'Số điện thoại này đã có tài khoản. Hãy đăng nhập');
    }
    audit('Khách ' . $phone, 'CUSTOMER_REGISTER', 'customer_account', 'Tạo tài khoản khách hàng');

    $row = db_one('SELECT * FROM customer_account WHERE id = ?', [$id]);
    http_response_code(201);
    return ['token' => customer_token($row), 'customer' => customer_info($row)];
});

// POST /customers/login  { phone, password }  ->  { token, customer }
route('POST', '/customers/login', function ($req) {
    return customer_sign_in(str($req['body'], 'phone'), str($req['body'], 'password'));
});

// Đăng nhập khách bằng số điện thoại; dùng chung cho API cũ ở trên và form đăng nhập chung (v1.7.0).
// Sai 5 lần liên tiếp thì khóa tạm 15 phút.
function customer_sign_in($phone, $password) {
    login_schema();
    check_login_lock($phone);
    $row = db_one('SELECT * FROM customer_account WHERE phone = ?', [$phone]);
    // Sai số điện thoại hay sai mật khẩu đều báo chung một câu, để không cho dò số nào đã có tài khoản
    if (!$row || !password_verify($password, $row['password_hash'])) {
        record_login_failure($phone);
        throw new AppError(401, 'CUSTOMER_UNAUTHENTICATED', 'Sai số điện thoại hoặc mật khẩu');
    }
    clear_login_failures($phone);
    return ['token' => customer_token($row), 'customer' => customer_info($row)];
}

// GET /customers/me  - hồ sơ của khách đang đăng nhập
route('GET', '/customers/me', function ($req) {
    return customer_info(require_customer());
});

// PATCH /customers/me  { full_name, address }  - sửa họ tên, địa chỉ nhận hàng mặc định (số điện thoại không đổi được)
route('PATCH', '/customers/me', function ($req) {
    $customer = require_customer();
    $name = customer_name_input($req['body']);
    $address = limit(trim(str($req['body'], 'address')), 255, 'Địa chỉ');
    db_run('UPDATE customer_account SET full_name = ?, address = ? WHERE id = ?', [$name, $address, $customer['id']]);
    return customer_info(db_one('SELECT * FROM customer_account WHERE id = ?', [$customer['id']]));
});

// POST /customers/me/password  { old_password, new_password }  - đổi mật khẩu
route('POST', '/customers/me/password', function ($req) {
    $customer = require_customer();
    if (!password_verify(str($req['body'], 'old_password'), $customer['password_hash'])) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Mật khẩu hiện tại không đúng');
    }
    $password = customer_password_input($req['body'], 'new_password');
    // Ghi thời điểm đổi để các máy khác đang đăng nhập bị đăng xuất; máy đang dùng nhận token mới (v1.7.0)
    $customer['password_changed_at'] = password_stamp('customer_account', $customer['id']);
    db_run('UPDATE customer_account SET password_hash = ?, password_changed_at = ? WHERE id = ?',
        [password_hash($password, PASSWORD_BCRYPT), $customer['password_changed_at'], $customer['id']]);
    return ['ok' => true, 'token' => customer_token($customer)];
});

// GET /customers/me/orders  - "Đơn hàng của tôi": các đơn đặt khi đang đăng nhập tài khoản này, mới nhất ở trên
route('GET', '/customers/me/orders', function ($req) {
    $customer = require_customer();
    $ids = db_all('SELECT order_id FROM customer_account_order WHERE customer_id = ? ORDER BY order_id DESC LIMIT 50', [$customer['id']]);
    $orders = [];
    foreach ($ids as $row) {
        $order = get_order($row['order_id']);
        $orders[] = [
            'order_code' => $order['code'], 'created_at' => $order['created_at'],
            'status' => $order['status'], 'status_label' => $order['status_label'],
            'delivery_type' => $order['delivery_type'], 'total' => $order['total'],
            'paid' => $order['paid'], 'remaining' => $order['remaining'],
            'items' => array_column($order['items'], 'product_name'),
        ];
    }
    return $orders;
});

// GET /customers/me/orders/:code  - chi tiết một đơn của mình, cùng nội dung với trang tra cứu nhưng không cần OTP
route('GET', '/customers/me/orders/:code', function ($req) {
    $customer = require_customer();
    return order_tracking_view(customer_order_id($customer, $req['params']['code']));
});

// POST /customers/me/orders/:code/cancel  { reason }  - hủy đơn của mình khi đơn chưa xuất kho (FR53, BR08), không cần OTP
route('POST', '/customers/me/orders/:code/cancel', function ($req) {
    $customer = require_customer();
    $id = customer_order_id($customer, $req['params']['code']);
    $reason = limit(trim(str($req['body'], 'reason')), 255, 'Lý do hủy') ?: 'Khách hủy đơn';
    $refund = cancel_order($id, 'Khách hàng', $reason);
    return ['status' => 'DA_HUY', 'refund_amount' => $refund];
});
