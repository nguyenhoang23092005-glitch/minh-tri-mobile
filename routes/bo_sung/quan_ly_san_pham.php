<?php
// BỔ SUNG (v1.3.0) - Thêm sản phẩm, thêm phiên bản, sửa phiên bản (v1.8.0), xóa và ngừng kinh doanh. Chỉ Chủ cửa hàng (ADMIN) dùng được:
//  - Thêm sản phẩm phải nhập giá nhập, mà giá nhập chỉ Chủ cửa hàng được xem (BR06).
//  - Ứng với dòng "Sản phẩm, biến thể, giá bán" của ma trận phân quyền ở Bước 3 của báo cáo: Super Admin có CRUD.
//    Marketing vẫn chỉ sửa nội dung và ẩn/hiện (us1_4_noi_dung.php), không thêm, không xóa (FR82).
//  - Máy đã có đơn hàng, giữ hàng, yêu cầu tìm hàng hoặc hồ sơ trả góp thì KHÔNG xóa hẳn được (các bản ghi cũ còn
//    trỏ tới mã SKU), chỉ được "Ngừng kinh doanh": gỡ khỏi Website, khách không đặt mới; đơn cũ vẫn xử lý và tra cứu bình thường.
//  - Giá bán và tồn kho nhập lúc thêm là giá trị ban đầu, phải khớp với POS; sau đó POS tự đồng bộ qua Webhook (US1.2).

const PRODUCT_CONDITIONS = ['Mới Fullbox', 'Likenew 99%', 'Likenew 98%', 'Likenew 97%'];

// Đọc và kiểm tra một phiên bản (biến thể) gửi lên. $label dùng trong câu báo lỗi, ví dụ "Phiên bản 2".
function variant_input($v, $label) {
    if (!is_array($v)) throw new AppError(400, 'VALIDATION_ERROR', "$label không hợp lệ");
    $sku = strtoupper(trim(str($v, 'sku')));
    if (!preg_match('/^[A-Z0-9][A-Z0-9-]{2,39}$/D', $sku)) {
        throw new AppError(400, 'VALIDATION_ERROR', "$label: mã SKU gồm 3-40 ký tự, chỉ có chữ in hoa không dấu, số và dấu gạch ngang");
    }
    $storage = limit(trim(str($v, 'storage')), 20, "$label: dung lượng");
    $color = limit(trim(str($v, 'color')), 50, "$label: màu");
    if ($storage === '') throw new AppError(400, 'VALIDATION_ERROR', "$label: vui lòng nhập dung lượng");
    if ($color === '') throw new AppError(400, 'VALIDATION_ERROR', "$label: vui lòng nhập màu");
    $hex = strtolower(str($v, 'color_hex'));
    if (!preg_match('/^#[0-9a-f]{6}$/D', $hex)) throw new AppError(400, 'VALIDATION_ERROR', "$label: mã màu không hợp lệ");
    $condition = str($v, 'condition');
    if (!in_array($condition, PRODUCT_CONDITIONS, true)) throw new AppError(400, 'VALIDATION_ERROR', "$label: tình trạng máy không hợp lệ");

    // Máy Likenew phải có % pin (FR03); máy mới thì không ghi % pin
    $battery = null;
    if ($condition !== 'Mới Fullbox') {
        $battery = num($v['battery'] ?? null);
        if (!is_int($battery) || $battery < 50 || $battery > 100) {
            throw new AppError(400, 'VALIDATION_ERROR', "$label: máy Likenew phải nhập % pin từ 50 đến 100");
        }
    }
    $price = num($v['price'] ?? null);
    $cost = num($v['cost_price'] ?? null);
    $stock = num($v['stock'] ?? null);
    if (!is_int($price) || $price <= 0) throw new AppError(400, 'VALIDATION_ERROR', "$label: giá bán phải là số nguyên lớn hơn 0");
    if (!is_int($cost) || $cost <= 0) throw new AppError(400, 'VALIDATION_ERROR', "$label: giá nhập phải là số nguyên lớn hơn 0");
    if (!is_int($stock) || $stock < 0) throw new AppError(400, 'VALIDATION_ERROR', "$label: tồn kho phải là số nguyên không âm");

    return ['sku' => $sku, 'color' => $color, 'color_hex' => $hex, 'storage' => $storage, 'condition' => $condition,
            'battery' => $battery, 'price' => $price, 'cost_price' => $cost, 'stock' => $stock];
}

