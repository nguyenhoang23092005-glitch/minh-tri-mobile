<?php
// Nghiệp vụ đơn hàng dùng chung cho nhiều API: tính tiền, tạo đơn, tạo mã QR, hủy đơn

function order_code($id) {
    return 'MTM-' . $id;
}

// 'MTM-1025', 'mtm1025' hoặc '1025' đều đổi về số 1025 (không hợp lệ thì trả về 0)
function parse_code($text) {
    $digits = trim(str_replace(['MTM', '-'], '', strtoupper(is_scalar($text) ? (string) $text : '')));
    return preg_match('/^\d{1,9}$/D', $digits) ? (int) $digits : 0;
}

// Tổng tiền đã thu của đơn = tổng các khoản thanh toán đã xác nhận (BR09)
function paid_amount($orderId) {
    return (int) db_value("SELECT COALESCE(SUM(COALESCE(received, amount)), 0)
                           FROM payment WHERE order_id = ? AND status = 'PAID'", [$orderId]);
}

// Lấy đầy đủ thông tin một đơn: dòng hàng, thanh toán, lịch sử trạng thái, số tiền còn phải thu.
// $lock = true: khóa dòng đơn hàng đến hết transaction hiện tại (SELECT ... FOR UPDATE).
// Hai yêu cầu cùng thao tác trên một đơn sẽ lần lượt chạy: yêu cầu đến sau chờ yêu cầu trước ghi xong rồi mới đọc.
function get_order($orderId, $lock = false) {
    $order = db_one('SELECT * FROM customer_order WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$orderId]);
    if (!$order) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy đơn hàng');

    unset($order['otp_code'], $order['otp_expires_at']);          // mã OTP tra cứu không đưa ra ngoài
    $order['code'] = order_code($order['id']);
    $order['status_label'] = ORDER_LABEL[$order['status']];
    $order['items'] = db_all('SELECT * FROM order_item WHERE order_id = ? ORDER BY id', [$order['id']]);
    $order['payments'] = db_all('SELECT * FROM payment WHERE order_id = ? ORDER BY id', [$order['id']]);
    $order['history'] = db_all('SELECT * FROM order_status_history WHERE order_id = ? ORDER BY id', [$order['id']]);
    $order['paid'] = paid_amount($order['id']);
    $order['remaining'] = $order['total'] - $order['paid'];       // BR09: còn phải thu = tổng tiền - đã thu
    return $order;
}

// Tính tiền cho giỏ hàng. Dùng cho cả xem trước (quote) và tạo đơn - BR01, BR09, BR10
// $staff = true: đơn do nhân viên tạo (bán tại quầy, hồ sơ trả góp đã duyệt, tìm được nguồn hàng), được bán cả
// sản phẩm đang ẩn hoặc đã ngừng kinh doanh (ví dụ thanh lý máy còn tồn tại quầy). Khách đặt trên Website thì không.
function calc_order($input, $staff = false) {
    $items = isset($input['items']) && is_array($input['items']) ? $input['items'] : [];
    if (count($items) === 0) throw new AppError(400, 'VALIDATION_ERROR', 'Giỏ hàng đang trống');

    $lines = [];
    foreach ($items as $item) {
        $v = db_one('SELECT v.sku, v.price, v.color, v.storage, v.`condition`, p.model, p.hidden
                     FROM product_variant v JOIN product p ON p.id = v.product_id WHERE v.sku = ?', [str($item, 'sku')]);
        $qty = is_array($item) && isset($item['qty']) ? (int) num($item['qty']) : 1;
        if (!$v || $qty < 1) throw new AppError(400, 'VALIDATION_ERROR', 'Sản phẩm trong giỏ không hợp lệ');
        // Sản phẩm đã ẩn hoặc ngừng kinh doanh: báo 400 để giỏ hàng tự bỏ máy này ra (cart.html)
        if ($v['hidden'] && !$staff) throw new AppError(400, 'VALIDATION_ERROR', $v['model'] . ' hiện không còn bán trên Website');
        $lines[] = [
            'sku' => $v['sku'], 'qty' => $qty, 'unit_price' => $v['price'],
            'name' => "{$v['model']} {$v['storage']} {$v['color']} ({$v['condition']})",
            'atp' => stock_atp($v['sku']),
        ];
    }

    $deliveryType = str($input, 'delivery_type') ?: 'PICKUP';
    $fees = config('SHIPPING_FEE');
    if (!isset($fees[$deliveryType])) throw new AppError(400, 'VALIDATION_ERROR', 'Hình thức nhận hàng không hợp lệ');

    $goodsTotal = 0;
    foreach ($lines as $line) $goodsTotal += $line['unit_price'] * $line['qty'];
    $shippingFee = $fees[$deliveryType];

    // BR10: mỗi đơn dùng tối đa 1 voucher; voucher gắn với SĐT, còn hạn và chưa dùng
    $discount = 0;
    $voucherCode = null;
    if (str($input, 'voucher_code') !== '') {
        $voucherCode = strtoupper(trim(str($input, 'voucher_code')));
        $voucher = db_one('SELECT * FROM voucher WHERE code = ?', [$voucherCode]);
        if (!$voucher || $voucher['used_order_id'] || $voucher['expires_at'] < now() || $voucher['phone'] !== str($input, 'phone')) {
            throw new AppError(400, 'VOUCHER_INVALID', 'Mã voucher không đúng, đã dùng, hết hạn hoặc không thuộc số điện thoại này');
        }
        $discount = min($voucher['value'], $goodsTotal);
    }

    $total = $goodsTotal + $shippingFee - $discount;                                      // BR09
    $deposit = (int) round($goodsTotal * config('DEPOSIT_RATE') / 10000) * 10000;         // BR01: 5%, làm tròn chục nghìn
    $depositAmount = str($input, 'pay_option') === 'FULL' ? $total : min($deposit, $total);

    return [
        'lines' => $lines, 'voucher_code' => $voucherCode,
        'goods_total' => $goodsTotal, 'shipping_fee' => $shippingFee, 'discount' => $discount, 'total' => $total,
        'deposit_amount' => $depositAmount,              // trả trước qua QR
        'later_amount' => $total - $depositAmount,       // trả khi nhận hàng (COD hoặc tại quầy)
    ];
}

// Tạo đơn hàng (US3.1). Trả về id của đơn.
//  - Khách đặt trên Website: trạng thái 'Mới tạo'; máy được giữ khi tạo mã QR (BR05).
//  - $options['staff'] = true (bán tại quầy, hồ sơ trả góp đã duyệt): giữ máy ngay, trạng thái 'Sale đã gọi xác nhận'.
//  - $options['holdMinutes']: giữ máy ngay trong N phút (đơn tạo từ yêu cầu tìm nguồn hàng).
//  - $options['customerId']: id tài khoản khách đang đăng nhập (tùy chọn), để gắn đơn với tài khoản đó.
function create_order($input, $options = []) {
    return db_transaction(function () use ($input, $options) {
        $name = limit(trim(str($input, 'customer_name')), 100, 'Họ tên');
        $address = limit(trim(str($input, 'address')), 255, 'Địa chỉ');
        $phone = str($input, 'phone');
        $deliveryType = str($input, 'delivery_type') ?: 'PICKUP';
        $staff = !empty($options['staff']);

        if ($name === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập họ tên');
        if (!is_phone($phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Số điện thoại phải gồm 10 chữ số và bắt đầu bằng 0');
        if ($deliveryType !== 'PICKUP' && $address === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập địa chỉ giao hàng');
        if ($deliveryType === 'PROVINCE' && empty($input['accept_terms'])) {
            // FR39: đơn đi tỉnh phải đồng ý quy định bảo hiểm 100% và quay video đồng kiểm
            throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng đồng ý quy định bảo hiểm và quay video đồng kiểm cho đơn đi tỉnh');
        }

        $calc = calc_order($input, $staff || isset($options['holdMinutes']));
        stock_lock(array_column($calc['lines'], 'sku'));          // khóa các mẫu máy trong đơn rồi mới kiểm tra tồn
        foreach ($calc['lines'] as $line) {
            if (stock_atp($line['sku']) < $line['qty']) {
                throw new AppError(409, 'STOCK_UNAVAILABLE', $line['name'] . ' không còn đủ hàng');
            }
        }

        $status = $staff ? 'DA_XAC_NHAN' : 'MOI_TAO';
        $orderId = db_insert('INSERT INTO customer_order
                (customer_name, phone, delivery_type, address, goods_total, shipping_fee, discount, total,
                 deposit_amount, voucher_code, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$name, $phone, $deliveryType, $address, $calc['goods_total'], $calc['shipping_fee'], $calc['discount'], $calc['total'],
             $staff ? 0 : $calc['deposit_amount'], $calc['voucher_code'], $status, now()]);

        if (!empty($options['customerId'])) {
            // Đơn đặt khi đang đăng nhập tài khoản khách (services/customer.php)
            db_run('INSERT INTO customer_account_order (order_id, customer_id) VALUES (?, ?)', [$orderId, (int) $options['customerId']]);
        }

        // BR07: giá được chốt vào từng dòng đơn hàng tại thời điểm đặt. Mỗi dòng là 01 máy để gắn IMEI riêng.
        foreach ($calc['lines'] as $line) {
            for ($i = 0; $i < $line['qty']; $i++) {
                db_run('INSERT INTO order_item (order_id, sku, product_name, unit_price) VALUES (?, ?, ?, ?)',
                    [$orderId, $line['sku'], $line['name'], $line['unit_price']]);
            }
        }
        if ($calc['voucher_code']) {
            // Điều kiện "used_order_id IS NULL" bảo đảm một voucher không thể gắn vào hai đơn đặt cùng lúc
            $used = db_run('UPDATE voucher SET used_order_id = ? WHERE code = ? AND used_order_id IS NULL', [$orderId, $calc['voucher_code']]);
            if ($used === 0) throw new AppError(400, 'VOUCHER_INVALID', 'Mã voucher vừa được dùng cho một đơn khác');
        }

        add_history($orderId, null, $status, $options['actor'] ?? 'Khách hàng', $options['note'] ?? 'Đặt hàng trên Website');

        if ($staff) {
            stock_reserve($orderId, $calc['lines'], null);
            stock_confirm($orderId);
        } elseif (!empty($options['holdMinutes'])) {
            stock_reserve($orderId, $calc['lines'], $options['holdMinutes']);
        }
        return $orderId;
    });
}

// Tạo (hoặc lấy lại) khoản thanh toán QR cho một đơn - FR42.
// Mã QR trong đồ án là mã MÔ PHỎNG: chứa số tiền và nội dung chuyển khoản, việc "chuyển tiền" do trang giả lập ngân hàng thực hiện.
// Máy chủ trả về nội dung của mã (qr_text), trình duyệt vẽ thành hình QR (public/js/qrcode.min.js).
function create_qr_payment($orderId, $amount) {
    $pay = db_one("SELECT * FROM payment WHERE order_id = ? AND method = 'QR' AND status = 'PENDING' AND expires_at > ?
                   ORDER BY id DESC LIMIT 1", [$orderId, now()]);
    if ($pay && $pay['amount'] !== $amount) {               // số tiền cần thu đã thay đổi -> hủy mã cũ
        db_run("UPDATE payment SET status = 'EXPIRED' WHERE id = ?", [$pay['id']]);
        $pay = null;
    }
    if (!$pay) {
        $id = db_insert("INSERT INTO payment (order_id, method, amount, status, expires_at, created_at)
                         VALUES (?, 'QR', ?, 'PENDING', ?, ?)",
            [$orderId, $amount, add_minutes(config('QR_EXPIRE_MINUTES')), now()]);
        $pay = db_one('SELECT * FROM payment WHERE id = ?', [$id]);
    }
    $bank = config('BANK');
    $content = 'MTM' . $orderId;                            // nội dung chuyển khoản gắn mã đơn
    $text = "{$bank['name']} | STK {$bank['account']} | {$bank['owner']} | So tien: {$pay['amount']} VND | Noi dung: $content";
    return ['payment_id' => $pay['id'], 'amount' => $pay['amount'], 'content' => $content, 'qr_text' => $text,
            'expires_at' => $pay['expires_at'], 'bank' => $bank];
}

// Đơn đã cọc/đã thanh toán -> báo nhóm Sale và bắt đầu tính SLA gọi xác nhận (FR64, FR65, BR06)
function notify_sale($orderId) {
    db_run('UPDATE customer_order SET notified_at = ? WHERE id = ?', [now(), $orderId]);
    $order = get_order($orderId);
    notify('TELEGRAM', 'Nhóm Sale',
        "ĐƠN MỚI {$order['code']}\nKhách: {$order['customer_name']} - {$order['phone']}\n" .
        'Sản phẩm: ' . implode(', ', array_column($order['items'], 'product_name')) . "\n" .
        "Thanh toán: {$order['status_label']} " . vnd($order['paid']) . ' / ' . vnd($order['total']) . "\n" .
        'Mở đơn: ' . site_path("/admin/orders.html#{$order['code']}"));
}

// Hủy đơn và tạo yêu cầu hoàn tiền nếu đã thu tiền - FR53, BR08. Trả về số tiền cần hoàn.
function cancel_order($orderId, $actor, $reason) {
    return db_transaction(function () use ($orderId, $actor, $reason) {
        $order = get_order($orderId, true);                   // khóa đơn
        change_status($orderId, 'DA_HUY', $actor, $reason);   // máy trạng thái tự chặn đơn đã xuất kho (lỗi 409)
        stock_release($orderId);                              // trả máy về tồn khả dụng
        db_run("UPDATE payment SET status = 'EXPIRED' WHERE order_id = ? AND status = 'PENDING'", [$orderId]);
        if ($order['voucher_code']) {
            db_run('UPDATE voucher SET used_order_id = NULL WHERE code = ? AND used_order_id = ?', [$order['voucher_code'], $orderId]);
        }

        // Tiền thật đã thu (không tính khoản tổ chức tín dụng giải ngân) -> tạo yêu cầu hoàn tiền cho Thu ngân
        $collected = (int) db_value("SELECT COALESCE(SUM(COALESCE(received, amount)), 0) FROM payment
                                     WHERE order_id = ? AND status IN ('PAID', 'MISMATCH') AND method <> 'INSTALLMENT'", [$orderId]);
        if ($collected > 0) {
            db_run("INSERT INTO refund (order_id, amount, reason, status, created_at) VALUES (?, ?, ?, 'PENDING', ?)",
                [$orderId, $collected, cut($reason, 255), now()]);
            notify('TELEGRAM', 'Thu ngân', 'Yêu cầu hoàn ' . vnd($collected) . " cho đơn {$order['code']}. Lý do: $reason");
        }
        notify('SMS', $order['phone'], "Minh Trí Mobile: đơn {$order['code']} đã được hủy." .
            ($collected > 0 ? ' Số tiền ' . vnd($collected) . ' sẽ được hoàn trong tối đa 3 ngày làm việc.' : ''));
        return $collected;
    });
}

// FR51: kích hoạt bảo hành khi máy được giao cho khách
function activate_warranty($orderId) {
    $until = gmdate('Y-m-d', strtotime('+' . config('WARRANTY_MONTHS') . ' months'));
    db_run('UPDATE order_item SET warranty_until = ? WHERE order_id = ?', [$until, $orderId]);
}
