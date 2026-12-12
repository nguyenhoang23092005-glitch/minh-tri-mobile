<?php
// Cấu hình chung của hệ thống.
// Các giá trị có thể đổi bằng biến môi trường (dùng khi kiểm thử để rút ngắn thời gian chờ).
return [
    // Kết nối MySQL / MariaDB. Mặc định khớp với XAMPP: tài khoản root, không có mật khẩu
    'DB_HOST' => getenv('DB_HOST') ?: '127.0.0.1',
    'DB_PORT' => (int) (getenv('DB_PORT') ?: 3306),
    'DB_NAME' => getenv('DB_NAME') ?: 'minhtri_mobile',
    'DB_USER' => getenv('DB_USER') ?: 'root',
    'DB_PASS' => getenv('DB_PASS') ?: '',

    // Khóa bí mật: KHI TRIỂN KHAI THẬT phải đổi và đặt trong biến môi trường
    'JWT_SECRET'     => getenv('JWT_SECRET') ?: 'minh-tri-mobile-jwt-secret',
    'WEBHOOK_SECRET' => getenv('WEBHOOK_SECRET') ?: 'minh-tri-mobile-webhook-secret',
    'AES_KEY'        => getenv('AES_KEY') ?: 'minh-tri-mobile-aes-key',
    'LOGIN_HOURS'    => 8,                                                       // thời hạn của một phiên đăng nhập
    'CUSTOMER_LOGIN_DAYS' => 30,                                                 // tài khoản khách hàng: giữ đăng nhập 30 ngày

    // Quy tắc nghiệp vụ
    'DEPOSIT_RATE'          => 0.05,                                             // BR01: đơn đi tỉnh cọc 5% (dưới 10%)
    'QR_EXPIRE_MINUTES'     => (float) (getenv('QR_EXPIRE_MINUTES') ?: 15),      // BR05: giữ hàng 15 phút
    'SALE_SLA_MINUTES'      => (float) (getenv('SALE_SLA_MINUTES') ?: 5),        // BR06: Sale gọi xác nhận trong 5 phút
    'SOURCING_SLA_MINUTES'  => (float) (getenv('SOURCING_SLA_MINUTES') ?: 30),   // BR02: tìm nguồn hàng trong 30 phút
    'SOURCING_HOLD_MINUTES' => 30,                                               // giữ máy vừa tìm được cho khách
    'VOUCHER_VALUE'         => 300000,                                           // BR02: voucher xin lỗi
    'VOUCHER_DAYS'          => 30,                                               // BR10: hạn dùng và giới hạn 1 voucher/30 ngày
    'WARRANTY_MONTHS'       => 12,                                               // FR51: bảo hành tiêu chuẩn
    'SHIPPING_FEE'          => ['PICKUP' => 0, 'CITY' => 30000, 'PROVINCE' => 50000],   // FR40: bảng phí giả lập

    // Tài khoản nhận tiền hiển thị trên mã QR (số liệu giả lập, không dùng để chuyển tiền thật)
    'BANK' => ['name' => 'Ngân hàng Demo', 'account' => '0000 1111 2222', 'owner' => 'CUA HANG MINH TRI MOBILE'],

    'JOB_INTERVAL_SECONDS' => (float) (getenv('JOB_INTERVAL_SECONDS') ?: 10),   // chu kỳ chạy job nền
    'ENABLE_SIMULATOR'     => getenv('ENABLE_SIMULATOR') !== 'false',            // trang giả lập POS/ngân hàng (chỉ dùng khi demo)
    'ENABLE_QUICK_LOGIN'   => getenv('ENABLE_QUICK_LOGIN') !== 'false',          // ô "Điền nhanh tài khoản" ở trang đăng nhập nhân viên (chỉ dùng khi demo)
];
