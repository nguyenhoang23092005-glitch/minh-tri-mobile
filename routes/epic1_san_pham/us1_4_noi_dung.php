<?php
// EPIC 1 - US1.4: Marketing quản lý nội dung sản phẩm (FR16)

// PUT /admin/products/:id/content  - Marketing sửa nội dung hiển thị (FR16)
route('PUT', '/admin/products/:id/content', function ($req) {
    $user = auth('MARKETING');
    product_schema();
    $body = $req['body'];

    // FR82: giá bán và tồn kho được đồng bộ từ POS, không ai sửa trên Website
    if (array_key_exists('price', $body) || array_key_exists('stock', $body) || array_key_exists('cost_price', $body)) {
        throw new AppError(403, 'FORBIDDEN', 'Giá bán và tồn kho được đồng bộ từ POS, không sửa trên Website');
    }
    $product = db_one('SELECT * FROM product WHERE id = ?', [(int) $req['params']['id']]);
    if (!$product) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy sản phẩm');

    // Trường nào không gửi lên thì giữ nguyên giá trị cũ
    $description = limit(trim(isset($body['description']) ? str($body, 'description') : $product['description']), 5000, 'Mô tả sản phẩm');
    $specs = limit(trim(isset($body['specs']) ? str($body, 'specs') : $product['specs']), 5000, 'Thông số');
    $imageUrl = limit(trim(isset($body['image_url']) ? str($body, 'image_url') : $product['image_url']), 500, 'Đường dẫn ảnh');
    $commitments = limit(trim(isset($body['commitments']) ? str($body, 'commitments') : (string) $product['commitments']), 2000, 'Cam kết');
    if ($imageUrl !== '' && !preg_match('#^https?://#i', $imageUrl)) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Link hình ảnh phải bắt đầu bằng http:// hoặc https://');
    }
    $hidden = array_key_exists('hidden', $body) ? (empty($body['hidden']) ? 0 : 1) : $product['hidden'];
    if ($description === '') throw new AppError(400, 'VALIDATION_ERROR', 'Mô tả sản phẩm không được để trống');
    // Sản phẩm đã ngừng kinh doanh chỉ được mở bán lại bằng nút "Kinh doanh lại" của Chủ cửa hàng (v1.3.0)
    if ($product['discontinued'] && !$hidden) {
        throw new AppError(409, 'INVALID_STATE', 'Sản phẩm đã ngừng kinh doanh. Chỉ Chủ cửa hàng mở bán lại được bằng nút "Kinh doanh lại"');
    }

    db_run('UPDATE product SET description = ?, specs = ?, image_url = ?, commitments = ?, hidden = ? WHERE id = ?',
        [$description, $specs, $imageUrl, $commitments, $hidden, $product['id']]);
    audit($user['username'], 'PRODUCT_CONTENT', $product['model'], 'Cập nhật nội dung sản phẩm');
    return ['ok' => true];
});
