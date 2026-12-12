<?php
// Bảo mật kênh tích hợp và dữ liệu nhạy cảm (NFR02)

// ---------- 1. Chữ ký Webhook: HMAC-SHA256 ----------
// Bên gửi (POS, ngân hàng) và Website cùng giữ một khóa bí mật.
// Chữ ký = HMAC(khóa, "<thời gian>.<nội dung gói tin>"). Ai không có khóa thì không tạo được chữ ký đúng.
function sign($timestamp, $rawBody) {
    return hash_hmac('sha256', $timestamp . '.' . $rawBody, config('WEBHOOK_SECRET'));
}

// $rawBody: nội dung gốc của gói tin; $timestamp, $signature: giá trị 2 header X-Timestamp và X-Signature
function verify_webhook($rawBody, $timestamp, $signature) {
    $signature = str_replace('sha256=', '', (string) $signature);
    if (!$timestamp || !$signature) return false;

    // Chống phát lại (replay): gói tin cũ hơn 5 phút bị từ chối
    if (abs(time() - (int) $timestamp) > 300) return false;

    // hash_equals so sánh hai chuỗi trong thời gian như nhau dù sai ở ký tự nào (không dò được chữ ký qua thời gian phản hồi)
    return hash_equals(sign($timestamp, $rawBody), $signature);
}

// ---------- 2. Mã hóa số CCCD: AES-256 ----------
function aes_key() {
    return hash('sha256', config('AES_KEY'), true);          // tạo khóa đúng 32 byte
}

function aes_encrypt($text) {
    $iv = random_bytes(16);                                  // mỗi lần mã hóa dùng một IV ngẫu nhiên
    $data = openssl_encrypt((string) $text, 'aes-256-cbc', aes_key(), OPENSSL_RAW_DATA, $iv);
    return bin2hex($iv) . ':' . bin2hex($data);
}

// Trả về false nếu không giải mã được (dữ liệu hỏng, hoặc được mã hóa bằng một AES_KEY khác)
function aes_decrypt($encrypted) {
    $parts = explode(':', (string) $encrypted);
    if (count($parts) !== 2 || !ctype_xdigit($parts[0]) || !ctype_xdigit($parts[1])) return false;
    return openssl_decrypt(hex2bin($parts[1]), 'aes-256-cbc', aes_key(), OPENSSL_RAW_DATA, hex2bin($parts[0]));
}

// Chỉ hiện 3 số cuối khi hiển thị cho nhân viên.
// Hồ sơ được mã hóa bằng khóa khác (ví dụ chép CSDL từ máy lên host có AES_KEY mới) thì báo thay vì làm lỗi cả trang.
function mask_cccd($encrypted) {
    $plain = aes_decrypt($encrypted);
    if ($plain === false || strlen($plain) < 4) return '(không đọc được: mã hóa bằng khóa khác)';
    return str_repeat('*', strlen($plain) - 3) . substr($plain, -3);
}