function insert_variant($productId, $v) {
    if (db_value('SELECT 1 FROM product_variant WHERE sku = ?', [$v['sku']])) {
        throw new AppError(409, 'SKU_TAKEN', "Mã SKU {$v['sku']} đã có. Mỗi phiên bản phải có mã SKU riêng, trùng với mã trên POS");
    }
    db_run('INSERT INTO product_variant (sku, product_id, color, color_hex, storage, `condition`, battery, price, cost_price, stock)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$v['sku'], $productId, $v['color'], $v['color_hex'], $v['storage'], $v['condition'], $v['battery'],
         $v['price'], $v['cost_price'], $v['stock']]);
}

function admin_product($id) {
    $product = db_one('SELECT * FROM product WHERE id = ?', [(int) $id]);
    if (!$product) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy sản phẩm');
    return $product;
}

function product_in_use($productId) {
    foreach (db_all('SELECT sku FROM product_variant WHERE product_id = ?', [$productId]) as $v) {
        if (sku_in_use($v['sku'])) return true;
    }
    return false;
}

// POST /admin/products  - thêm sản phẩm mới kèm ít nhất một phiên bản
// { brand, model, description, specs, image_url, hidden, variants: [{ sku, storage, color, color_hex, condition, battery,
//   price, cost_price, stock }] }
route('POST', '/admin/products', function ($req) {
    $user = auth('ADMIN');
    product_schema();
    $body = $req['body'];

    $brand = limit(trim(str($body, 'brand')), 50, 'Hãng');
    $model = limit(trim(str($body, 'model')), 100, 'Dòng máy');
    $description = limit(trim(str($body, 'description')), 5000, 'Mô tả sản phẩm');
    $specs = limit(trim(str($body, 'specs')), 5000, 'Thông số');
    $imageUrl = limit(trim(str($body, 'image_url')), 500, 'Đường dẫn ảnh');
    $commitments = limit(trim(str($body, 'commitments')), 2000, 'Cam kết');
    if ($brand === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập hãng');
    if ($model === '') throw new AppError(400, 'VALIDATION_ERROR', 'Vui lòng nhập dòng máy');
    if ($description === '') throw new AppError(400, 'VALIDATION_ERROR', 'Mô tả sản phẩm không được để trống');
    if ($imageUrl !== '' && !preg_match('#^https?://#i', $imageUrl)) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Link hình ảnh phải bắt đầu bằng http:// hoặc https://');
    }

    $list = isset($body['variants']) && is_array($body['variants']) ? array_values($body['variants']) : [];
    if (count($list) === 0) throw new AppError(400, 'VALIDATION_ERROR', 'Sản phẩm phải có ít nhất một phiên bản');
    if (count($list) > 30) throw new AppError(400, 'VALIDATION_ERROR', 'Mỗi lần thêm tối đa 30 phiên bản');
    $variants = [];
    foreach ($list as $i => $v) $variants[] = variant_input($v, 'Phiên bản ' . ($i + 1));
    $skus = array_column($variants, 'sku');
    if (count(array_unique($skus)) !== count($skus)) throw new AppError(400, 'VALIDATION_ERROR', 'Các phiên bản không được trùng mã SKU');

    $id = db_transaction(function () use ($brand, $model, $description, $specs, $imageUrl, $commitments, $body, $variants) {
        // So sánh không phân biệt hoa thường: "iphone 16" và "iPhone 16" là cùng một dòng máy
        $same = db_one('SELECT brand, model FROM product WHERE LOWER(brand) = LOWER(?) AND LOWER(model) = LOWER(?)', [$brand, $model]);
        if ($same) {
            throw new AppError(409, 'PRODUCT_TAKEN', "{$same['brand']} {$same['model']} đã có trong danh sách. Hãy dùng \"Thêm phiên bản\" ở sản phẩm đó");
        }
        $id = db_insert('INSERT INTO product (brand, model, description, specs, image_url, commitments, hidden) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$brand, $model, $description, $specs, $imageUrl, $commitments, empty($body['hidden']) ? 0 : 1]);
        foreach ($variants as $v) insert_variant($id, $v);
        return $id;
    });
    audit($user['username'], 'PRODUCT_CREATE', "$brand $model", count($variants) . ' phiên bản: ' . implode(', ', $skus));
    http_response_code(201);
    return ['id' => $id];
});

// POST /admin/products/:id/variants  - thêm một phiên bản (màu, dung lượng, tình trạng) cho sản phẩm đã có
route('POST', '/admin/products/:id/variants', function ($req) {
    $user = auth('ADMIN');
    product_schema();
    $product = admin_product($req['params']['id']);
    $v = variant_input($req['body'], 'Phiên bản mới');
    db_transaction(function () use ($product, $v) {
        insert_variant($product['id'], $v);
    });
    audit($user['username'], 'VARIANT_CREATE', "{$product['brand']} {$product['model']}", "Thêm {$v['sku']}");
    http_response_code(201);
    return ['sku' => $v['sku']];
});

// PUT /admin/products/:id/variants/:sku  - sửa một phiên bản (bổ sung v1.8.0): màu, dung lượng, tình trạng, % pin,
// giá bán, giá nhập, tồn kho. Mã SKU không đổi được vì đơn hàng, giữ hàng và POS đều trỏ tới mã này.
// Đơn đã đặt giữ nguyên tên máy và giá đã chốt (BR07), chỉ đơn đặt sau mới theo thông tin mới.
route('PUT', '/admin/products/:id/variants/:sku', function ($req) {
    $user = auth('ADMIN');
    product_schema();
    $product = admin_product($req['params']['id']);
    $current = db_one('SELECT sku FROM product_variant WHERE sku = ? AND product_id = ?', [$req['params']['sku'], $product['id']]);
    if (!$current) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy phiên bản');
    $sku = $current['sku'];
    $new = variant_input(array_merge($req['body'], ['sku' => $sku]), "Phiên bản $sku");

    $changes = db_transaction(function () use ($sku, $new) {
        stock_lock([$sku]);                       // không cho đơn mới chen vào giữa lúc đổi tồn kho
        $old = db_one('SELECT * FROM product_variant WHERE sku = ?', [$sku]);
        if (!$old) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy phiên bản');
        // Tồn kho không được thấp hơn số máy đang giữ cho các đơn chưa xong, nếu không sẽ có đơn không còn máy để giao
        $held = (int) $old['stock'] - stock_atp($sku);
        if ($new['stock'] < $held) {
            throw new AppError(409, 'INVALID_STATE', "Đang giữ $held máy $sku cho các đơn chưa hoàn tất nên tồn kho không được nhỏ hơn $held");
        }
        db_run('UPDATE product_variant SET color = ?, color_hex = ?, storage = ?, `condition` = ?, battery = ?, price = ?, cost_price = ?, stock = ?
                WHERE sku = ?',
            [$new['color'], $new['color_hex'], $new['storage'], $new['condition'], $new['battery'], $new['price'], $new['cost_price'], $new['stock'], $sku]);

        // Ghi lại đúng những gì đã đổi để đưa vào nhật ký
        $names = ['storage' => 'dung lượng', 'color' => 'màu', 'color_hex' => 'mã màu', 'condition' => 'tình trạng', 'battery' => '% pin',
                  'price' => 'giá bán', 'cost_price' => 'giá nhập', 'stock' => 'tồn kho'];
        $changes = [];
        foreach ($names as $field => $name) {
            $before = $old[$field];
            $after = $new[$field];
            if ((string) $before === (string) $after) continue;
            $money = $field === 'price' || $field === 'cost_price';
            $text = function ($value) use ($money) {
                if ($value === null || $value === '') return 'không có';
                return $money ? vnd($value) : $value;
            };
            $changes[] = "$name " . $text($before) . ' -> ' . $text($after);
        }
        return $changes;
    });
    if ($changes) audit($user['username'], 'VARIANT_UPDATE', "{$product['brand']} {$product['model']}", "Sửa $sku: " . implode('; ', $changes));
    return ['sku' => $sku, 'changed' => count($changes)];
});

// DELETE /admin/products/:id/variants/:sku  - xóa phiên bản nhập nhầm hoặc chưa từng bán
route('DELETE', '/admin/products/:id/variants/:sku', function ($req) {
    $user = auth('ADMIN');
    product_schema();
    $product = admin_product($req['params']['id']);
    $sku = $req['params']['sku'];
    db_transaction(function () use ($product, $sku) {
        stock_lock([$sku]);
        $v = db_one('SELECT sku FROM product_variant WHERE sku = ? AND product_id = ?', [$sku, $product['id']]);
        if (!$v) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy phiên bản');
        if (sku_in_use($sku)) {
            throw new AppError(409, 'PRODUCT_IN_USE', "Phiên bản $sku đã có đơn hàng hoặc hồ sơ nên không xóa được. Hãy dùng \"Ngừng kinh doanh\" cho sản phẩm");
        }
        if ((int) db_value('SELECT COUNT(*) FROM product_variant WHERE product_id = ?', [$product['id']]) <= 1) {
            throw new AppError(409, 'INVALID_STATE', 'Đây là phiên bản cuối cùng. Muốn bỏ hẳn thì xóa cả sản phẩm');
        }
        db_run('DELETE FROM product_variant WHERE sku = ?', [$sku]);
    });
    audit($user['username'], 'VARIANT_DELETE', "{$product['brand']} {$product['model']}", "Xóa $sku");
    return ['ok' => true];
});

// DELETE /admin/products/:id  - xóa hẳn sản phẩm chưa từng bán (ví dụ thêm nhầm)
route('DELETE', '/admin/products/:id', function ($req) {
    $user = auth('ADMIN');
    product_schema();
    $product = admin_product($req['params']['id']);
    $files = array_column(db_all('SELECT file FROM product_image WHERE product_id = ?', [$product['id']]), 'file');
    db_transaction(function () use ($product) {
        $skus = array_column(db_all('SELECT sku FROM product_variant WHERE product_id = ?', [$product['id']]), 'sku');
        if ($skus) stock_lock($skus);             // không cho đơn mới chen vào trong lúc đang xóa
        if (product_in_use($product['id'])) {
            throw new AppError(409, 'PRODUCT_IN_USE', 'Sản phẩm đã có đơn hàng hoặc hồ sơ nên không xóa hẳn được. Hãy dùng "Ngừng kinh doanh"');
        }
        db_run('DELETE FROM product_variant WHERE product_id = ?', [$product['id']]);
        db_run('DELETE FROM product_image WHERE product_id = ?', [$product['id']]);
        db_run('DELETE FROM product WHERE id = ?', [$product['id']]);
    });
    delete_image_files($files);                   // xóa luôn các tệp ảnh đã tải lên của sản phẩm
    audit($user['username'], 'PRODUCT_DELETE', "{$product['brand']} {$product['model']}", 'Xóa sản phẩm chưa từng bán');
    return ['ok' => true];
});

// PATCH /admin/products/:id/status  { discontinued: true | false }  - ngừng kinh doanh hoặc kinh doanh lại
route('PATCH', '/admin/products/:id/status', function ($req) {
    $user = auth('ADMIN');
    product_schema();
    $product = admin_product($req['params']['id']);
    if (!array_key_exists('discontinued', $req['body']) || !is_bool($req['body']['discontinued'])) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Thiếu trạng thái kinh doanh');
    }
    $stop = $req['body']['discontinued'];
    // Ngừng kinh doanh: gỡ khỏi Website. Kinh doanh lại: hiện lại trên Website.
    db_run('UPDATE product SET discontinued = ?, hidden = ? WHERE id = ?', [$stop ? 1 : 0, $stop ? 1 : 0, $product['id']]);
    if ((bool) $product['discontinued'] !== $stop) {
        audit($user['username'], $stop ? 'PRODUCT_DISCONTINUE' : 'PRODUCT_RESUME', "{$product['brand']} {$product['model']}",
            $stop ? 'Ngừng kinh doanh, gỡ khỏi Website' : 'Kinh doanh lại, hiện trên Website');
    }
    return ['discontinued' => $stop];
});

