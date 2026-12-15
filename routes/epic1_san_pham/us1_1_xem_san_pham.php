<?php
// EPIC 1 - US1.1: Xem danh mục, lọc và xem chi tiết máy theo biến thể (FR01-FR05)

// Các cột được phép trả ra ngoài Website. KHÔNG có cost_price (giá nhập) - BR06
const PUBLIC_COLS = 'v.sku, v.product_id, v.color, v.color_hex, v.storage, v.`condition`, v.battery, v.price';

// Thứ tự hiển thị biến thể: máy mới trước, máy Likenew sau; trong mỗi nhóm xếp theo giá tăng dần (cùng giá thì theo mã SKU)
const VARIANT_ORDER = "(v.`condition` LIKE 'Likenew%'), v.price, v.sku";

// Thêm tồn kho khả dụng (ATP) và nhãn tồn kho cho một biến thể (FR05)
function with_stock($variant) {
    $variant['atp'] = max(0, stock_atp($variant['sku']));
    $variant['stock_label'] = $variant['atp'] > 0
        ? 'Còn hàng tại cửa hàng'
        : 'Tạm hết tại quầy, hỗ trợ tìm hàng trong 10-30 phút';
    return $variant;
}

// Lọc theo tình trạng máy: 'Likenew' lấy mọi mức Likenew (99%, 98%, 97%); giá trị khác phải khớp đúng (v1.8.0)
function condition_match($condition, $wanted) {
    if ($wanted === '') return true;
    if ($wanted === 'Likenew') return strpos($condition, 'Likenew') === 0;
    return $condition === $wanted;
}

// GET /products?brand=&price_min=&price_max=&storage=&condition=&q=   (FR01, FR04, FR05)
route('GET', '/products', function ($req) {
    $brand = str($req['query'], 'brand');
    $priceMin = str($req['query'], 'price_min');
    $priceMax = str($req['query'], 'price_max');
    $storage = str($req['query'], 'storage');
    $condition = str($req['query'], 'condition');
    $q = str($req['query'], 'q');

    // Ảnh chính của từng sản phẩm: ảnh tải lên đầu tiên; chưa có ảnh tải lên thì dùng link ảnh (v1.4.0)
    product_schema();
    $cover = [];
    foreach (db_all('SELECT product_id, file FROM product_image ORDER BY sort DESC, id DESC') as $row) {
        $cover[$row['product_id']] = product_image_url($row['file']);
    }

    $variants = db_all('SELECT ' . PUBLIC_COLS . ', p.brand, p.model, p.image_url
                        FROM product_variant v JOIN product p ON p.id = v.product_id
                        WHERE p.hidden = 0 ORDER BY p.id, ' . VARIANT_ORDER);

    // Gom các biến thể theo sản phẩm, chỉ giữ biến thể thỏa bộ lọc: hãng, khoảng giá, dung lượng, tình trạng máy, từ khóa
    $products = [];
    foreach ($variants as $v) {
        $match = ($brand === '' || $v['brand'] === $brand)
            && ($priceMin === '' || $v['price'] >= (float) $priceMin)
            && ($priceMax === '' || $v['price'] <= (float) $priceMax)
            && ($storage === '' || $v['storage'] === $storage)
            && condition_match($v['condition'], $condition)
            && ($q === '' || stripos($v['brand'] . ' ' . $v['model'], $q) !== false);
        if (!$match) continue;

        $id = $v['product_id'];
        if (!isset($products[$id])) {
            $products[$id] = ['id' => $id, 'brand' => $v['brand'], 'model' => $v['model'], 'image_url' => $cover[$id] ?? $v['image_url'], 'variants' => []];
        }
        unset($v['brand'], $v['model'], $v['image_url']);          // bỏ các cột của sản phẩm khỏi biến thể
        $products[$id]['variants'][] = with_stock($v);
    }

    $list = [];
    foreach ($products as $p) {
        $p['min_price'] = min(array_column($p['variants'], 'price'));
        $p['in_stock'] = max(array_column($p['variants'], 'atp')) > 0;
        $list[] = $p;
    }
    return $list;
});

// GET /products/:id  - chi tiết sản phẩm kèm tất cả biến thể (FR02, FR03)
route('GET', '/products/:id', function ($req) {
    product_schema();
    $product = db_one('SELECT id, brand, model, description, specs, image_url, commitments
                       FROM product WHERE id = ? AND hidden = 0', [(int) $req['params']['id']]);
    if (!$product) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy sản phẩm');
    $product['images'] = product_gallery($product);                 // nhiều ảnh để khách xem (v1.4.0)
    $product['image_url'] = $product['images'][0] ?? '';
    $product['commitments'] = commitment_lines($product);           // cam kết hiện dưới hình sản phẩm
    $variants = db_all('SELECT ' . PUBLIC_COLS . ' FROM product_variant v WHERE v.product_id = ? ORDER BY ' . VARIANT_ORDER, [$product['id']]);
    $product['variants'] = array_map('with_stock', $variants);
    return $product;
});

// GET /products/:id/variants/:sku  - giá và tồn kho mới nhất của một biến thể
route('GET', '/products/:id/variants/:sku', function ($req) {
    $variant = db_one('SELECT ' . PUBLIC_COLS . ' FROM product_variant v JOIN product p ON p.id = v.product_id
                       WHERE v.product_id = ? AND v.sku = ? AND p.hidden = 0',
        [(int) $req['params']['id'], $req['params']['sku']]);
    if (!$variant) throw new AppError(404, 'NOT_FOUND', 'Không tìm thấy biến thể');
    return with_stock($variant);
});
