<?php
// EPIC 3 - US3.1: Đặt hàng, tự tính tiền cọc cho đơn đi tỉnh (FR37-FR41)
// Phần tính tiền và tạo đơn nằm ở services/order_service.php (calc_order, create_order).

// POST /orders/quote  - xem trước tiền hàng, phí vận chuyển, tiền cọc (chưa tạo đơn)
route('POST', '/orders/quote', function ($req) {
    return calc_order($req['body']);
});

// POST /orders  - tạo đơn (FR37-FR41)
route('POST', '/orders', function ($req) {
    // Khách đang đăng nhập tài khoản (tùy chọn) thì đơn được gắn với tài khoản để xem lại ở "Đơn hàng của tôi"
    $customer = current_customer();
    $order = get_order(create_order($req['body'], $customer ? ['customerId' => $customer['id']] : []));
    if ($customer && $customer['address'] === '' && $order['address'] !== '') {
        // Lần đầu giao tận nơi: nhớ địa chỉ này làm địa chỉ mặc định của tài khoản
        db_run('UPDATE customer_account SET address = ? WHERE id = ?', [$order['address'], $customer['id']]);
    }
    http_response_code(201);
    return ['order_id' => $order['id'], 'order_code' => $order['code'], 'total' => $order['total'], 'deposit_amount' => $order['deposit_amount']];
});
