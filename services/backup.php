<?php
// Sao lưu CSDL ra tệp .sql (NFR06, v1.9.0). Bình thường mỗi ngày tự chạy một lần (daily_backup trong services/jobs.php),
// Chủ cửa hàng có thể sao lưu ngay và tải tệp về máy ở trang Tổng quan.
//
// Tệp nằm ở thư mục backup/ cạnh thư mục public/ nên không mở được từ trình duyệt. Host hỏng thì tệp trên host cũng mất,
// vì vậy nên tải về máy mỗi tuần. Cách phục hồi: php database/restore.php <tệp>, hoặc Import trong phpMyAdmin (xem README).

const BACKUP_KEEP = 7;             // giữ 7 bản gần nhất, bản cũ hơn tự xóa

function backup_dir() {
    return getenv('BACKUP_DIR') ?: dirname(__DIR__) . '/backup';
}

// Danh sách bản sao lưu đang có, mới nhất trước: [{ name, size, created_at }]
function backup_files() {
    $files = [];
    foreach (glob(backup_dir() . '/*.sql') ?: [] as $path) {
        $files[] = ['name' => basename($path), 'size' => filesize($path), 'created_at' => gmdate('Y-m-d H:i:s', filemtime($path))];
    }
    usort($files, function ($a, $b) { return strcmp($b['name'], $a['name']); });      // tên tệp có ngày giờ nên xếp theo tên là theo thời gian
    return $files;
}

// Ghi toàn bộ CSDL ra một tệp. Trả về tên tệp.
function backup_database() {
    $dir = backup_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new AppError(500, 'BACKUP_FAILED', 'Không tạo được thư mục backup trên máy chủ. Kiểm tra quyền ghi của thư mục dự án');
    }

    // CSDL của cửa hàng chỉ vài MB nên ghép thành một chuỗi rồi ghi một lần
    $sql = '-- Sao lưu CSDL ' . config('DB_NAME') . ', Minh Trí Mobile ' . APP_VERSION . ', ' . now() . " (giờ UTC)\n"
         . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n";

    // Đọc mọi bảng ở cùng một thời điểm, để không có khoản thanh toán mà đơn của nó chưa kịp có mặt trong tệp
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    db()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    foreach (db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $create = db()->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
        $sql .= "\nDROP TABLE IF EXISTS `$table`;\n{$create[1]};\n";
        foreach (db_all("SELECT * FROM `$table`") as $row) {
            $values = [];
            foreach ($row as $value) $values[] = $value === null ? 'NULL' : db()->quote($value);      // quote() thêm dấu nháy, xử lý ký tự đặc biệt
            $sql .= "INSERT INTO `$table` VALUES (" . implode(', ', $values) . ");\n";
        }
    }
    db()->exec('COMMIT');
    $sql .= "\nSET FOREIGN_KEY_CHECKS = 1;\n";

    // Giờ Việt Nam trong tên tệp, ví dụ minhtri_mobile-2026-12-28-224500.sql
    $name = config('DB_NAME') . '-' . gmdate('Y-m-d-His', time() + 7 * 3600) . '.sql';
    if (@file_put_contents("$dir/$name", $sql) !== strlen($sql)) {
        @unlink("$dir/$name");                                   // hết dung lượng giữa chừng: bỏ tệp dở dang, tránh tưởng là bản sao lưu dùng được
        throw new AppError(500, 'BACKUP_FAILED', 'Không ghi được tệp vào thư mục backup. Kiểm tra quyền ghi và dung lượng trống');
    }
    foreach (array_slice(backup_files(), BACKUP_KEEP) as $old) unlink("$dir/{$old['name']}");
    return $name;
}
