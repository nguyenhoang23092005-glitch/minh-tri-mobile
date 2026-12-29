<?php
// EPIC 2 - US2.1, US2.2: Ước tính trả góp qua công ty tài chính và qua thẻ tín dụng (FR17-FR23)
// Cửa hàng KHÔNG cho vay: Website chỉ ước tính và chuyển hồ sơ, Tổ chức tín dụng (TCTD) mới thẩm định và giải ngân.

const INSTALLMENT_NOTE = 'Số tiền là mức ước tính theo biểu phí tham khảo. Khoản vay thực tế do Tổ chức tín dụng trực tiếp thẩm định, duyệt vay và giải ngân.';

// Tiền góp mỗi tháng theo lãi suất phẳng = gốc chia đều + lãi (khoản vay x lãi suất tháng) + phí thu hộ
function monthly_payment($loan, $term, $rate, $fee) {
    return (int) round($loan / $term + $loan * $rate / 100 + $fee);
}

// Trả góp qua công ty tài chính (FR18, FR19): trả trước = giá x %trả trước, khoản vay = giá - trả trước
function estimate_finance($price, $downPct, $term) {
    $down = (int) round($price * $downPct / 100);
    $loan = $price - $down;
    $offers = [];
    foreach (db_all("SELECT * FROM creditor_rate WHERE type = 'FINANCE' AND term = ? ORDER BY id", [$term]) as $r) {
        $monthly = monthly_payment($loan, $term, $r['rate'], $r['fee']);
        $totalPay = $down + $monthly * $term;
        $offers[] = ['code' => $r['code'], 'name' => $r['name'], 'rate' => $r['rate'], 'fee' => $r['fee'], 'note' => $r['note'],
                     'monthly' => $monthly, 'total' => $totalPay, 'diff' => $totalPay - $price];
    }
    return ['type' => 'FINANCE', 'price' => $price, 'down_pct' => $downPct, 'term' => $term, 'down' => $down, 'loan' => $loan,
            'offers' => $offers, 'disclaimer' => INSTALLMENT_NOTE];
}

// Trả góp 0% qua thẻ tín dụng: gốc chia đều, khách chịu phí chuyển đổi của ngân hàng (FR23)
function estimate_card($price, $bank, $term) {
    $r = db_one("SELECT * FROM creditor_rate WHERE type = 'CARD' AND code = ? AND term = ?", [$bank, $term]);
    if (!$r) throw new AppError(400, 'VALIDATION_ERROR', 'Ngân hàng hoặc kỳ hạn không được hỗ trợ');
    $monthly = (int) round($price / $term);
    $fee = (int) round($price * $r['rate'] / 100);
    return ['type' => 'CARD', 'price' => $price, 'bank' => $r['name'], 'term' => $term, 'monthly' => $monthly,
            'fee_pct' => $r['rate'], 'fee' => $fee, 'total' => $price + $fee, 'diff' => $fee, 'disclaimer' => INSTALLMENT_NOTE];
}

// GET /installments/config  - danh sách TCTD, ngân hàng, kỳ hạn để vẽ giao diện bảng tính
route('GET', '/installments/config', function ($req) {
    $groups = ['FINANCE' => [], 'CARD' => []];
    foreach (db_all('SELECT type, code, name, term FROM creditor_rate ORDER BY id') as $r) {
        if (!isset($groups[$r['type']][$r['code']])) {
            $groups[$r['type']][$r['code']] = ['code' => $r['code'], 'name' => $r['name'], 'terms' => []];
        }
        $groups[$r['type']][$r['code']]['terms'][] = $r['term'];
    }
    return ['finance' => array_values($groups['FINANCE']), 'card' => array_values($groups['CARD']),
            'down_options' => [0, 10, 20, 30, 40, 50, 60, 70]];
});

// POST /installments/estimate  { price, type: 'FINANCE' | 'CARD', down_pct, term, bank }
route('POST', '/installments/estimate', function ($req) {
    $body = $req['body'];
    $price = num($body['price'] ?? null);
    $term = num($body['term'] ?? null);
    $downPct = num($body['down_pct'] ?? null) ?: 0;
    if (!is_int($price) || $price <= 0 || !is_int($term) || $term <= 0) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Giá máy hoặc kỳ hạn không hợp lệ');
    }
    if (str($body, 'type') === 'CARD') return estimate_card($price, str($body, 'bank'), $term);
    if ($downPct < 0 || $downPct > 70) throw new AppError(400, 'VALIDATION_ERROR', 'Mức trả trước từ 0% đến 70%');
    return estimate_finance($price, $downPct, $term);
});

// GET /admin/creditor-rates  - bảng lãi suất, phí của các tổ chức tín dụng
route('GET', '/admin/creditor-rates', function ($req) {
    auth('ADMIN');
    return db_all('SELECT * FROM creditor_rate ORDER BY id');
});

// PUT /admin/creditor-rates/:id  { rate, fee }  - Admin cập nhật lãi suất mà không cần sửa code (FR21)
route('PUT', '/admin/creditor-rates/:id', function ($req) {
    $user = auth('ADMIN');
    $row = db_one('SELECT * FROM creditor_rate WHERE id = ?', [(int) $req['params']['id']]);
    if (!$row) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy dòng lãi suất');

    $rate = num($req['body']['rate'] ?? null);
    $fee = isset($req['body']['fee']) ? num($req['body']['fee']) : $row['fee'];
    if ($rate === null || $rate < 0 || $rate > 10 || !is_int($fee) || $fee < 0) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Lãi suất phải từ 0 đến 10 (%/tháng), phí là số nguyên không âm');
    }
    db_run('UPDATE creditor_rate SET rate = ?, fee = ? WHERE id = ?', [$rate, $fee, $row['id']]);
    audit($user['username'], 'RATE_UPDATE', "{$row['name']} {$row['term']} tháng", "{$row['rate']}% -> $rate%, phí {$row['fee']} -> $fee");
    return ['ok' => true];
});
