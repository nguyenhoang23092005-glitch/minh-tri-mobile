<?php
// Các công việc chạy nền theo chu kỳ (thay cho hàng đợi Redis trong bản thiết kế, vì quy mô đồ án nhỏ).
//
// PHP không có tiến trình chạy thường trực: mỗi yêu cầu là một lần chạy riêng rồi kết thúc.
// Vì vậy job được chạy theo kiểu "nhờ": đầu mỗi yêu cầu API, hệ thống xem đã đến chu kỳ chưa, nếu đến thì chạy job
// rồi mới xử lý yêu cầu. Muốn job chạy cả khi không có ai truy cập thì đặt lịch chạy file cron.php (xem README).

// 1. BR05: quá hạn giữ hàng mà khách chưa chuyển khoản -> hủy mã QR, hủy đơn, trả máy về tồn khả dụng
function expire_holds() {
    db_run("UPDATE payment SET status = 'EXPIRED' WHERE status = 'PENDING' AND expires_at < ?", [now()]);
    $rows = db_all("SELECT DISTINCT order_id FROM stock_reservation
                    WHERE status = 'HOLD' AND expires_at IS NOT NULL AND expires_at < ?", [now()]);
    foreach ($rows as $row) {
        db_transaction(function () use ($row) {
            get_order($row['order_id'], true);          // khóa đơn rồi kiểm tra lại, vì tiền có thể vừa về trong lúc chờ khóa
            $expired = db_one("SELECT id FROM stock_reservation
                               WHERE order_id = ? AND status = 'HOLD' AND expires_at < ? LIMIT 1", [$row['order_id'], now()]);
            if ($expired) cancel_order($row['order_id'], 'Hệ thống', 'Quá hạn thanh toán, tự động hủy');
        });
    }
}

// 2. BR06, FR68: quá 5 phút Sale chưa gọi xác nhận -> nhắc lần 2, gắn thẻ Trưởng nhóm Sale và Chủ cửa hàng
function escalate_late_orders() {
    $deadline = add_minutes(-config('SALE_SLA_MINUTES'));
    $rows = db_all("SELECT id FROM customer_order
                    WHERE status IN ('DA_COC', 'DA_THANH_TOAN') AND called_at IS NULL
                      AND escalated = 0 AND notified_at < ?", [$deadline]);
    foreach ($rows as $row) {
        // Đánh dấu trước, gửi sau: chỉ lần chạy đánh dấu được mới gửi tin nên không bao giờ nhắc trùng
        $marked = db_run('UPDATE customer_order SET escalated = 1 WHERE id = ? AND escalated = 0', [$row['id']]);
        if ($marked === 1) {
            notify('TELEGRAM', 'Nhóm Sale', 'NHẮC LẦN 2: đơn ' . order_code($row['id']) . ' đã quá ' .
                config('SALE_SLA_MINUTES') . ' phút chưa gọi xác nhận. @TruongNhomSale @ChuCuaHang');
        }
    }
}

// 3. BR02: yêu cầu tìm nguồn hàng quá 30 phút chưa có kết quả -> xin lỗi và tặng voucher
function expire_sourcing_requests() {
    $rows = db_all("SELECT id FROM sourcing_request WHERE status = 'OPEN' AND sla_deadline < ?", [now()]);
    foreach ($rows as $row) {
        db_transaction(function () use ($row) {
            $request = db_one("SELECT * FROM sourcing_request WHERE id = ? AND status = 'OPEN' FOR UPDATE", [$row['id']]);
            if ($request) close_without_stock($request, 'EXPIRED', 'Hệ thống');
        });
    }
}

// 4. NFR06: mỗi ngày một bản sao lưu CSDL (v1.9.0)
function daily_backup() {
    $today = vn_day(now());
    // Đánh dấu trước, sao lưu sau (giống việc nhắc SLA ở trên): mỗi ngày chỉ một yêu cầu đánh dấu được và làm việc này.
    // Nếu sao lưu lỗi thì ngày đó chỉ báo một lần, không thử lại liên tục mỗi 10 giây.
    $myTurn = db_run('UPDATE job_state SET backup_day = ? WHERE id = 1 AND (backup_day IS NULL OR backup_day < ?)', [$today, $today]);
    if ($myTurn !== 1) return;
    try {
        $file = backup_database();
        app_log('INFO', "Đã sao lưu CSDL tự động: $file");
    } catch (Throwable $e) {
        app_log('ERROR', 'Sao lưu CSDL tự động thất bại: ' . $e->getMessage());
        notify('TELEGRAM', 'Chủ cửa hàng', 'CẢNH BÁO: sao lưu CSDL hôm nay thất bại. Mở trang Tổng quan để xem lỗi và sao lưu lại');
    }
}

function run_jobs() {
    expire_holds();
    escalate_late_orders();
    expire_sourcing_requests();
    daily_backup();
}

// Gọi ở đầu mỗi yêu cầu API. Bảng job_state lưu thời điểm chạy job gần nhất.
// Câu UPDATE có điều kiện đóng vai trò "cổng": trong mỗi chu kỳ chỉ một yêu cầu cập nhật được dòng này
// và chính yêu cầu đó chạy job, các yêu cầu khác đi tiếp ngay.
function run_jobs_if_due() {
    try {
        $before = gmdate('Y-m-d H:i:s', time() - (int) round(config('JOB_INTERVAL_SECONDS')));
        $myTurn = db_run('UPDATE job_state SET last_run = ? WHERE id = 1 AND last_run <= ?', [now(), $before]);
        if ($myTurn === 1) run_jobs();
    } catch (Throwable $e) {
        if ($e instanceof AppError && $e->errorCode === 'DB_UNAVAILABLE') throw $e;     // chưa kết nối được MySQL: báo cho người dùng
        app_log('ERROR', 'Lỗi tác vụ nền: ' . $e->getMessage());                        // lỗi khác của job không được làm hỏng yêu cầu đang xử lý
    }
}
