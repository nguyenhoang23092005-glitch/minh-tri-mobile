<?php
// EPIC 5 - US5.3: Khách tự tra cứu bảo hành và tiến độ sửa chữa (FR74-FR78) - v1.9.0
// Hạn bảo hành được kích hoạt lúc giao máy cho khách (activate_warranty, FR51).
// Phiếu sửa chữa do Kho lập và cập nhật; vai trò Kỹ thuật dùng chung quyền Kho theo ma trận phân quyền ở Bước 3 của báo cáo.

const REPAIR_LABEL = [
    'TIEP_NHAN'  => 'Đã tiếp nhận máy',
    'DANG_XU_LY' => 'Kỹ thuật đang kiểm tra, xử lý',
    'DA_XONG'    => 'Đã hoàn tất, mời khách nhận máy',
];
// Bước tiếp theo của mỗi trạng thái, không được nhảy cóc hay quay lại
const REPAIR_NEXT = ['TIEP_NHAN' => 'DANG_XU_LY', 'DANG_XU_LY' => 'DA_XONG'];

// Máy đã giao cho khách. Đơn hoàn hàng không có dòng HOAN_TAT nên tự bị loại ra.
const SOLD_ITEMS = "SELECT i.id, i.product_name, i.imei, i.warranty_until, o.customer_name, o.phone, h.ts AS sold_at
                    FROM order_item i JOIN customer_order o ON o.id = i.order_id
                    JOIN order_status_history h ON h.order_id = o.id AND h.to_status = 'HOAN_TAT' ";

// Thông tin bảo hành của một máy cho khách xem. Không kèm tên và số điện thoại, vì có IMEI là ai cũng tra được.
function warranty_view($item) {
    $repairs = db_all('SELECT status, note, created_at, updated_at FROM repair_ticket WHERE order_item_id = ? ORDER BY id DESC', [$item['id']]);
    foreach ($repairs as $i => $r) $repairs[$i]['status_label'] = REPAIR_LABEL[$r['status']];
    return [
        'product_name' => $item['product_name'], 'imei' => $item['imei'], 'sold_at' => $item['sold_at'],
        'plan' => 'Bảo hành tiêu chuẩn ' . config('WARRANTY_MONTHS') . ' tháng',
        'warranty_until' => $item['warranty_until'], 'valid' => $item['warranty_until'] >= vn_day(now()),
        'repairs' => $repairs,
    ];
}

// GET /warranty?imei=         - tra một máy bằng IMEI (FR74, FR75)
// GET /warranty?phone=&otp=   - tra mọi máy đã mua bằng số điện thoại; cần OTP để người khác không biết ai đã mua máy gì
//                               (xin mã ở POST /orders/track/otp, dùng chung với tra cứu đơn)
route('GET', '/warranty', function ($req) {
    $imei = str($req['query'], 'imei');
    $phone = str($req['query'], 'phone');

    if ($imei !== '') {
        if (!is_imei($imei)) throw new AppError(400, 'VALIDATION_ERROR', 'IMEI gồm 15 chữ số. Bấm *#06# trên máy để xem');
        $items = db_all(SOLD_ITEMS . 'WHERE i.imei = ?', [$imei]);
        if (!$items) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy máy có IMEI này trong dữ liệu bán hàng của Minh Trí Mobile');
    } else {
        if (!is_phone($phone)) throw new AppError(400, 'VALIDATION_ERROR', 'Hãy nhập IMEI 15 chữ số hoặc số điện thoại mua hàng');
        $items = [];
        foreach (orders_by_otp($phone, str($req['query'], 'otp')) as $orderId) {
            $items = array_merge($items, db_all(SOLD_ITEMS . 'WHERE o.id = ?', [$orderId]));
        }
    }
    return array_map('warranty_view', $items);
});

