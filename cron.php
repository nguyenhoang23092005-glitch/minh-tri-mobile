<?php
// Chạy các job nền (hết hạn giữ hàng, nhắc SLA, hết hạn tìm nguồn hàng, sao lưu mỗi ngày) bằng dòng lệnh:
//     php cron.php
// Bình thường job tự chạy mỗi khi có người truy cập Website (services/jobs.php).
// Muốn job chạy đều cả khi không có ai truy cập thì đặt lệnh trên vào Task Scheduler (Windows)
// hoặc cron (Linux) để chạy mỗi phút.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Chi chay bang dong lenh');
}

require __DIR__ . '/lib/bootstrap.php';

try {
    upgrade_database();
    run_jobs_if_due();          // dùng chung "cổng" với Website nên không bao giờ có hai nơi cùng chạy job một lúc
    echo gmdate('Y-m-d H:i:s') . " UTC - da kiem tra job nen\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Loi job nen: ' . $e->getMessage() . "\n");
    exit(1);
}
