<?php
// Bình thường file này KHÔNG bao giờ được chạy: file .htaccess cùng thư mục đã chuyển mọi yêu cầu vào thư mục public/.
// Nếu trình duyệt hiện trang dưới đây thì Apache đang bỏ qua file .htaccess, và trang này hướng dẫn cách bật lại.
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Minh Trí Mobile - cần bật mod_rewrite</title>
  <style>
    body { font-family: system-ui, "Segoe UI", Arial, sans-serif; color: #14213d; background: #f3f5fa; margin: 0; padding: 24px; line-height: 1.6; }
    main { max-width: 760px; margin: 0 auto; background: #fff; border: 1px solid #d3d9e6; border-radius: 10px; padding: 24px 28px; }
    h1 { font-size: 22px; margin: 0 0 12px; }
    code { background: #e9ecf2; padding: 2px 6px; border-radius: 4px; }
    li { margin-bottom: 8px; }
  </style>
</head>
<body>
  <main>
    <h1>Apache chưa áp dụng file .htaccess của Website</h1>
    <p>Website Minh Trí Mobile cần Apache bật <b>mod_rewrite</b> và cho phép dùng file <code>.htaccess</code>. Cách bật trên XAMPP:</p>
    <ol>
      <li>Mở file <code>C:\xampp\apache\conf\httpd.conf</code>.</li>
      <li>Tìm dòng <code>#LoadModule rewrite_module modules/mod_rewrite.so</code> và xóa dấu <code>#</code> ở đầu dòng (nếu có).</li>
      <li>Trong khối <code>&lt;Directory "C:/xampp/htdocs"&gt;</code>, sửa <code>AllowOverride None</code> thành <code>AllowOverride All</code>.</li>
      <li>Lưu file, bấm Stop rồi Start lại Apache trong XAMPP Control Panel, sau đó tải lại trang này.</li>
    </ol>
    <p>Cách khác không cần Apache: mở cửa sổ lệnh tại thư mục dự án, chạy
      <code>php -S localhost:8000 -t public server.php</code> rồi mở <code>http://localhost:8000</code>.</p>
  </main>
</body>
</html>
