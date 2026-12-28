<?php
// Kiểm thử đơn vị: thử từng hàm nhỏ, không cần MySQL và không cần bật máy chủ.   Chạy:  php tests/test_unit.php
// Dữ liệu thử chọn theo hai kỹ thuật:
//   phân vùng tương đương: mỗi nhóm dữ liệu đúng/sai lấy một giá trị đại diện
//   giá trị biên: thử ngay tại ranh giới và sát hai bên ranh giới (ví dụ IMEI 14, 15, 16 chữ số)
// Kiểm thử cả hệ thống qua API nằm ở tests/test_ac.php.

if (PHP_SAPI !== 'cli') exit('Chi chay bang dong lenh');
if (function_exists('sapi_windows_cp_set')) sapi_windows_cp_set(65001);     // để cửa sổ lệnh Windows hiện đúng tiếng Việt

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../routes/epic1_san_pham/us1_1_xem_san_pham.php';
require __DIR__ . '/../routes/epic2_tra_gop/us2_1_uoc_tinh.php';
require __DIR__ . '/../routes/epic5_xu_ly_don/us5_3_bao_hanh.php';
require __DIR__ . '/../routes/epic6_phan_quyen/us6_2_doanh_thu.php';

$passed = 0;
$failed = 0;

// So sánh kết quả thực tế với kết quả mong đợi (đúng cả kiểu dữ liệu)
function same($name, $actual, $expected) {
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo '  ĐẠT        ' . $name . "\n";
    } else {
        $failed++;
        echo '  KHÔNG ĐẠT  ' . $name . ' (mong đợi ' . json_encode($expected) . ', nhận ' . json_encode($actual) . ")\n";
    }
}
// Hàm phải báo lỗi AppError; trả về mã lỗi để so sánh, không báo lỗi thì trả về null
function error_of($work) {
    try {
        $work();
        return null;
    } catch (AppError $e) {
        return $e->status . ' ' . $e->errorCode;
    }
}

echo "\nKIỂM TRA DỮ LIỆU NHẬP (lib/helpers.php)\n";
same('is_phone: 10 chữ số bắt đầu bằng 0', is_phone('0912345678'), true);
same('is_phone: 9 chữ số (dưới biên)', is_phone('091234567'), false);
same('is_phone: 11 chữ số (trên biên)', is_phone('09123456789'), false);
same('is_phone: không bắt đầu bằng 0', is_phone('1912345678'), false);
same('is_phone: có chữ cái', is_phone('09123a5678'), false);
same('is_phone: có dấu xuống dòng ở cuối', is_phone("0912345678\n"), false);
same('is_imei: 14 chữ số (dưới biên)', is_imei('35678901234567'), false);
same('is_imei: đúng 15 chữ số', is_imei('356789012345678'), true);
same('is_imei: 16 chữ số (trên biên)', is_imei('3567890123456789'), false);
$order = ['items' => [['id' => 1], ['id' => 2]]];
same('valid_imeis: đơn 2 máy, đủ 2 IMEI', valid_imeis(['356789012345678', '356789012345679'], $order), true);
same('valid_imeis: đơn 2 máy, thiếu 1 IMEI', valid_imeis(['356789012345678'], $order), false);
same('valid_imeis: không gửi IMEI', valid_imeis(null, $order), false);
same('num: chuỗi số', num('24500000'), 24500000);
same('num: không phải số', num('abc'), null);
same('limit: dài đúng giới hạn 5 ký tự có dấu', limit('Đỗ Vũ', 5, 'Tên'), 'Đỗ Vũ');
same('limit: dài hơn giới hạn 1 ký tự', error_of(function () { limit('Đỗ Vũ!', 5, 'Tên'); }), '400 VALIDATION_ERROR');
same('cut: cắt chuỗi không làm vỡ chữ có dấu', cut('Đỗ Vũ Nam', 5), 'Đỗ Vũ');
same('vnd: định dạng tiền', vnd(25000000), '25.000.000đ');

echo "\nTHỜI GIAN THEO GIỜ VIỆT NAM (lib/helpers.php)\n";
same('vn_day: 16:59:59 UTC là 23:59:59 cùng ngày', vn_day('2026-12-28 16:59:59'), '2026-12-28');
same('vn_day: 17:00:00 UTC là 0 giờ ngày hôm sau', vn_day('2026-12-28 17:00:00'), '2026-12-29');
same('vn_midnight: 0 giờ ngày 29/12 là 17 giờ UTC ngày 28/12', vn_midnight('2026-12-29'), '2026-12-28 17:00:00');

echo "\nTÍNH TIỀN\n";
same('BR01 deposit_for: máy 20.000.000đ cọc 1.000.000đ', deposit_for(20000000), 1000000);
same('BR01 deposit_for: 8.900.000đ x 5% = 445.000đ, làm tròn 450.000đ', deposit_for(8900000), 450000);
same('BR01 deposit_for: 8.880.000đ x 5% = 444.000đ, làm tròn 440.000đ', deposit_for(8880000), 440000);
same('FR19 monthly_payment: vay 12.000.000đ, 12 tháng, 2%/tháng, phí 11.000đ', monthly_payment(12000000, 12, 2, 11000), 1251000);
same('FR19 monthly_payment: lãi suất 0%, không phí', monthly_payment(6000000, 6, 0, 0), 1000000);