// GET /admin/repairs  - danh sách phiếu sửa chữa, phiếu chưa xong đứng trước
route('GET', '/admin/repairs', function ($req) {
    auth('KHO', 'SALE', 'THUNGAN');
    $rows = db_all("SELECT r.*, i.product_name, i.imei, i.warranty_until, o.customer_name, o.phone
                    FROM repair_ticket r JOIN order_item i ON i.id = r.order_item_id JOIN customer_order o ON o.id = i.order_id
                    ORDER BY (r.status = 'DA_XONG'), r.id DESC LIMIT 100");
    foreach ($rows as $i => $row) {
        $rows[$i]['status_label'] = REPAIR_LABEL[$row['status']];
        $rows[$i]['next'] = REPAIR_NEXT[$row['status']] ?? null;
    }
    return $rows;
});

// POST /admin/repairs  { imei, issue }  - Kho nhận máy của khách và lập phiếu
route('POST', '/admin/repairs', function ($req) {
    $user = auth('KHO');
    $imei = trim(str($req['body'], 'imei'));
    $issue = limit(trim(str($req['body'], 'issue')), 500, 'Tình trạng máy');
    if (!is_imei($imei)) throw new AppError(400, 'VALIDATION_ERROR', 'IMEI phải gồm 15 chữ số');
    if ($issue === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng ghi tình trạng máy khách mô tả');

    $item = db_one(SOLD_ITEMS . 'WHERE i.imei = ?', [$imei]);
    if (!$item) throw new AppError(404, 'NOT_FOUND', 'IMEI này không phải máy do cửa hàng bán ra');
    $open = db_value("SELECT id FROM repair_ticket WHERE order_item_id = ? AND status <> 'DA_XONG'", [$item['id']]);
    if ($open) throw new AppError(409, 'INVALID_STATE', "Máy này đang có phiếu #$open chưa xử lý xong");

    // Hết hạn bảo hành vẫn nhận sửa nhưng ghi rõ trên phiếu để báo khách là có tính phí
    $inWarranty = $item['warranty_until'] >= vn_day(now());
    $id = db_insert("INSERT INTO repair_ticket (order_item_id, issue, in_warranty, status, created_by, created_at, updated_at)
                     VALUES (?, ?, ?, 'TIEP_NHAN', ?, ?, ?)", [$item['id'], $issue, $inWarranty ? 1 : 0, $user['username'], now(), now()]);
    audit($user['username'], 'REPAIR_CREATE', "Phiếu sửa chữa #$id", "IMEI $imei: $issue");
    http_response_code(201);
    return ['id' => $id, 'in_warranty' => $inWarranty];
});

// PATCH /admin/repairs/:id  { status, note }  - Kho chuyển phiếu sang bước tiếp theo (FR77). Xong thì báo khách (FR78).
route('PATCH', '/admin/repairs/:id', function ($req) {
    $user = auth('KHO');
    $status = str($req['body'], 'status');
    $note = limit(trim(str($req['body'], 'note')), 500, 'Kết quả xử lý');
    $row = db_one('SELECT r.*, i.product_name, o.phone FROM repair_ticket r JOIN order_item i ON i.id = r.order_item_id
                   JOIN customer_order o ON o.id = i.order_id WHERE r.id = ?', [(int) $req['params']['id']]);
    if (!$row) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy phiếu sửa chữa');
    if ($status !== (REPAIR_NEXT[$row['status']] ?? null)) {
        throw new AppError(409, 'INVALID_STATE', 'Phiếu đang ở bước "' . REPAIR_LABEL[$row['status']] . '" nên không chuyển sang bước này được');
    }
    if ($status === 'DA_XONG' && $note === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng ghi kết quả xử lý để báo cho khách');

    // Điều kiện "status = bước cũ": hai người cùng bấm thì chỉ người đầu tiên chuyển được
    $changed = db_run('UPDATE repair_ticket SET status = ?, note = ?, updated_at = ? WHERE id = ? AND status = ?',
        [$status, $note, now(), $row['id'], $row['status']]);
    if ($changed === 0) throw new AppError(409, 'INVALID_STATE', 'Phiếu vừa được người khác cập nhật');
    audit($user['username'], 'REPAIR_UPDATE', "Phiếu sửa chữa #{$row['id']}", REPAIR_LABEL[$status] . ($note !== '' ? ": $note" : ''));
    if ($status === 'DA_XONG') {
        notify('ZALO', $row['phone'], "Minh Trí Mobile: {$row['product_name']} của bạn đã xử lý xong. Kết quả: $note. Mời bạn đến cửa hàng nhận máy.");
    }
    return ['status' => $status, 'status_label' => REPAIR_LABEL[$status]];
});
