<?php
// EPIC 6 - US6.2: Báo cáo doanh thu và hiệu quả bán hàng, chỉ Chủ cửa hàng xem (FR84, BR06, AC6.2.1) - v1.9.0
//
// Cách tính:
//   Doanh thu thực thu = các khoản thanh toán đã xác nhận (status = PAID), tính vào ngày TIỀN VỀ (paid_at), không phải ngày đặt đơn.
//   Đơn hủy, đơn hoàn hàng và số tiền đã hoàn đếm riêng, không trừ ngầm vào doanh thu.
//   Còn phải thu = tổng tiền - đã thu của các đơn đang xử lý (BR09).
// Ngày trong báo cáo theo giờ Việt Nam, còn CSDL lưu giờ UTC nên phải đổi trước khi so sánh (vn_midnight, vn_day).

// Kiểm tra ngày gửi lên đúng dạng 2026-12-28 và có thật (ví dụ 2026-02-31 là sai)
function report_day($text, $label) {
    $ok = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    if (!$ok) throw new AppError(400, 'VALIDATION_ERROR', "$label không hợp lệ");
    return $text;
}

function next_day($day) {
    return date('Y-m-d', strtotime($day . ' +1 day'));
}

// Một ngày thuộc cột nào của biểu đồ: chính ngày đó, thứ Hai đầu tuần, hoặc tháng (2026-12)
function period_of($day, $groupBy) {
    if ($groupBy === 'month') return substr($day, 0, 7);
    if ($groupBy === 'week') return date('Y-m-d', strtotime('monday this week', strtotime($day)));
    return $day;
}

// Tiền đã thu: đi qua từng khoản thanh toán, cộng dồn theo kỳ, theo kênh bán và theo phương thức
function collected_money($from, $to, $groupBy, $range) {
    $byPeriod = [];
    for ($day = $from; $day <= $to; $day = next_day($day)) {
        $byPeriod[period_of($day, $groupBy)] = 0;                       // ngày không có tiền về vẫn hiện trên biểu đồ với giá trị 0
    }
    $byChannel = ['ONLINE' => 0, 'QUAY' => 0];
    $byMethod = ['QR' => 0, 'CASH' => 0, 'CARD' => 0, 'INSTALLMENT' => 0, 'COD' => 0];
    $total = 0;

    // Khoản thu ghi trong lúc tạm quay lại bản cũ (README mục 10) không có paid_at thì lấy thời điểm tạo khoản
    $payments = db_all("SELECT p.method, COALESCE(p.received, p.amount) AS money, COALESCE(p.paid_at, p.created_at) AS paid_at, o.channel
                        FROM payment p JOIN customer_order o ON o.id = p.order_id
                        WHERE p.status = 'PAID' AND COALESCE(p.paid_at, p.created_at) >= ? AND COALESCE(p.paid_at, p.created_at) < ?", $range);
    foreach ($payments as $p) {
        $total += $p['money'];
        $byPeriod[period_of(vn_day($p['paid_at']), $groupBy)] += $p['money'];
        $byChannel[$p['channel']] += $p['money'];
        $byMethod[$p['method']] += $p['money'];
    }

    $periods = [];
    foreach ($byPeriod as $period => $money) $periods[] = ['period' => $period, 'amount' => $money];
    return ['collected' => $total, 'by_period' => $periods, 'by_channel' => $byChannel, 'by_method' => $byMethod];
}

// Số đơn và số tiền còn phải thu
function order_numbers($range) {
    // Đếm số đơn chuyển sang một trạng thái trong kỳ, dựa vào lịch sử trạng thái
    $count = function ($status) use ($range) {
        return db_value('SELECT COUNT(*) FROM order_status_history WHERE to_status = ? AND ts >= ? AND ts < ?', array_merge([$status], $range));
    };

    // Đơn chưa chuyển khoản lần nào thì không tính là "còn phải thu", vì quá 15 phút hệ thống sẽ tự hủy
    $remaining = 0;
    $open = db_all("SELECT id, total FROM customer_order WHERE created_at >= ? AND created_at < ?
                    AND status IN ('THANH_TOAN_LECH', 'DA_COC', 'DA_THANH_TOAN', 'DA_XAC_NHAN', 'DA_DONG_GOI', 'DANG_GIAO')", $range);
    foreach ($open as $order) $remaining += $order['total'] - paid_amount($order['id']);

    return [
        'orders' => db_value('SELECT COUNT(*) FROM customer_order WHERE created_at >= ? AND created_at < ?', $range),
        'completed' => $count('HOAN_TAT'), 'cancelled' => $count('DA_HUY'), 'returned' => $count('HOAN_HANG'),
        'remaining' => $remaining,
        'refunded' => (int) db_value("SELECT COALESCE(SUM(amount), 0) FROM refund WHERE status = 'DONE' AND done_at >= ? AND done_at < ?", $range),
    ];
}

// Máy bán chạy: đếm theo số máy trong các đơn hoàn tất ở kỳ này
function top_products($range) {
    $rows = db_all("SELECT i.product_name, COUNT(*) AS sold, SUM(i.unit_price) AS revenue
                    FROM order_item i JOIN order_status_history h ON h.order_id = i.order_id AND h.to_status = 'HOAN_TAT'
                    WHERE h.ts >= ? AND h.ts < ? GROUP BY i.product_name ORDER BY sold DESC, revenue DESC LIMIT 10", $range);
    foreach ($rows as $i => $row) $rows[$i]['revenue'] = (int) $row['revenue'];       // SUM() trả về chuỗi nên đổi về số nguyên
    return $rows;
}

// GET /admin/reports/revenue?from=2026-12-01&to=2026-12-31&group_by=day|week|month
route('GET', '/admin/reports/revenue', function ($req) {
    auth('ADMIN');
    $from = report_day(str($req['query'], 'from'), 'Ngày bắt đầu');
    $to = report_day(str($req['query'], 'to'), 'Ngày kết thúc');
    $groupBy = str($req['query'], 'group_by') ?: 'day';
    if (!in_array($groupBy, ['day', 'week', 'month'], true)) throw new AppError(400, 'VALIDATION_ERROR', 'Cách gộp phải là ngày, tuần hoặc tháng');
    if ($from > $to) throw new AppError(400, 'VALIDATION_ERROR', 'Ngày bắt đầu phải trước hoặc trùng ngày kết thúc');
    if (strtotime($to) - strtotime($from) > 366 * 86400) throw new AppError(400, 'VALIDATION_ERROR', 'Mỗi lần xem tối đa một năm');

    // Từ 0 giờ ngày bắt đầu đến trước 0 giờ của ngày liền sau ngày kết thúc
    $range = [vn_midnight($from), vn_midnight(next_day($to))];
    return ['from' => $from, 'to' => $to, 'group_by' => $groupBy]
        + collected_money($from, $to, $groupBy, $range)
        + order_numbers($range)
        + ['top_products' => top_products($range)];
});
