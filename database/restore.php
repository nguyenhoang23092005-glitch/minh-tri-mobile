<?php
// Phục hồi CSDL từ một tệp sao lưu (services/backup.php):
//     php database/restore.php backup/minhtri_mobile-2026-12-28-224500.sql
//     php database/restore.php backup/minhtri_mobile-2026-12-28-224500.sql ten_csdl_khac     (diễn tập, không đụng CSDL đang chạy)
// Dữ liệu hiện có trong CSDL đích sẽ được thay bằng dữ liệu trong tệp.
// Trên host không chạy được dòng lệnh: vào phpMyAdmin, chọn CSDL rồi Import chính tệp này.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Chi chay bang dong lenh');
}

require __DIR__ . '/../lib/bootstrap.php';

$file = $argv[1] ?? '';
$database = str_replace('`', '', $argv[2] ?? config('DB_NAME'));
if (!is_file($file)) {
    fwrite(STDERR, "Khong tim thay tep sao luu. Cach dung: php database/restore.php <tep .sql> [ten CSDL]\n");
    exit(1);
}

try {
    $start = microtime(true);
    $pdo = db_connect(false);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$database`");
    // Tệp sao lưu ghi mỗi câu lệnh kết thúc bằng dấu ; ở cuối dòng; dấu xuống dòng trong dữ liệu đã được đổi thành \n
    $count = 0;
    foreach (preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', file_get_contents($file))) as $statement) {
        if (trim($statement) === '') continue;
        $pdo->exec($statement);
        $count++;
    }
    printf("Da phuc hoi CSDL \"%s\": %d cau lenh, %.1f giay.\n", $database, $count, microtime(true) - $start);
} catch (Throwable $e) {
    fwrite(STDERR, 'Phuc hoi that bai: ' . $e->getMessage() . "\n");
    exit(1);
}