echo "\nMÃ ĐƠN VÀ TRẠNG THÁI ĐƠN (services/)\n";
same('parse_code: MTM-1025', parse_code('MTM-1025'), 1025);
same('parse_code: viết thường, không gạch', parse_code('mtm1025'), 1025);
same('parse_code: không phải mã đơn', parse_code('abc'), 0);
same('parse_code: gửi mảng thay vì chuỗi', parse_code(['1025']), 0);
$known = true;
foreach (ORDER_NEXT as $from => $targets) {
    foreach (array_merge([$from], $targets) as $status) $known = $known && isset(ORDER_LABEL[$status]);
}
same('BR11: mọi trạng thái trong máy trạng thái đều có tên hiển thị', $known, true);
same('BR11: đơn hoàn tất, đã hủy, hoàn hàng là trạng thái kết thúc', [ORDER_NEXT['HOAN_TAT'], ORDER_NEXT['DA_HUY'], ORDER_NEXT['HOAN_HANG']], [[], [], []]);
$toReturn = array_keys(array_filter(ORDER_NEXT, function ($targets) { return in_array('HOAN_HANG', $targets, true); }));
same('BR08: chỉ đơn đang giao mới chuyển được sang hoàn hàng', $toReturn, ['DANG_GIAO']);
same('BR08: đơn đang giao không hủy được', in_array('DA_HUY', ORDER_NEXT['DANG_GIAO'], true), false);
$order = ['otp_code' => '123456', 'otp_expires_at' => gmdate('Y-m-d H:i:s', time() + 60)];
same('otp_matches: đúng mã, còn hạn', otp_matches($order, '123456'), true);
same('otp_matches: sai mã', otp_matches($order, '654321'), false);
same('otp_matches: đúng mã nhưng đã hết hạn', otp_matches(['otp_expires_at' => gmdate('Y-m-d H:i:s', time() - 1)] + $order, '123456'), false);
same('otp_matches: đơn chưa từng xin mã', otp_matches(['otp_code' => null, 'otp_expires_at' => null], ''), false);

echo "\nBẢO MẬT (services/security.php, lib/auth.php, services/login_security.php)\n";
$body = '{"bank_txn_id":"FT1","amount":1000000}';
$now = time();
same('verify_webhook: chữ ký đúng', verify_webhook($body, (string) $now, 'sha256=' . sign((string) $now, $body)), true);
same('verify_webhook: nội dung bị sửa', verify_webhook('{"amount":9}', (string) $now, 'sha256=' . sign((string) $now, $body)), false);
same('verify_webhook: thiếu chữ ký', verify_webhook($body, (string) $now, ''), false);
$old = (string) ($now - 299);
same('verify_webhook: gói tin cũ 299 giây còn nhận', verify_webhook($body, $old, sign($old, $body)), true);
$old = (string) ($now - 302);
same('verify_webhook: gói tin cũ 302 giây bị từ chối (chống phát lại)', verify_webhook($body, $old, sign($old, $body)), false);
$encrypted = aes_encrypt('001203004567');
same('aes: mã hóa rồi giải mã ra đúng số CCCD', aes_decrypt($encrypted), '001203004567');
same('aes: hai lần mã hóa cùng một số cho hai chuỗi khác nhau', $encrypted === aes_encrypt('001203004567'), false);
same('aes: dữ liệu hỏng thì trả về false', aes_decrypt('khong-phai-du-lieu-ma-hoa'), false);
same('mask_cccd: chỉ hiện 3 số cuối', mask_cccd($encrypted), '*********567');
$token = jwt_encode(['username' => 'sale1', 'role' => 'SALE', 'exp' => $now + 60]);
same('jwt: token hợp lệ', jwt_decode($token)['username'], 'sale1');
same('jwt: token hết hạn', jwt_decode(jwt_encode(['username' => 'sale1', 'exp' => $now - 1])), null);
list($header, , $signature) = explode('.', $token);
$forged = $header . '.' . base64url_encode(json_encode(['username' => 'sale1', 'role' => 'ADMIN', 'exp' => $now + 60])) . '.' . $signature;
same('jwt: tự sửa vai trò thành ADMIN bị phát hiện', jwt_decode($forged), null);
same('token_outdated: đổi mật khẩu thì token cũ hết hiệu lực', token_outdated(['pwc' => ''], '2026-12-28 10:00:00'), true);
same('normalize_recovery_code: bỏ gạch, khoảng trắng, đổi chữ hoa', normalize_recovery_code(' abcd-efg2 '), 'ABCDEFG2');

echo "\nLỌC SẢN PHẨM, BẢO HÀNH, BÁO CÁO (routes/)\n";
same('condition_match: Likenew khớp mọi mức Likenew', condition_match('Likenew 99%', 'Likenew'), true);
same('condition_match: Likenew không khớp máy mới', condition_match('Mới Fullbox', 'Likenew'), false);
same('condition_match: không chọn thì lấy tất cả', condition_match('Mới Fullbox', ''), true);
same('REPAIR_NEXT: phiếu đã xong thì không còn bước tiếp theo', REPAIR_NEXT['DA_XONG'] ?? null, null);
same('report_day: ngày 29/02 của năm nhuận', report_day('2028-02-29', 'Ngày'), '2028-02-29');
same('report_day: ngày 29/02 của năm thường', error_of(function () { report_day('2027-02-29', 'Ngày'); }), '400 VALIDATION_ERROR');
same('report_day: sai định dạng', error_of(function () { report_day('28/12/2026', 'Ngày'); }), '400 VALIDATION_ERROR');
same('next_day: qua năm mới', next_day('2026-12-31'), '2027-01-01');
same('period_of: gộp theo tháng', period_of('2026-12-28', 'month'), '2026-12');
same('period_of: thứ Hai thuộc chính tuần đó', period_of('2026-12-28', 'week'), '2026-12-28');
same('period_of: Chủ nhật vẫn thuộc tuần bắt đầu từ thứ Hai trước đó', period_of('2027-01-03', 'week'), '2026-12-28');

echo "\nKẾT QUẢ: $passed đạt, $failed không đạt\n";
exit($failed ? 1 : 0);
