<?php
// Chạy Website bằng máy chủ có sẵn của PHP (không cần Apache), dùng khi lập trình và kiểm thử:
//     php -S localhost:8000 -t public server.php
// File này làm việc của .htaccess: đường dẫn /api/v1/... giao cho public/api/index.php,
// các file còn lại (HTML, CSS, JS, phông chữ) để PHP tự trả về từ thư mục public.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (strpos($path, '/api/v1/') === 0) {
    require __DIR__ . '/public/api/index.php';
    return true;
}
return false;