// ======================= Ảnh sản phẩm và cam kết (bổ sung v1.4.0) =======================
// Ảnh là nội dung hiển thị nên Marketing cũng tải lên, xóa được (FR82), giống sửa mô tả và thông số.

// GET /admin/product-defaults  - cam kết chung của cửa hàng, để điền sẵn vào biểu mẫu thêm sản phẩm
route('GET', '/admin/product-defaults', function ($req) {
    auth('MARKETING');
    return ['commitments' => implode("\n", default_commitments()), 'image_max' => PRODUCT_IMAGE_MAX, 'image_bytes' => PRODUCT_IMAGE_BYTES];
});

// Đổi $_FILES['images'] (một hoặc nhiều tệp) thành danh sách [{ name, tmp_name, error, size }]
function uploaded_images() {
    $f = $_FILES['images'] ?? null;
    if (!$f) return [];
    if (!is_array($f['name'])) return [$f];
    $list = [];
    foreach ($f['name'] as $i => $name) {
        $list[] = ['name' => $name, 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $list;
}

// POST /admin/products/:id/images  (multipart/form-data, trường images[])  - tải một hoặc nhiều ảnh từ máy lên
route('POST', '/admin/products/:id/images', function ($req) {
    $user = auth('MARKETING');
    product_schema();
    $product = admin_product($req['params']['id']);
    $files = uploaded_images();
    $limitMb = PRODUCT_IMAGE_BYTES / 1048576;
    if (!$files) {
        // Gửi quá giới hạn post_max_size của PHP thì $_FILES rỗng dù trình duyệt có gửi dữ liệu
        $sent = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
        throw new AppError(400, 'VALIDATION_ERROR', $sent ? "Ảnh quá lớn. Mỗi ảnh tối đa $limitMb MB" : 'Chưa chọn ảnh nào');
    }
    $have = (int) db_value('SELECT COUNT(*) FROM product_image WHERE product_id = ?', [$product['id']]);
    if ($have + count($files) > PRODUCT_IMAGE_MAX) {
        throw new AppError(400, 'VALIDATION_ERROR', 'Mỗi sản phẩm tối đa ' . PRODUCT_IMAGE_MAX . " ảnh tải lên (đang có $have ảnh)");
    }

    // Kiểm tra tất cả trước, hợp lệ hết mới lưu. Loại tệp xác định theo NỘI DUNG ảnh, không tin tên tệp gửi lên.
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    $ready = [];
    foreach ($files as $file) {
        $name = limit(basename((string) $file['name']), 100, 'Tên tệp');
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > PRODUCT_IMAGE_BYTES) {
            throw new AppError(400, 'VALIDATION_ERROR', "Ảnh $name quá lớn. Mỗi ảnh tối đa $limitMb MB");
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new AppError(400, 'VALIDATION_ERROR', "Không nhận được ảnh $name, vui lòng thử lại");
        }
        $info = @getimagesize($file['tmp_name']);
        if (!$info || !isset($types[$info[2]])) {
            throw new AppError(400, 'VALIDATION_ERROR', "$name không phải ảnh JPG, PNG hoặc WebP");
        }
        $ready[] = ['tmp' => $file['tmp_name'], 'ext' => $types[$info[2]]];
    }

    $dir = product_image_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new AppError(500, 'INTERNAL_ERROR', 'Không tạo được thư mục public/uploads/products trên máy chủ');
    }
    $sort = (int) db_value('SELECT COALESCE(MAX(sort), 0) FROM product_image WHERE product_id = ?', [$product['id']]);
    foreach ($ready as $image) {
        $file = $product['id'] . '-' . bin2hex(random_bytes(8)) . '.' . $image['ext'];      // tên ngẫu nhiên, không dùng tên gốc
        if (!move_uploaded_file($image['tmp'], "$dir/$file")) {
            throw new AppError(500, 'INTERNAL_ERROR', 'Không lưu được ảnh. Kiểm tra quyền ghi của thư mục public/uploads');
        }
        @chmod("$dir/$file", 0644);
        db_run('INSERT INTO product_image (product_id, file, sort, created_at) VALUES (?, ?, ?, ?)', [$product['id'], $file, ++$sort, now()]);
    }
    audit($user['username'], 'PRODUCT_IMAGE', $product['model'], 'Thêm ' . count($ready) . ' ảnh');
    http_response_code(201);
    return product_images($product['id']);
});

