-- =====================================================================
-- Minh Trí Mobile - Cơ sở dữ liệu MySQL / MariaDB
-- Tương ứng từ điển dữ liệu ở Bước 3 (đã rút gọn cho phạm vi MVP)
--
-- Cách dùng:
--   1. Tự động: chỉ cần bật MySQL rồi mở Website, lần đầu chương trình tự tạo CSDL và nạp file này
--   2. Thủ công: trong phpMyAdmin tạo CSDL "minhtri_mobile" (utf8mb4_unicode_ci), chọn CSDL đó rồi Import file này
--   Nạp lại file này sẽ XÓA toàn bộ dữ liệu cũ và đưa CSDL về dữ liệu mẫu ban đầu
--
-- Quy ước: tiền là số nguyên VNĐ, thời gian lưu kiểu DATETIME theo giờ UTC (do PHP ghi vào)
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS repair_ticket, app_log, product_image, recovery_code, password_reset_request, login_attempt, customer_account_order, customer_account, job_state, sync_log, audit_log, message_log, installment_application, creditor_rate,
  sourcing_request, voucher, shipment, refund, payment, stock_reservation,
  order_status_history, order_item, customer_order, product_variant, product, staff_user;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. Tài khoản nhân viên và vai trò (US6.1)
CREATE TABLE staff_user (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  username      VARCHAR(50)  NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,                -- mật khẩu đã băm bằng password_hash() (bcrypt)
  full_name     VARCHAR(100) NOT NULL,
  role          ENUM('ADMIN','SALE','KHO','THUNGAN','MARKETING') NOT NULL,
  active        TINYINT(1)   NOT NULL DEFAULT 1,      -- 0 = tài khoản bị khóa, không đăng nhập được (trang Nhân viên, v1.2.0)
  must_change_password TINYINT(1) NOT NULL DEFAULT 0, -- 1 = đang dùng mật khẩu tạm, phải đổi ở lần đăng nhập tới (v1.7.0)
  temp_expires_at      DATETIME NULL,                 -- mật khẩu tạm hết hạn lúc này nếu chưa dùng
  password_changed_at  DATETIME NULL,                -- lần đổi/đặt lại mật khẩu gần nhất: token cấp trước đó hết hiệu lực
  created_at           DATETIME NULL                  -- ngày thêm tài khoản (v1.7.2)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Sản phẩm và biến thể (US1.1, US1.2, US1.4)
CREATE TABLE product (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  brand       VARCHAR(50)  NOT NULL,                  -- hãng
  model       VARCHAR(100) NOT NULL,                  -- dòng máy
  description TEXT         NOT NULL,
  specs       TEXT         NOT NULL,                  -- thông số, mỗi dòng một thông số
  image_url   VARCHAR(500) NOT NULL DEFAULT '',
  hidden      TINYINT(1)   NOT NULL DEFAULT 0,        -- 1 = ẩn khỏi Website
  discontinued TINYINT(1)  NOT NULL DEFAULT 0,        -- 1 = ngừng kinh doanh, chỉ Chủ cửa hàng mở bán lại (v1.3.0)
  commitments TEXT         NULL                       -- cam kết hiện dưới hình, mỗi dòng một ý; trống = cam kết chung (v1.4.0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ảnh sản phẩm tải lên từ máy (v1.4.0). Tệp ảnh nằm ở public/uploads/products/, ở đây chỉ lưu tên tệp.
CREATE TABLE product_image (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  product_id INT NOT NULL,
  file       VARCHAR(100) NOT NULL,
  sort       INT NOT NULL DEFAULT 0,                  -- nhỏ nhất = ảnh chính
  created_at DATETIME NOT NULL,
  KEY idx_product_image (product_id, sort, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lưu ý: "condition" là từ khóa của MySQL nên trong câu lệnh SQL phải viết `condition` (có dấu huyền)
CREATE TABLE product_variant (
  sku         VARCHAR(40) PRIMARY KEY,                -- mã biến thể, trùng mã trên POS
  product_id  INT         NOT NULL,
  color       VARCHAR(50) NOT NULL,
  color_hex   CHAR(7)     NOT NULL,                   -- mã màu để vẽ hình minh họa
  storage     VARCHAR(20) NOT NULL,
  `condition` VARCHAR(30) NOT NULL,                   -- 'Mới Fullbox' hoặc 'Likenew 99%'
  battery     INT         NULL,                       -- % pin (chỉ máy Likenew)
  price       INT         NOT NULL,                   -- giá bán
  cost_price  INT         NOT NULL,                   -- giá nhập: chỉ ADMIN được xem (BR06)
  stock       INT         NOT NULL DEFAULT 0,         -- tồn vật lý đồng bộ từ POS
  CONSTRAINT chk_variant_price CHECK (price > 0),
  CONSTRAINT chk_variant_stock CHECK (stock >= 0),
  FOREIGN KEY (product_id) REFERENCES product(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Đơn hàng (US3.1, US3.4, US5.1). Mã đơn hiển thị là MTM-<id>
CREATE TABLE customer_order (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  customer_name  VARCHAR(100) NOT NULL,
  phone          VARCHAR(15)  NOT NULL,
  delivery_type  ENUM('PICKUP','CITY','PROVINCE') NOT NULL,
  address        VARCHAR(255) NOT NULL DEFAULT '',
  goods_total    INT          NOT NULL,               -- tiền hàng
  shipping_fee   INT          NOT NULL DEFAULT 0,
  discount       INT          NOT NULL DEFAULT 0,     -- giảm giá từ voucher
  total          INT          NOT NULL,               -- BR09: tiền hàng + phí vận chuyển - voucher
  deposit_amount INT          NOT NULL DEFAULT 0,     -- số tiền cần trả trước qua QR (cọc hoặc 100%)
  voucher_code   VARCHAR(20)  NULL,
  status         VARCHAR(20)  NOT NULL,               -- xem services/order_status.php
  channel        VARCHAR(10)  NOT NULL DEFAULT 'ONLINE', -- ONLINE = đặt trên Website, QUAY = bán trực tiếp tại quầy (v1.9.0)
  notified_at    DATETIME     NULL,                   -- thời điểm báo cho Sale (bắt đầu tính SLA)
  claimed_by     VARCHAR(50)  NULL,                   -- Sale nhận xử lý đơn
  called_at      DATETIME     NULL,                   -- thời điểm Sale gọi xác nhận
  escalated      TINYINT(1)   NOT NULL DEFAULT 0,     -- đã nhắc lần 2 hay chưa
  otp_code       CHAR(6)      NULL,                   -- mã OTP tra cứu đơn (US3.4)
  otp_expires_at DATETIME     NULL,
  created_at     DATETIME     NOT NULL,
  INDEX idx_order_phone (phone)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mỗi dòng là 01 máy (để gắn IMEI riêng cho từng máy)
CREATE TABLE order_item (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  order_id       INT          NOT NULL,
  sku            VARCHAR(40)  NOT NULL,
  product_name   VARCHAR(200) NOT NULL,
  unit_price     INT          NOT NULL,               -- BR07: giá chốt tại thời điểm đặt hàng
  cost_price     INT          NULL,                   -- giá nhập chốt lúc xuất kho, chỉ ADMIN được xem (v1.9.0)
  imei           CHAR(15)     NULL,
  warranty_until DATE         NULL,
  INDEX idx_item_imei (imei),
  FOREIGN KEY (order_id) REFERENCES customer_order(id),
  FOREIGN KEY (sku) REFERENCES product_variant(sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_status_history (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  order_id    INT          NOT NULL,
  from_status VARCHAR(20)  NULL,
  to_status   VARCHAR(20)  NOT NULL,
  actor       VARCHAR(50)  NOT NULL,
  note        VARCHAR(500) NOT NULL DEFAULT '',
  ts          DATETIME     NOT NULL,
  FOREIGN KEY (order_id) REFERENCES customer_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Giữ hàng (BR05): HOLD = tạm giữ chờ thanh toán, DEPOSITED = giữ chính thức,
--    RELEASED = đã trả lại tồn, SOLD = đã xuất bán
CREATE TABLE stock_reservation (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  sku        VARCHAR(40) NOT NULL,
  order_id   INT         NOT NULL,
  qty        INT         NOT NULL,
  status     ENUM('HOLD','DEPOSITED','RELEASED','SOLD') NOT NULL,
  expires_at DATETIME    NULL,
  INDEX idx_reservation_sku (sku, status),
  FOREIGN KEY (sku) REFERENCES product_variant(sku),
  FOREIGN KEY (order_id) REFERENCES customer_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Thanh toán (US3.2, US3.3)
CREATE TABLE payment (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  order_id    INT          NOT NULL,
  method      ENUM('QR','CASH','CARD','INSTALLMENT','COD') NOT NULL,
  amount      INT          NOT NULL,                  -- số tiền cần thu
  received    INT          NULL,                      -- số tiền thực nhận (chuyển khoản QR)
  status      ENUM('PENDING','PAID','MISMATCH','EXPIRED') NOT NULL,
  bank_txn_id VARCHAR(64)  NULL UNIQUE,               -- mã giao dịch ngân hàng: duy nhất để chống ghi trùng
  ref         VARCHAR(100) NULL,                      -- mã chuẩn chi thẻ, tên tổ chức tín dụng...
  expires_at  DATETIME     NULL,
  created_at  DATETIME     NOT NULL,
  paid_at     DATETIME     NULL,                      -- thời điểm tiền được xác nhận, để tính doanh thu theo ngày (v1.9.0)
  INDEX idx_payment_order (order_id),
  FOREIGN KEY (order_id) REFERENCES customer_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE refund (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  order_id   INT          NOT NULL,
  amount     INT          NOT NULL,
  reason     VARCHAR(255) NOT NULL DEFAULT '',
  status     ENUM('PENDING','DONE') NOT NULL,
  created_at DATETIME     NOT NULL,
  done_by    VARCHAR(50)  NULL,
  done_at    DATETIME     NULL,
  FOREIGN KEY (order_id) REFERENCES customer_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Giao vận cơ bản (US5.2)
CREATE TABLE shipment (
  order_id          INT          PRIMARY KEY,
  carrier           VARCHAR(50)  NOT NULL,
  tracking_no       VARCHAR(50)  NOT NULL,
  packing_video_url VARCHAR(500) NOT NULL,
  created_at        DATETIME     NOT NULL,
  FOREIGN KEY (order_id) REFERENCES customer_order(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Yêu cầu tìm nguồn hàng và voucher đền bù (US1.3)
CREATE TABLE voucher (
  code          VARCHAR(20) PRIMARY KEY,
  value         INT         NOT NULL,
  phone         VARCHAR(15) NOT NULL,                 -- voucher định danh theo SĐT (BR10)
  created_at    DATETIME    NOT NULL,
  expires_at    DATETIME    NOT NULL,
  used_order_id INT         NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sourcing_request (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  sku           VARCHAR(40)  NOT NULL,
  customer_name VARCHAR(100) NOT NULL,
  phone         VARCHAR(15)  NOT NULL,
  status        ENUM('OPEN','FOUND','NOT_FOUND','EXPIRED') NOT NULL,
  sla_deadline  DATETIME     NOT NULL,
  voucher_code  VARCHAR(20)  NULL,
  order_id      INT          NULL,
  created_at    DATETIME     NOT NULL,
  closed_at     DATETIME     NULL,
  FOREIGN KEY (sku) REFERENCES product_variant(sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Trả góp (US2.1, US2.2, US2.3)
-- type = 'FINANCE': công ty tài chính, rate = lãi suất phẳng %/tháng, fee = phí thu hộ mỗi kỳ
-- type = 'CARD'   : thẻ tín dụng,      rate = phí chuyển đổi % trên giá máy
CREATE TABLE creditor_rate (
  id   INT AUTO_INCREMENT PRIMARY KEY,
  type ENUM('FINANCE','CARD') NOT NULL,
  code VARCHAR(20)  NOT NULL,
  name VARCHAR(50)  NOT NULL,
  term INT          NOT NULL,                         -- kỳ hạn (tháng)
  rate DOUBLE       NOT NULL,
  fee  INT          NOT NULL DEFAULT 0,
  note VARCHAR(100) NOT NULL DEFAULT ''               -- giấy tờ yêu cầu
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE installment_application (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  sku           VARCHAR(40)  NOT NULL,
  order_id      INT          NULL,                    -- đơn hàng gắn với hồ sơ (có khi hồ sơ được duyệt)
  customer_name VARCHAR(100) NOT NULL,
  phone         VARCHAR(15)  NOT NULL,
  cccd_enc      VARCHAR(255) NOT NULL,                -- số CCCD đã mã hóa AES-256 (NFR02)
  creditor_code VARCHAR(20)  NOT NULL,
  down_pct      INT          NOT NULL,
  term          INT          NOT NULL,
  call_time     VARCHAR(50)  NOT NULL DEFAULT '',
  price         INT          NOT NULL,                -- giá máy tại thời điểm đăng ký
  loan_amount   INT          NOT NULL,
  status        ENUM('PENDING','APPROVED','NEED_MORE','REJECTED') NOT NULL,
  created_at    DATETIME     NOT NULL,
  FOREIGN KEY (sku) REFERENCES product_variant(sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Phiếu bảo hành, sửa chữa (US5.3, v1.9.0). Hạn bảo hành nằm ở order_item.warranty_until
CREATE TABLE repair_ticket (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  order_item_id INT          NOT NULL,                -- máy đã bán (có IMEI, hạn bảo hành, SĐT khách)
  issue         VARCHAR(500) NOT NULL,                -- tình trạng khách mô tả
  in_warranty   TINYINT(1)   NOT NULL,                -- lúc nhận máy còn hạn bảo hành hay không
  status        VARCHAR(20)  NOT NULL,                -- TIEP_NHAN -> DANG_XU_LY -> DA_XONG
  note          VARCHAR(500) NOT NULL DEFAULT '',     -- kết quả xử lý, báo cho khách khi xong
  created_by    VARCHAR(50)  NOT NULL,
  created_at    DATETIME     NOT NULL,
  updated_at    DATETIME     NOT NULL,
  FOREIGN KEY (order_item_id) REFERENCES order_item(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Nhật ký
-- message_log: thông báo gửi đi (giả lập Telegram/Zalo/SMS/Email)
CREATE TABLE message_log (
  id        INT AUTO_INCREMENT PRIMARY KEY,
  channel   VARCHAR(20)  NOT NULL,
  recipient VARCHAR(100) NOT NULL,
  content   TEXT         NOT NULL,
  ts        DATETIME     NOT NULL,
  INDEX idx_message_recipient (recipient)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- audit_log: nhật ký thao tác, chỉ thêm, không sửa/xóa (NFR06)
CREATE TABLE audit_log (
  id       INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50)  NOT NULL,
  action   VARCHAR(50)  NOT NULL,
  entity   VARCHAR(100) NOT NULL,
  detail   TEXT         NOT NULL,
  ts       DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- app_log: nhật ký hệ thống (lỗi, cảnh báo, sao lưu) để Chủ cửa hàng theo dõi vận hành (v1.9.0)
CREATE TABLE app_log (
  id      INT AUTO_INCREMENT PRIMARY KEY,
  level   VARCHAR(10) NOT NULL,                       -- INFO, WARN hoặc ERROR
  message TEXT        NOT NULL,
  ts      DATETIME    NOT NULL,
  KEY idx_app_log_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- sync_log: lịch sử đồng bộ với POS (FR09)
CREATE TABLE sync_log (
  id     INT AUTO_INCREMENT PRIMARY KEY,
  source VARCHAR(20) NOT NULL,
  event  VARCHAR(50) NOT NULL,
  status VARCHAR(20) NOT NULL,
  detail TEXT        NOT NULL,
  ts     DATETIME    NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- DỮ LIỆU MẪU. Giá bán, giá nhập, lãi suất đều là SỐ LIỆU MINH HỌA
-- =====================================================================

-- Tài khoản nhân viên. Mật khẩu mẫu: admin / admin123, các tài khoản còn lại / 123456
-- (cột password_hash là kết quả của hàm password_hash() trong PHP, không lưu mật khẩu dạng rõ)
INSERT INTO staff_user (username, password_hash, full_name, role, created_at) VALUES
  ('admin', '$2y$10$Ziqb/u9HjPMZ3qpxQ2Dvm..MzsqYzKfy8Fk7QOq85Hc2EwboE.yQG', 'Quản trị viên', 'ADMIN', UTC_TIMESTAMP()),
  ('sale1', '$2y$10$C5Jx8/wcjkHBe64ttHMVrOUcknJtUsR562DAz/8f.q5ynObj/7iJa', 'Nguyễn Văn Sale', 'SALE', UTC_TIMESTAMP()),
  ('sale2', '$2y$10$wRirIMOWGO.ytELA1nsbAuN0G0CVPBFyJporhHmx7ZFwtPV7iSEQa', 'Trần Thị Tư Vấn', 'SALE', UTC_TIMESTAMP()),
  ('kho1', '$2y$10$O8pXc/atuyArHT3Sevc8H.o8TjsSOcDXCHpkVyrWPYh8EYHR3v1Y.', 'Lê Văn Kho', 'KHO', UTC_TIMESTAMP()),
  ('thungan1', '$2y$10$g2Mp4Y9y2htP.uadr4zFH.D5OVMjJevR/bdQd9mJFhv9sOorNZmaK', 'Phạm Thị Thu Ngân', 'THUNGAN', UTC_TIMESTAMP()),
  ('mkt1', '$2y$10$b145O9fKDe92V9nahXFTv.73Uxw1o3lwSdTfT2aXzzPm0THP4j3/i', 'Hoàng Minh Marketing', 'MARKETING', UTC_TIMESTAMP());

-- Sản phẩm và biến thể
INSERT INTO product (id, brand, model, description, specs) VALUES
  (1, 'Apple', 'iPhone 15 Pro Max', 'Khung titan nhẹ và bền, camera chính 48MP, cổng USB-C. Máy chính hãng, bảo hành 12 tháng tại Minh Trí Mobile.',
   'Màn hình: 6,7 inch OLED 120Hz\nChip: Apple A17 Pro\nCamera chính: 48MP\nCổng sạc: USB-C'),
  (2, 'Apple', 'iPhone 15', 'Dynamic Island, camera chính 48MP, mặt lưng kính pha màu. Phù hợp người thích máy nhỏ gọn.',
   'Màn hình: 6,1 inch OLED\nChip: Apple A16 Bionic\nCamera chính: 48MP\nCổng sạc: USB-C'),
  (3, 'Samsung', 'Galaxy S24 Ultra', 'Khung titan, bút S Pen đi kèm, camera chính 200MP. Dòng cao cấp nhất của Samsung năm 2024.',
   'Màn hình: 6,8 inch AMOLED 120Hz\nChip: Snapdragon 8 Gen 3\nCamera chính: 200MP\nBút: S Pen'),
  (4, 'Samsung', 'Galaxy A55 5G', 'Máy tầm trung pin lớn, màn hình 120Hz, khung kim loại. Lựa chọn tiết kiệm cho học sinh, sinh viên.',
   'Màn hình: 6,6 inch Super AMOLED 120Hz\nChip: Exynos 1480\nCamera chính: 50MP\nPin: 5000 mAh'),
  (5, 'Xiaomi', 'Xiaomi 14', 'Máy nhỏ gọn cấu hình mạnh, camera hợp tác với Leica, sạc nhanh 90W.',
   'Màn hình: 6,36 inch AMOLED 120Hz\nChip: Snapdragon 8 Gen 3\nCamera chính: 50MP Leica\nSạc nhanh: 90W'),
  (6, 'OPPO', 'Reno11 5G', 'Thiết kế mỏng nhẹ, camera chân dung, sạc nhanh 67W.',
   'Màn hình: 6,7 inch AMOLED 120Hz\nChip: Dimensity 7050\nCamera chính: 50MP\nSạc nhanh: 67W');

INSERT INTO product_variant (sku, product_id, color, color_hex, storage, `condition`, battery, price, cost_price, stock) VALUES
  ('IP15PM-256-TN', 1, 'Titan Tự nhiên', '#b3aa9d', '256GB', 'Mới Fullbox', NULL, 25000000, 23100000, 3),
  ('IP15PM-256-TX', 1, 'Titan Xanh', '#3d4756', '256GB', 'Mới Fullbox', NULL, 25000000, 23100000, 2),
  ('IP15PM-512-TN', 1, 'Titan Tự nhiên', '#b3aa9d', '512GB', 'Mới Fullbox', NULL, 30000000, 27900000, 1),
  ('IP15PM-256-TD-LN', 1, 'Titan Đen', '#2e2e30', '256GB', 'Likenew 99%', 92, 20000000, 18300000, 2),
  ('IP15-128-HONG', 2, 'Hồng', '#f3c9cf', '128GB', 'Mới Fullbox', NULL, 18500000, 17200000, 1),
  ('IP15-128-XANH', 2, 'Xanh lá', '#cfd9c6', '128GB', 'Mới Fullbox', NULL, 18500000, 17200000, 0),
  ('IP15-256-DEN', 2, 'Đen', '#35363a', '256GB', 'Mới Fullbox', NULL, 21500000, 19900000, 2),
  ('S24U-256-XAM', 3, 'Xám Titan', '#8a8c8f', '256GB', 'Mới Fullbox', NULL, 24000000, 22000000, 2),
  ('S24U-512-TIM', 3, 'Tím Titan', '#4b4658', '512GB', 'Mới Fullbox', NULL, 27500000, 25300000, 1),
  ('S24U-256-XAM-LN', 3, 'Xám Titan', '#8a8c8f', '256GB', 'Likenew 99%', 95, 17900000, 16200000, 1),
  ('A55-128-XANH', 4, 'Xanh Navy', '#24304a', '128GB', 'Mới Fullbox', NULL, 8900000, 7900000, 5),
  ('A55-256-TIM', 4, 'Tím Lilac', '#c9bfdc', '256GB', 'Mới Fullbox', NULL, 9900000, 8800000, 3),
  ('MI14-256-DEN', 5, 'Đen', '#26272b', '256GB', 'Mới Fullbox', NULL, 15900000, 14300000, 2),
  ('MI14-512-TRANG', 5, 'Trắng', '#e9e9ea', '512GB', 'Mới Fullbox', NULL, 17900000, 16100000, 0),
  ('RENO11-256-XANH', 6, 'Xanh', '#7fb7c9', '256GB', 'Mới Fullbox', NULL, 9500000, 8400000, 4);

-- Bảng lãi suất trả góp (FR21: Chủ cửa hàng sửa được trên trang quản trị)
-- FINANCE: rate = lãi suất phẳng %/tháng, fee = phí thu hộ mỗi kỳ. CARD: rate = phí chuyển đổi % trên giá máy
INSERT INTO creditor_rate (type, code, name, term, rate, fee, note) VALUES
  ('FINANCE', 'HOMECREDIT', 'Home Credit', 6, 1.6, 12000, 'CCCD gắn chip'),
  ('FINANCE', 'HOMECREDIT', 'Home Credit', 9, 1.65, 12000, 'CCCD gắn chip'),
  ('FINANCE', 'HOMECREDIT', 'Home Credit', 12, 1.7, 12000, 'CCCD gắn chip'),
  ('FINANCE', 'HOMECREDIT', 'Home Credit', 18, 1.75, 12000, 'CCCD gắn chip'),
  ('FINANCE', 'FECREDIT', 'FE Credit', 6, 1.7, 13000, 'CCCD gắn chip'),
  ('FINANCE', 'FECREDIT', 'FE Credit', 9, 1.75, 13000, 'CCCD gắn chip'),
  ('FINANCE', 'FECREDIT', 'FE Credit', 12, 1.8, 13000, 'CCCD gắn chip'),
  ('FINANCE', 'FECREDIT', 'FE Credit', 18, 1.85, 13000, 'CCCD gắn chip'),
  ('FINANCE', 'HDSAISON', 'HD Saison', 6, 1.5, 11000, 'CCCD gắn chip'),
  ('FINANCE', 'HDSAISON', 'HD Saison', 9, 1.55, 11000, 'CCCD gắn chip'),
  ('FINANCE', 'HDSAISON', 'HD Saison', 12, 1.6, 11000, 'CCCD gắn chip'),
  ('FINANCE', 'HDSAISON', 'HD Saison', 18, 1.65, 11000, 'CCCD gắn chip'),
  ('CARD', 'TECHCOMBANK', 'Techcombank', 3, 0, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'TECHCOMBANK', 'Techcombank', 6, 2, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'TECHCOMBANK', 'Techcombank', 9, 3, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'TECHCOMBANK', 'Techcombank', 12, 4, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'VPBANK', 'VPBank', 3, 0, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'VPBANK', 'VPBank', 6, 2.5, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'VPBANK', 'VPBank', 9, 3.5, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'VPBANK', 'VPBank', 12, 4.5, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'SACOMBANK', 'Sacombank', 3, 0, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'SACOMBANK', 'Sacombank', 6, 2.3, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'SACOMBANK', 'Sacombank', 9, 3.3, 0, 'Thẻ tín dụng Visa/Mastercard/JCB'),
  ('CARD', 'SACOMBANK', 'Sacombank', 12, 4.3, 0, 'Thẻ tín dụng Visa/Mastercard/JCB');

-- Mã đơn hàng bắt đầu từ MTM-1001
ALTER TABLE customer_order AUTO_INCREMENT = 1001;

-- 11. Tài khoản khách hàng (bổ sung ở v1.1.0, tùy chọn: khách vẫn mua được khi không có tài khoản)
CREATE TABLE customer_account (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  phone         VARCHAR(15)  NOT NULL UNIQUE,         -- khách đăng nhập bằng số điện thoại
  password_hash VARCHAR(255) NOT NULL,                -- mật khẩu đã băm bằng password_hash() (bcrypt)
  full_name     VARCHAR(100) NOT NULL,
  address       VARCHAR(255) NOT NULL DEFAULT '',     -- địa chỉ nhận hàng mặc định
  created_at    DATETIME     NOT NULL,
  -- Lấy lại mật khẩu bằng OTP qua SMS (v1.7.0). OTP chỉ lưu bản băm.
  password_changed_at  DATETIME     NULL,
  reset_otp_hash       VARCHAR(255) NULL,
  reset_otp_expires_at DATETIME     NULL,
  reset_otp_tries      INT          NOT NULL DEFAULT 0,  -- nhập sai 5 lần thì mã bị hủy
  reset_sent_at        DATETIME     NULL,               -- gửi lại cách nhau ít nhất 1 phút
  reset_sent_day       DATE         NULL,
  reset_sent_count     INT          NOT NULL DEFAULT 0  -- tối đa 5 mã mỗi ngày
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Đơn nào được đặt bằng tài khoản nào (đơn của khách không đăng nhập thì không có dòng ở bảng này)
CREATE TABLE customer_account_order (
  order_id    INT PRIMARY KEY,
  customer_id INT NOT NULL,
  KEY idx_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10b. Đăng nhập an toàn hơn (bổ sung ở v1.7.0, xem services/login_security.php)
-- Đếm số lần đăng nhập sai liên tiếp của từng tài khoản: sai 5 lần thì khóa tạm 15 phút
CREATE TABLE login_attempt (
  account      VARCHAR(80) PRIMARY KEY,               -- tên đăng nhập, số điện thoại, hoặc 'recover:<tên>' cho mã khôi phục
  failed       INT NOT NULL DEFAULT 0,
  last_failed  DATETIME NULL,
  locked_until DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nhân viên bấm "Quên mật khẩu?": Chủ cửa hàng duyệt thì hệ thống cấp mật khẩu tạm
CREATE TABLE password_reset_request (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  staff_id   INT NOT NULL,
  username   VARCHAR(50) NOT NULL,
  status     ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  created_at DATETIME NOT NULL,                        -- quá 24 giờ chưa duyệt thì coi như hết hạn
  decided_at DATETIME NULL,
  decided_by VARCHAR(50) NULL,
  KEY idx_reset_staff (staff_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Mã khôi phục dùng một lần của Chủ cửa hàng (chỉ lưu bản băm)
CREATE TABLE recovery_code (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  staff_id   INT NOT NULL,
  code_hash  VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  used_at    DATETIME NULL,
  KEY idx_recovery_staff (staff_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 12. Bảng kỹ thuật: thời điểm chạy job nền gần nhất (xem services/jobs.php). Bảng chỉ có đúng 1 dòng.
-- Bảng này được tạo SAU CÙNG: chương trình thấy có bảng job_state thì hiểu là CSDL đã được cài đặt xong (lib/db.php).
CREATE TABLE job_state (
  id         TINYINT  PRIMARY KEY,
  last_run   DATETIME NOT NULL,
  backup_day DATE     NULL                            -- ngày sao lưu tự động gần nhất, theo giờ Việt Nam (v1.9.0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO job_state (id, last_run) VALUES (1, '2000-01-01 00:00:00');
