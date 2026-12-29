<?php
// Kết nối MySQL / MariaDB bằng PDO và các hàm chạy câu lệnh SQL.
// Lần chạy đầu tiên (chưa có CSDL hoặc CSDL còn trống) chương trình tự tạo CSDL, tạo bảng và nạp dữ liệu mẫu.

// Mở một kết nối. $withDatabase = false: chỉ nối tới máy chủ MySQL (dùng khi CSDL chưa được tạo)
function db_connect($withDatabase) {
    $dsn = 'mysql:host=' . config('DB_HOST') . ';port=' . config('DB_PORT') . ';charset=utf8mb4';
    if ($withDatabase) $dsn .= ';dbname=' . config('DB_NAME');

    return new PDO($dsn, config('DB_USER'), config('DB_PASS'), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,     // câu SQL lỗi thì ném ngoại lệ
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,           // mỗi dòng là một mảng ['tên cột' => giá trị]
        PDO::ATTR_EMULATE_PREPARES   => false,                      // dùng prepared statement thật của MySQL: cột số trả về kiểu số
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ]);
}

// Kết nối dùng chung cho cả một lần xử lý yêu cầu
function db() {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    try {
        try {
            $pdo = db_connect(true);
            // Có CSDL nhưng chưa có bảng (ví dụ vừa tạo CSDL rỗng trong phpMyAdmin) -> tạo bảng và nạp dữ liệu mẫu
            if (!$pdo->query("SHOW TABLES LIKE 'job_state'")->fetch()) $pdo = db_install(false);
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), '[1049]') === false) throw $e;     // lỗi 1049 = chưa có CSDL
            $pdo = db_install(false);
        }
    } catch (PDOException $e) {
        error_log('Minh Tri Mobile - loi ket noi MySQL: ' . $e->getMessage());
        throw new AppError(503, 'DB_UNAVAILABLE',
            'Không kết nối được MySQL. Hãy kiểm tra MySQL đã bật chưa và thông tin kết nối trong file config.php');
    }

    // Chế độ kiểm tra dữ liệu chặt: sai kiểu, quá dài thì báo lỗi thay vì âm thầm cắt bớt
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    // READ COMMITTED: mỗi câu SELECT thấy dữ liệu đã commit mới nhất.
    // Cần cho việc giữ hàng: sau khi chờ khóa xong phải đọc được bản ghi giữ hàng mà yêu cầu trước vừa ghi (services/stock.php)
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    return $pdo;
}

// Tạo CSDL (nếu chưa có), tạo bảng và nạp dữ liệu mẫu từ database/minhtri_mobile.sql
// $dropFirst = true: xóa CSDL cũ trước (dùng cho database/reset.php)
function db_install($dropFirst) {
    $pdo = db_connect(false);
    $name = '`' . str_replace('`', '', config('DB_NAME')) . '`';

    $pdo->query("SELECT GET_LOCK('minhtri_mobile_install', 30)")->fetch();     // không cho 2 yêu cầu cùng cài đặt một lúc
    if ($dropFirst) $pdo->exec("DROP DATABASE IF EXISTS $name");
    $pdo->exec("CREATE DATABASE IF NOT EXISTS $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE $name");

    // Bảng job_state được tạo sau cùng trong file .sql: chưa có bảng này nghĩa là chưa cài đặt (hoặc cài dở dang)
    if (!$pdo->query("SHOW TABLES LIKE 'job_state'")->fetch()) {
        $sql = file_get_contents(__DIR__ . '/../database/minhtri_mobile.sql');
        $sql = preg_replace('/^--.*$/m', '', $sql);                            // bỏ các dòng chú thích
        foreach (preg_split('/;\s*$/m', $sql) as $statement) {                 // mỗi câu lệnh kết thúc bằng dấu ; ở cuối dòng
            if (trim($statement) !== '') $pdo->exec($statement);
        }
    }
    $pdo->query("SELECT RELEASE_LOCK('minhtri_mobile_install')")->fetch();
    return $pdo;
}

// Thêm một cột nếu bảng chưa có cột đó
function add_column($table, $column, $definition) {
    if (!db()->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch()) {
        db()->exec("ALTER TABLE $table ADD COLUMN $column $definition");
    }
}