// DELETE /admin/products/:id/images/:imageId
route('DELETE', '/admin/products/:id/images/:imageId', function ($req) {
    $user = auth('MARKETING');
    product_schema();
    $product = admin_product($req['params']['id']);
    $image = db_one('SELECT * FROM product_image WHERE id = ? AND product_id = ?', [(int) $req['params']['imageId'], $product['id']]);
    if (!$image) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy ảnh');
    db_run('DELETE FROM product_image WHERE id = ?', [$image['id']]);
    delete_image_files([$image['file']]);
    audit($user['username'], 'PRODUCT_IMAGE', $product['model'], 'Xóa 1 ảnh');
    return product_images($product['id']);
});

// PATCH /admin/products/:id/images/:imageId/cover  - đặt làm ảnh chính (ảnh hiện ở trang chủ và hiện đầu tiên)
route('PATCH', '/admin/products/:id/images/:imageId/cover', function ($req) {
    auth('MARKETING');
    product_schema();
    $product = admin_product($req['params']['id']);
    $image = db_one('SELECT id FROM product_image WHERE id = ? AND product_id = ?', [(int) $req['params']['imageId'], $product['id']]);
    if (!$image) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy ảnh');
    $min = (int) db_value('SELECT MIN(sort) FROM product_image WHERE product_id = ?', [$product['id']]);
    db_run('UPDATE product_image SET sort = ? WHERE id = ?', [$min - 1, $image['id']]);
    return product_images($product['id']);
});
