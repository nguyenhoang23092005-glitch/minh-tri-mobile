<?php
// EPIC 6 - US6.1: Đăng nhập, phân quyền theo vai trò, ẩn giá nhập/lợi nhuận, nhật ký thao tác (FR79-FR83)
// Hàm kiểm tra quyền auth() nằm ở lib/auth.php và được gọi ở dòng đầu của mọi API quản trị.

// POST /auth/login  { username, password }  ->  { token, user }
route('POST', '/auth/login', function ($req) {
    return staff_sign_in(str($req['body'], 'username'), str($req['body'], 'password'));
});

// Đăng nhập nhân viên; dùng chung cho API ở trên và form đăng nhập chung (v1.7.0, routes/bo_sung/dang_nhap.php).
// Sai 5 lần liên tiếp thì khóa tạm 15 phút.
function staff_sign_in($username, $password) {
    login_schema();
    check_login_lock($username);
    $user = db_one('SELECT * FROM staff_user WHERE username = ?', [$username]);

    // So sánh mật khẩu người dùng nhập với chuỗi băm bcrypt đã lưu
    if (!$user || !password_verify($password, $user['password_hash'])) {
        record_login_failure($username);
        throw new AppError(401, 'UNAUTHENTICATED', 'Sai tên đăng nhập hoặc mật khẩu');
    }
    // Tài khoản bị Chủ cửa hàng khóa ở trang Nhân viên (chỉ báo sau khi mật khẩu đã đúng)
    if (!$user['active']) {
        throw new AppError(401, 'UNAUTHENTICATED', 'Tài khoản đã bị khóa. Vui lòng liên hệ Chủ cửa hàng');
    }
    // Mật khẩu tạm quá 24 giờ chưa dùng thì hết hiệu lực (v1.7.0)
    if ($user['must_change_password'] && $user['temp_expires_at'] !== null && $user['temp_expires_at'] < now()) {
        throw new AppError(401, 'UNAUTHENTICATED', 'Mật khẩu tạm đã hết hạn. Hãy bấm "Quên mật khẩu?" để gửi yêu cầu mới');
    }
    clear_login_failures($username);

    // JWT chứa tên và vai trò; trình duyệt gửi kèm token này trong mọi yêu cầu quản trị
    audit($user['username'], 'LOGIN', 'staff_user', 'Đăng nhập');
    return staff_token($user);
}

// GET /auth/me  - tài khoản đang đăng nhập, đọc từ CSDL. Trang quản trị gọi khi mở trang để biết vai trò hiện tại
// (Chủ cửa hàng có thể vừa đổi vai trò của nhân viên này ở trang Nhân viên).
route('GET', '/auth/me', function ($req) {
    $user = staff_session();          // đang dùng mật khẩu tạm vẫn gọi được, để trang quản trị biết mà chuyển sang trang đổi mật khẩu
    unset($user['id']);
    return $user;
});

// GET /admin/products  - mọi nhân viên xem được; chỉ ADMIN thấy giá nhập và lợi nhuận gộp (FR80, FR81, BR06)
// Sản phẩm đã ngừng kinh doanh (v1.3.0) xếp cuối danh sách.
route('GET', '/admin/products', function ($req) {
    $user = auth();
    product_schema();
    $products = db_all('SELECT * FROM product ORDER BY discontinued, id');
    foreach ($products as $i => $product) {
        $products[$i]['hidden'] = (bool) $product['hidden'];
        $products[$i]['discontinued'] = (bool) $product['discontinued'];
        $products[$i]['commitments'] = (string) $product['commitments'];
        $products[$i]['images'] = product_images($product['id']);        // ảnh tải lên, kèm id để xóa (v1.4.0)
        $variants = db_all('SELECT v.* FROM product_variant v WHERE v.product_id = ? ORDER BY ' . VARIANT_ORDER, [$product['id']]);
        foreach ($variants as $j => $v) {
            $variants[$j]['atp'] = max(0, stock_atp($v['sku']));
            if ($user['role'] === 'ADMIN') {
                $variants[$j]['gross_profit'] = $v['price'] - $v['cost_price'];
                $variants[$j]['in_use'] = sku_in_use($v['sku']);     // đã có đơn/hồ sơ thì không xóa hẳn được
            } else {
                unset($variants[$j]['cost_price']);            // loại trường nhạy cảm khỏi dữ liệu trả về
            }
        }
        $products[$i]['variants'] = $variants;
    }
    return $products;
});

// GET /admin/reports/profit  - doanh thu, giá vốn, lợi nhuận gộp của các đơn đã hoàn tất (FR80)
// Tài khoản khác ADMIN gọi vào sẽ nhận lỗi 403 từ hàm auth() (AC6.1.1)
route('GET', '/admin/reports/profit', function ($req) {
    auth('ADMIN');
    // Giá vốn là giá nhập đã chốt lúc xuất kho (order_item.cost_price, sửa ở v1.9.0). Chỉ khi máy được bán bằng bản cũ,
    // chưa có giá chốt, mới lấy giá nhập hiện tại của sản phẩm.
    $row = db_one("SELECT COALESCE(SUM(i.unit_price), 0) AS revenue, COALESCE(SUM(COALESCE(i.cost_price, v.cost_price)), 0) AS cost
                   FROM order_item i JOIN customer_order o ON o.id = i.order_id JOIN product_variant v ON v.sku = i.sku
                   WHERE o.status = 'HOAN_TAT'");
    $orders = db_one("SELECT COUNT(*) AS n, COALESCE(SUM(discount), 0) AS discount FROM customer_order WHERE status = 'HOAN_TAT'");
    $revenue = (int) $row['revenue'];          // SUM() của MySQL trả về kiểu DECIMAL (chuỗi) nên đổi về số nguyên
    $cost = (int) $row['cost'];
    $discount = (int) $orders['discount'];     // voucher làm giảm số tiền thực thu nên cũng trừ vào lợi nhuận
    return ['orders' => $orders['n'], 'revenue' => $revenue, 'discount' => $discount, 'cost' => $cost,
            'gross_profit' => $revenue - $discount - $cost];
});

// GET /admin/audit-logs  - nhật ký thao tác (FR83). Không có API sửa/xóa nhật ký.
route('GET', '/admin/audit-logs', function ($req) {
    auth('ADMIN');
    return db_all('SELECT * FROM audit_log ORDER BY id DESC LIMIT 200');
});
