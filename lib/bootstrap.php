<?php
// Nạp các file dùng chung. Được gọi từ public/api/index.php (Website), cron.php và database/reset.php.

const APP_VERSION = '1.9.1';              // số phiên bản, đổi cùng lúc với CHANGELOG.md mỗi lần phát hành

date_default_timezone_set('UTC');          // mọi thời gian trong hệ thống tính theo giờ UTC, trình duyệt tự đổi sang giờ địa phương

require __DIR__ . '/helpers.php';
require __DIR__ . '/db.php';
require __DIR__ . '/router.php';
require __DIR__ . '/auth.php';

require __DIR__ . '/../services/log.php';
require __DIR__ . '/../services/security.php';
require __DIR__ . '/../services/stock.php';
require __DIR__ . '/../services/order_status.php';
require __DIR__ . '/../services/order_service.php';
require __DIR__ . '/../services/order_otp.php';         // mã OTP tra cứu đơn và bảo hành
require __DIR__ . '/../services/sourcing.php';
require __DIR__ . '/../services/backup.php';            // sao lưu CSDL (bổ sung v1.9.0)
require __DIR__ . '/../services/jobs.php';
require __DIR__ . '/../services/customer.php';          // tài khoản khách hàng (bổ sung v1.1.0)
require __DIR__ . '/../services/login_security.php';    // khóa tạm, mật khẩu tạm, mã khôi phục (bổ sung v1.7.0)
require __DIR__ . '/../services/product.php';           // thêm, xóa, ngừng kinh doanh sản phẩm (bổ sung v1.3.0)