// CSDL tạo từ bản trước v1.9.0 được tự nâng cấp: thêm cột, thêm bảng, dữ liệu cũ giữ nguyên, không phải nạp lại file .sql.
// Bảng repair_ticket được tạo sau cùng nên "đã có bảng này" nghĩa là CSDL đã đủ.
// ALTER/CREATE tự kết thúc transaction đang mở, vì vậy hàm này được gọi ở đầu mỗi yêu cầu, trước mọi transaction.
function upgrade_database() {
    $upgraded = function () {
        return db()->query("SHOW TABLES LIKE 'repair_ticket'")->fetch() !== false;
    };
    if ($upgraded()) return;

    db()->query("SELECT GET_LOCK('minhtri_mobile_upgrade', 30)")->fetch();      // hai người mở web cùng lúc thì chỉ một yêu cầu nâng cấp
    if (!$upgraded()) {
        // Kênh bán: đơn cũ nhận ra "bán tại quầy" qua ghi chú ở dòng lịch sử đầu tiên
        add_column('customer_order', 'channel', "VARCHAR(10) NOT NULL DEFAULT 'ONLINE'");
        db()->exec("UPDATE customer_order o JOIN order_status_history h ON h.order_id = o.id AND h.from_status IS NULL
                    SET o.channel = 'QUAY' WHERE h.note = 'Bán trực tiếp tại quầy'");

        // Giá nhập lúc xuất kho: máy đã bán trước đây lấy giá nhập hiện tại (không còn nguồn nào khác)
        add_column('order_item', 'cost_price', 'INT NULL');
        db()->exec("UPDATE order_item i JOIN customer_order o ON o.id = i.order_id JOIN product_variant v ON v.sku = i.sku
                    SET i.cost_price = v.cost_price WHERE o.status IN ('DANG_GIAO', 'HOAN_TAT')");

        // Tra cứu bảo hành và kiểm tra IMEI trùng đều tìm theo cột này
        if (!db()->query("SHOW INDEX FROM order_item WHERE Key_name = 'idx_item_imei'")->fetch()) {
            db()->exec('ALTER TABLE order_item ADD INDEX idx_item_imei (imei)');
        }

        // Thời điểm tiền về: khoản cũ lấy thời điểm tạo khoản thanh toán (mã QR chỉ sống 15 phút nên gần như bằng nhau)
        add_column('payment', 'paid_at', 'DATETIME NULL');
        db()->exec("UPDATE payment SET paid_at = created_at WHERE status = 'PAID'");
        // Bản cũ có lỗi duyệt được hồ sơ trả góp của đơn đã hủy: khoản giải ngân đó không phải tiền đã thu
        db()->exec("UPDATE payment p JOIN customer_order o ON o.id = p.order_id SET p.status = 'EXPIRED'
                    WHERE p.method = 'INSTALLMENT' AND p.status = 'PAID' AND o.status = 'DA_HUY'");

        add_column('job_state', 'backup_day', 'DATE NULL');
        db()->exec("CREATE TABLE IF NOT EXISTS app_log (
            id      INT AUTO_INCREMENT PRIMARY KEY,
            level   VARCHAR(10) NOT NULL,
            message TEXT        NOT NULL,
            ts      DATETIME    NOT NULL,
            KEY idx_app_log_ts (ts)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        db()->exec("CREATE TABLE IF NOT EXISTS repair_ticket (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            order_item_id INT          NOT NULL,
            issue         VARCHAR(500) NOT NULL,
            in_warranty   TINYINT(1)   NOT NULL,
            status        VARCHAR(20)  NOT NULL,
            note          VARCHAR(500) NOT NULL DEFAULT '',
            created_by    VARCHAR(50)  NOT NULL,
            created_at    DATETIME     NOT NULL,
            updated_at    DATETIME     NOT NULL,
            FOREIGN KEY (order_item_id) REFERENCES order_item(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        app_log('INFO', 'Đã nâng cấp CSDL lên phiên bản 1.9.0');
    }
    db()->query("SELECT RELEASE_LOCK('minhtri_mobile_upgrade')")->fetch();
}

// ---------------- Chạy câu lệnh SQL ----------------
// Mọi giá trị đều truyền qua tham số "?" (prepared statement) nên không bị chèn mã SQL (SQL injection).

function db_query($sql, $params) {
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

// Lấy nhiều dòng
function db_all($sql, $params = []) {
    return db_query($sql, $params)->fetchAll();
}

// Lấy một dòng (không có thì trả về null)
function db_one($sql, $params = []) {
    $row = db_query($sql, $params)->fetch();
    return $row === false ? null : $row;
}

// Lấy một giá trị, ví dụ SELECT COUNT(*)
function db_value($sql, $params = []) {
    $row = db_one($sql, $params);
    return $row === null ? null : reset($row);
}

// Chạy INSERT / UPDATE / DELETE, trả về số dòng bị thay đổi
function db_run($sql, $params = []) {
    return db_query($sql, $params)->rowCount();
}

// Chạy INSERT và trả về id (AUTO_INCREMENT) của dòng vừa thêm
function db_insert($sql, $params = []) {
    db_query($sql, $params);
    return (int) db()->lastInsertId();
}

// Chạy một nhóm lệnh trong transaction: thành công thì ghi tất cả (commit), có lỗi thì hủy tất cả (rollback).
// Nếu đang ở trong một transaction lớn hơn thì chạy tiếp trong transaction đó.
function db_transaction($work) {
    $pdo = db();
    if ($pdo->inTransaction()) return $work();

    $pdo->beginTransaction();
    try {
        $result = $work();
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
