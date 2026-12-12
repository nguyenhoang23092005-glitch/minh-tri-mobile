<?php
// Máy trạng thái của đơn hàng - BR11 (sơ đồ State Machine vòng đời Đơn hàng ở Bước 3)

const ORDER_LABEL = [
    'MOI_TAO'         => 'Mới tạo',
    'CHO_THANH_TOAN'  => 'Chờ thanh toán',
    'THANH_TOAN_LECH' => 'Thanh toán lệch',
    'DA_COC'          => 'Đã cọc',
    'DA_THANH_TOAN'   => 'Đã thanh toán',
    'DA_XAC_NHAN'     => 'Sale đã gọi xác nhận',
    'DA_DONG_GOI'     => 'Đã đóng gói',
    'DANG_GIAO'       => 'Đang giao',
    'HOAN_TAT'        => 'Hoàn tất',
    'DA_HUY'          => 'Đã hủy',
    'HOAN_HANG'       => 'Hoàn hàng',
];

// Từ mỗi trạng thái chỉ được chuyển sang các trạng thái liệt kê bên phải
const ORDER_NEXT = [
    'MOI_TAO'         => ['CHO_THANH_TOAN', 'DA_HUY'],
    'CHO_THANH_TOAN'  => ['DA_COC', 'DA_THANH_TOAN', 'THANH_TOAN_LECH', 'DA_HUY'],
    'THANH_TOAN_LECH' => ['DA_COC', 'DA_THANH_TOAN', 'DA_HUY'],
    'DA_COC'          => ['DA_XAC_NHAN', 'DA_HUY'],
    'DA_THANH_TOAN'   => ['DA_XAC_NHAN', 'DA_HUY'],
    'DA_XAC_NHAN'     => ['DA_DONG_GOI', 'HOAN_TAT', 'DA_HUY'],     // DA_DONG_GOI: đơn giao tận nơi, HOAN_TAT: nhận tại quầy
    'DA_DONG_GOI'     => ['DANG_GIAO'],
    'DANG_GIAO'       => ['HOAN_TAT', 'HOAN_HANG'],
    'HOAN_TAT'        => [],
    'DA_HUY'          => [],
    'HOAN_HANG'       => [],
];

// Đổi trạng thái đơn. Chuyển trạng thái không hợp lệ bị từ chối với mã 409.
// Mỗi lần đổi đều ghi vào order_status_history (để khách tra cứu) và audit_log.
function change_status($orderId, $to, $actor, $note = '') {
    $order = db_one('SELECT status FROM customer_order WHERE id = ?', [$orderId]);
    if (!$order) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy đơn hàng');
    if (!in_array($to, ORDER_NEXT[$order['status']], true)) {
        throw new AppError(409, 'INVALID_STATE',
            'Không thể chuyển đơn từ "' . ORDER_LABEL[$order['status']] . '" sang "' . ORDER_LABEL[$to] . '"');
    }
    db_run('UPDATE customer_order SET status = ? WHERE id = ?', [$to, $orderId]);
    add_history($orderId, $order['status'], $to, $actor, $note);
}

function add_history($orderId, $from, $to, $actor, $note = '') {
    db_run('INSERT INTO order_status_history (order_id, from_status, to_status, actor, note, ts)
            VALUES (?, ?, ?, ?, ?, ?)', [$orderId, $from, $to, $actor, cut($note, 500), now()]);
    audit($actor, 'ORDER_STATUS', 'MTM-' . $orderId, ($from ?: '-') . ' -> ' . $to . ($note ? ' (' . $note . ')' : ''));
}
