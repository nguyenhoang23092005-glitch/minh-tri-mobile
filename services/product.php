<?php
// Dùng chung cho phần quản lý sản phẩm: cột "ngừng kinh doanh" (v1.3.0), ảnh tải lên và cam kết (v1.4.0).

// CSDL tạo từ bản cũ chưa có cột product.discontinued (v1.3.0), cột product.commitments và bảng product_image (v1.4.0).
// Chương trình tự thêm khi cần, người dùng không phải nạp lại CSDL. Bảng product_image được tạo sau cùng nên
// "đã có bảng này" nghĩa là CSDL đã đủ. Lệnh ALTER/CREATE tự kết thúc transaction đang mở, vì vậy hàm này chỉ được
// gọi ở đầu các API về sản phẩm, trước mọi transaction (giống staff_schema() trong lib/auth.php).
function product_schema() {
    static $ready = false;
    if ($ready) return;
    if (!db()->query("SHOW TABLES LIKE 'product_image'")->fetch()) {
        if (!db()->query("SHOW COLUMNS FROM product LIKE 'discontinued'")->fetch()) {
            db()->exec('ALTER TABLE product ADD COLUMN discontinued TINYINT(1) NOT NULL DEFAULT 0');
        }
        if (!db()->query("SHOW COLUMNS FROM product LIKE 'commitments'")->fetch()) {
            db()->exec('ALTER TABLE product ADD COLUMN commitments TEXT NULL');
        }
        db()->exec('CREATE TABLE IF NOT EXISTS product_image (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            file       VARCHAR(100) NOT NULL,
            sort       INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            KEY idx_product_image (product_id, sort, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }
    $ready = true;
}

// ---------------- Ảnh sản phẩm tải lên (v1.4.0) ----------------
// Ảnh nằm trong public/uploads/products/ nên trình duyệt mở trực tiếp được; CSDL chỉ lưu tên tệp.

const PRODUCT_IMAGE_MAX = 8;                       // số ảnh tải lên tối đa cho một sản phẩm
const PRODUCT_IMAGE_BYTES = 2 * 1024 * 1024;       // mỗi ảnh tối đa 2 MB (trang quản trị tự thu nhỏ ảnh lớn trước khi gửi)

function product_image_dir() {
    return __DIR__ . '/../public/uploads/products';
}

function product_image_url($file) {
    return site_path('/uploads/products/' . $file);
}

// Ảnh tải lên của một sản phẩm, ảnh chính đứng đầu: [{ id, url }]
function product_images($productId) {
    $rows = db_all('SELECT id, file FROM product_image WHERE product_id = ? ORDER BY sort, id', [$productId]);
    return array_map(function ($row) {
        return ['id' => $row['id'], 'url' => product_image_url($row['file'])];
    }, $rows);
}

// Tất cả hình khách xem được: ảnh tải lên trước, rồi tới link ảnh (nếu có)
function product_gallery($product) {
    $urls = array_column(product_images($product['id']), 'url');
    if ($product['image_url'] !== '') $urls[] = $product['image_url'];
    return $urls;
}

function delete_image_files($files) {
    foreach ($files as $file) {
        $path = product_image_dir() . '/' . basename($file);
        if (is_file($path)) @unlink($path);
    }
}

// ---------------- Cam kết hiển thị dưới hình sản phẩm (v1.4.0) ----------------
// Mỗi sản phẩm có thể ghi cam kết riêng (mỗi dòng một ý). Để trống thì dùng cam kết chung dưới đây.
function default_commitments() {
    return [
        'Hàng chính hãng, đúng tình trạng ghi trên Website (máy mới nguyên seal, máy Likenew ghi rõ % pin)',
        'Bảo hành ' . config('WARRANTY_MONTHS') . ' tháng tại Minh Trí Mobile, tính từ ngày nhận máy',
        'Bộ sản phẩm gồm: hộp, sách hướng dẫn, cây lấy sim, cáp sạc',
        'Hỗ trợ trả góp qua công ty tài chính hoặc thẻ tín dụng',
    ];
}

function commitment_lines($product) {
    $lines = array_values(array_filter(array_map('trim', explode("\n", (string) ($product['commitments'] ?? '')))));
    return $lines ?: default_commitments();
}

// Biến thể đã có dữ liệu bán hàng chưa: đơn hàng, giữ hàng, yêu cầu tìm nguồn hàng, hồ sơ trả góp.
// Đã có thì không được xóa hẳn (các bản ghi cũ còn trỏ tới mã SKU này), chỉ được ngừng kinh doanh.
function sku_in_use($sku) {
    foreach (['order_item', 'stock_reservation', 'sourcing_request', 'installment_application'] as $table) {
        if (db_value("SELECT 1 FROM $table WHERE sku = ? LIMIT 1", [$sku])) return true;
    }
    return false;
}

// Sản phẩm đang bị ẩn hoặc đã ngừng kinh doanh thì khách không đặt mua, không gửi yêu cầu tìm hàng
// hay hồ sơ trả góp mới trên Website được. Đơn và hồ sơ đã có vẫn được xử lý tiếp.
function assert_on_sale($sku) {
    $row = db_one('SELECT p.hidden, p.model FROM product_variant v JOIN product p ON p.id = v.product_id WHERE v.sku = ?', [$sku]);
    if (!$row) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy sản phẩm');
    if ($row['hidden']) throw new AppError(409, 'PRODUCT_UNAVAILABLE', $row['model'] . ' hiện không còn bán trên Website');
}
