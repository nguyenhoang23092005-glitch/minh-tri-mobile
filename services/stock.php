<?php
// Tồn kho khả dụng (ATP) và giữ hàng - BR05, FR07, FR08

// ATP = tồn vật lý - số máy đang được giữ (tạm giữ chờ thanh toán + đã cọc)
function stock_atp($sku) {
    $stock = db_value('SELECT stock FROM product_variant WHERE sku = ?', [$sku]);
    if ($stock === null) return 0;
    $held = (int) db_value("SELECT COALESCE(SUM(qty), 0) FROM stock_reservation
                            WHERE sku = ? AND status IN ('HOLD', 'DEPOSITED')", [$sku]);
    return $stock - $held;
}

// Khóa dòng của các biến thể trong transaction hiện tại (SELECT ... FOR UPDATE).
// Yêu cầu khác muốn giữ cùng mẫu máy phải chờ đến khi transaction này kết thúc.
// Luôn khóa theo thứ tự mã SKU để hai yêu cầu không chờ chéo nhau (deadlock).
function stock_lock($skus) {
    $skus = array_unique($skus);
    sort($skus);
    foreach ($skus as $sku) {
        db_one('SELECT sku FROM product_variant WHERE sku = ? FOR UPDATE', [$sku]);
    }
}

// Giữ hàng cho một đơn. $items: [['sku' => ..., 'qty' => ...]], $minutes: thời gian giữ (null = giữ đến khi hủy/bán)
// Trong một transaction: khóa biến thể -> kiểm tra ATP -> ghi bản ghi giữ hàng.
// Nhờ có khóa, khi còn 1 máy mà 2 khách cùng đặt thì yêu cầu thứ hai phải chờ yêu cầu thứ nhất ghi xong,
// lúc đó ATP đã về 0 nên chỉ 1 người giữ được (NFR04 - không bán âm).
function stock_reserve($orderId, $items, $minutes) {
    db_transaction(function () use ($orderId, $items, $minutes) {
        stock_lock(array_column($items, 'sku'));
        foreach ($items as $item) {
            if (stock_atp($item['sku']) < $item['qty']) {
                throw new AppError(409, 'STOCK_UNAVAILABLE', 'Sản phẩm vừa hết hàng, vui lòng chọn "Yêu cầu tìm nguồn hàng nhanh"');
            }
            db_run("INSERT INTO stock_reservation (sku, order_id, qty, status, expires_at) VALUES (?, ?, ?, 'HOLD', ?)",
                [$item['sku'], $orderId, $item['qty'], $minutes ? add_minutes($minutes) : null]);
        }
    });
}

function stock_has_reservation($orderId) {
    return db_one("SELECT id FROM stock_reservation WHERE order_id = ? AND status IN ('HOLD', 'DEPOSITED') LIMIT 1", [$orderId]) !== null;
}

// Đã nhận tiền cọc -> giữ chính thức, không còn hạn 15 phút
function stock_confirm($orderId) {
    db_run("UPDATE stock_reservation SET status = 'DEPOSITED', expires_at = NULL
            WHERE order_id = ? AND status = 'HOLD'", [$orderId]);
}

// Hủy đơn / hết hạn thanh toán -> trả máy về tồn khả dụng
function stock_release($orderId) {
    db_run("UPDATE stock_reservation SET status = 'RELEASED'
            WHERE order_id = ? AND status IN ('HOLD', 'DEPOSITED')", [$orderId]);
}

// Xuất bán: trừ tồn vật lý và kết thúc bản ghi giữ hàng
function stock_sell($orderId) {
    $rows = db_all("SELECT * FROM stock_reservation WHERE order_id = ? AND status IN ('HOLD', 'DEPOSITED') ORDER BY sku", [$orderId]);
    foreach ($rows as $row) {
        // Chỉ trừ khi tồn vật lý còn đủ (phòng trường hợp POS vừa báo tồn thấp hơn số máy đang giữ)
        $changed = db_run('UPDATE product_variant SET stock = stock - ? WHERE sku = ? AND stock >= ?',
            [$row['qty'], $row['sku'], $row['qty']]);
        if ($changed === 0) {
            throw new AppError(409, 'STOCK_UNAVAILABLE', "Tồn kho của {$row['sku']} trên POS không đủ để xuất bán, cần kiểm tra lại tồn kho");
        }
        db_run("UPDATE stock_reservation SET status = 'SOLD' WHERE id = ?", [$row['id']]);
    }
    // Chốt giá nhập vào từng máy lúc xuất kho (v1.9.0). Sau này Chủ cửa hàng sửa giá nhập cho lô hàng mới
    // thì lợi nhuận của các đơn đã bán không bị tính lại theo giá mới.
    db_run('UPDATE order_item i JOIN product_variant v ON v.sku = i.sku SET i.cost_price = v.cost_price WHERE i.order_id = ?', [$orderId]);
}

// Hoàn hàng: máy đã xuất quay về kho -> cộng lại tồn vật lý
function stock_return($orderId) {
    $rows = db_all("SELECT * FROM stock_reservation WHERE order_id = ? AND status = 'SOLD' ORDER BY sku", [$orderId]);
    foreach ($rows as $row) {
        db_run('UPDATE product_variant SET stock = stock + ? WHERE sku = ?', [$row['qty'], $row['sku']]);
        db_run("UPDATE stock_reservation SET status = 'RELEASED' WHERE id = ?", [$row['id']]);
    }
}
