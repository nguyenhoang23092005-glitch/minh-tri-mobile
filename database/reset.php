<?php
// Xóa cơ sở dữ liệu cũ và tạo lại với dữ liệu mẫu:
//     php database/reset.php
// (Cách khác: mở phpMyAdmin, chọn CSDL minhtri_mobile rồi Import lại file database/minhtri_mobile.sql)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Chi chay bang dong lenh');
}

require __DIR__ . '/../lib/bootstrap.php';

try {
    db_install(true);
    echo 'Da tao lai co so du lieu "' . config('DB_NAME') . "\" voi du lieu mau.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Khong tao lai duoc co so du lieu: ' . $e->getMessage() . "\n");
    exit(1);
}
