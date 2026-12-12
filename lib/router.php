<?php
// Bộ định tuyến nhỏ: ghép "phương thức + đường dẫn" của yêu cầu với hàm xử lý tương ứng

$ROUTES = [];

// Khai báo một API. Ví dụ:
//   route('GET', '/products/:id', function ($req) { ... return $data; });
// Hàm xử lý nhận $req gồm:
//   $req['params']  phần thay đổi trên đường dẫn (:id, :sku)
//   $req['query']   tham số sau dấu ?
//   $req['body']    dữ liệu JSON gửi lên (đã đổi thành mảng)
//   $req['raw']     nội dung gốc của gói tin (dùng để kiểm tra chữ ký Webhook)
// Giá trị hàm trả về được đổi thành JSON gửi cho trình duyệt.
function route($method, $path, $handler) {
    global $ROUTES;
    // '/orders/:id/claim'  ->  biểu thức chính quy  #^/orders/(?P<id>[^/]+)/claim$#
    $pattern = '#^' . preg_replace('#:(\w+)#', '(?P<$1>[^/]+)', $path) . '$#D';
    $ROUTES[] = [$method, $pattern, $handler];
}

// Tìm API khớp với yêu cầu và chạy hàm xử lý
function dispatch($method, $path, $req) {
    global $ROUTES;
    foreach ($ROUTES as $route) {
        list($routeMethod, $pattern, $handler) = $route;
        if ($routeMethod === $method && preg_match($pattern, $path, $match)) {
            foreach ($match as $name => $value) {
                if (is_string($name)) $req['params'][$name] = rawurldecode($value);
            }
            return $handler($req);
        }
    }
    throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy API');
}
