# Minh Trí Mobile – Website bán điện thoại (PHP + MySQL)

Mã nguồn đồ án cho báo cáo "Hệ thống Website E-commerce tích hợp POS & Tự động hóa Vận hành Minh Trí Mobile".
Bản này cài đặt các User Story **Must have** của Phase 1 (Sprint 0–3) và hai User Story của Phase 2 là tra cứu bảo hành (US5.3), báo cáo doanh thu (US6.2, v1.9.0) bằng **PHP thuần + MySQL/MariaDB** (không dùng framework, không cần Composer), giao diện HTML/CSS/JavaScript thuần.

POS, ngân hàng (VietQR), Telegram/Zalo/SMS và tổ chức tín dụng **không có API thật** nên được **giả lập** (xem mục 5).
Giá bán, giá nhập và lãi suất trong dữ liệu mẫu chỉ là số liệu minh họa.

## 1. Cài đặt và chạy

Yêu cầu:

- **PHP 7.4 trở lên**, có các extension `pdo_mysql`, `openssl` (và `curl` nếu muốn chạy kiểm thử).
- **MySQL 5.7 / 8.0 hoặc MariaDB 10.4 trở lên**.
- Apache có `mod_rewrite` (XAMPP có sẵn), hoặc dùng máy chủ có sẵn của PHP.

Mã nguồn đã được chạy kiểm thử trên Linux với PHP 8.3, MariaDB 10.11 và MySQL 8.0, bằng cả `php -S` lẫn Apache 2.4 (đặt trong thư mục con giống `htdocs`). Chưa chạy trực tiếp trên Windows/XAMPP và trên PHP 7.4, nên nếu gặp lỗi khi cài hãy xem mục 8.

### Cách A – XAMPP (khuyên dùng khi demo)

1. Chép cả thư mục `minh-tri-mobile-php` vào `C:\xampp\htdocs\`.
2. Mở XAMPP Control Panel, bấm **Start** ở dòng **Apache** và **MySQL**.
3. Mở trình duyệt: <http://localhost/minh-tri-mobile-php/>

Lần mở đầu tiên chương trình tự tạo CSDL `minhtri_mobile` và nạp dữ liệu mẫu, không cần thao tác gì trong phpMyAdmin.
Thông tin kết nối mặc định khớp với XAMPP (máy `127.0.0.1`, tài khoản `root`, không mật khẩu). Nếu MySQL của bạn đặt khác, sửa 5 dòng `DB_...` ở đầu file `config.php`.

### Cách B – máy chủ có sẵn của PHP (không cần Apache)

MySQL vẫn phải đang chạy. Mở cửa sổ lệnh tại thư mục dự án:

```bash
php -S localhost:8000 -t public server.php
```

rồi mở <http://localhost:8000>. Trên Windows, nếu lệnh `php` chưa có trong PATH thì gọi `C:\xampp\php\php.exe` thay cho `php`.

### Các lệnh khác

| Lệnh | Tác dụng |
|---|---|
| `php database/reset.php` | Xóa CSDL và tạo lại dữ liệu mẫu |
| `php database/restore.php <tệp .sql>` | Phục hồi CSDL từ một bản sao lưu (xem mục 10) |
| `php tests/test_unit.php` | Kiểm thử đơn vị: thử từng hàm nhỏ, chưa tới 1 giây, không cần MySQL |
| `php tests/test_ac.php` | Kiểm thử hệ thống qua API theo tiêu chí chấp nhận (khoảng 30 giây). Script tự bật máy chủ thử ở cổng 8999 với CSDL riêng `minhtri_mobile_test`, không đụng tới dữ liệu đang demo |
| `php tests/test_dong_thoi.php http://localhost/minh-tri-mobile-php` | Thử 30 khách cùng giữ 1 máy cuối cùng (cần Website đang chạy trên Apache) |
| `php cron.php` | Chạy các job nền một lần (xem mục 7) |

Tạo CSDL thủ công (nếu không muốn để chương trình tự tạo): trong phpMyAdmin tạo CSDL `minhtri_mobile` với bảng mã `utf8mb4_unicode_ci`, chọn CSDL đó, vào thẻ **Import** và nạp file `database/minhtri_mobile.sql`. Nạp lại file này lần nữa sẽ đưa CSDL về dữ liệu mẫu ban đầu.

## 2. Các địa chỉ chính

Dưới đây viết theo cách A; với cách B thay `http://localhost/minh-tri-mobile-php` bằng `http://localhost:8000`.

| Địa chỉ | Dành cho |
|---|---|
| http://localhost/minh-tri-mobile-php/ | Khách hàng: xem máy, đặt hàng, thanh toán QR, trả góp |
| http://localhost/minh-tri-mobile-php/track.html | Khách hàng: tra cứu, hủy đơn |
| http://localhost/minh-tri-mobile-php/warranty.html | Khách hàng: tra cứu bảo hành bằng IMEI hoặc số điện thoại (v1.9.0) |
| http://localhost/minh-tri-mobile-php/login.html | Đăng nhập chung cho khách hàng và nhân viên; khách tạo tài khoản (không bắt buộc); quên mật khẩu |
| http://localhost/minh-tri-mobile-php/login.html?demo | Như trên, có thêm ô "Điền nhanh tài khoản" nhân viên để demo (đường dẫn cũ `admin/login.html` tự chuyển về đây) |
| http://localhost/minh-tri-mobile-php/account.html | Khách hàng đã đăng nhập: đơn hàng của tôi, thông tin, đổi mật khẩu |
| http://localhost/minh-tri-mobile-php/admin/staff.html | Chủ cửa hàng: quản lý tài khoản nhân viên, duyệt yêu cầu quên mật khẩu, mã khôi phục |
| http://localhost/minh-tri-mobile-php/admin/revenue.html | Chủ cửa hàng: báo cáo doanh thu, xuất Excel (v1.9.0) |
| http://localhost/minh-tri-mobile-php/admin/warranty.html | Kho: nhận máy sửa chữa, cập nhật tiến độ (v1.9.0) |
| http://localhost/minh-tri-mobile-php/simulator.html | Trang giả lập POS, ngân hàng và hộp tin nhắn (chỉ dùng khi demo) |

Tài khoản mẫu:

| Vai trò | Tên đăng nhập | Mật khẩu | Thấy gì sau khi đăng nhập |
|---|---|---|---|
| Chủ cửa hàng (Super Admin) | admin | admin123 | Tất cả, kể cả giá nhập, lợi nhuận, nhật ký |
| Sale | sale1, sale2 | 123456 | Đơn hàng, tìm nguồn hàng, hồ sơ trả góp |
| Kho | kho1 | 123456 | Tìm nguồn hàng, đóng gói và giao vận |
| Thu ngân | thungan1 | 123456 | Thanh toán tại quầy, hoàn tiền |
| Marketing | mkt1 | 123456 | Nội dung sản phẩm |

Ở trang `login.html?demo`, ô "Điền nhanh tài khoản" liệt kê mọi tài khoản đang hoạt động; chọn một dòng là tên đăng nhập và mật khẩu được điền sẵn, chỉ còn bấm "Đăng nhập". Ô này chỉ dành cho bản demo: khi triển khai thật, đặt `ENABLE_QUICK_LOGIN` thành `false` trong `config.php` (ô tự ẩn) và đổi mật khẩu các tài khoản mẫu.

Mỗi thẻ (tab) của trình duyệt là một phiên đăng nhập riêng. Khi demo trên một máy, có thể mở sẵn ba thẻ, đăng nhập `sale1`, `kho1`, `thungan1` rồi chuyển qua lại giữa các thẻ; mở thẻ mới thì đăng nhập lại ở thẻ đó. Đóng thẻ là đăng xuất.

### Đăng nhập chung và lấy lại mật khẩu (bổ sung ở v1.7.0)

Khách và nhân viên đăng nhập ở cùng một trang `login.html`, ô "Số điện thoại hoặc tên đăng nhập". Máy chủ nhận ra loại tài khoản: số điện thoại 10 số là khách, còn lại là nhân viên (vì vậy tên đăng nhập nhân viên bắt buộc có chữ cái). Đăng nhập xong, khách về trang đang làm dở, nhân viên vào trang đầu của vai trò. Website không còn đường dẫn nào tới trang quản trị.

- **Sai thông tin:** khách hay nhân viên, sai tài khoản hay sai mật khẩu đều báo một câu "Sai thông tin đăng nhập", không cho biết tài khoản nào có thật.
- **Khóa tạm:** sai 5 lần liên tiếp thì tài khoản đó bị khóa 15 phút (kể cả nhập đúng mật khẩu), có ghi nhật ký `LOGIN_LOCKED`.
- **Khách quên mật khẩu:** bấm "Quên mật khẩu?", nhập số điện thoại, nhận OTP qua SMS (xem ở trang giả lập), đặt mật khẩu mới là đăng nhập luôn. OTP hiệu lực 5 phút, nhập sai 5 lần thì hủy; mỗi số nhận tối đa 5 mã mỗi ngày, cách nhau ít nhất 1 phút. Số có hay không có tài khoản đều nhận cùng một câu trả lời.
- **Nhân viên quên mật khẩu:** nhập tên đăng nhập để gửi yêu cầu. Chủ cửa hàng thấy yêu cầu ở trang Nhân viên, xác nhận đúng người (gặp trực tiếp hoặc gọi điện) rồi bấm duyệt: hệ thống cấp mật khẩu tạm 10 ký tự, chỉ hiện cho Chủ cửa hàng một lần. Nhân viên đăng nhập bằng mật khẩu tạm thì bị đưa tới trang "Đặt mật khẩu mới" và chưa làm được việc gì khác cho tới khi đổi xong. Yêu cầu và mật khẩu tạm hết hạn sau 24 giờ; mỗi tài khoản chỉ có một yêu cầu đang chờ; Chủ cửa hàng không tự duyệt yêu cầu của mình.
- **Chủ cửa hàng quên mật khẩu:** nhờ một Chủ cửa hàng khác duyệt như trên, hoặc dùng mã khôi phục. Mã khôi phục tạo ở cuối trang Nhân viên (8 mã, mỗi mã dùng một lần, chỉ hiện lúc tạo, CSDL chỉ lưu bản băm). Trang Nhân viên nhắc khi cửa hàng chỉ có một Chủ cửa hàng. Cách cuối cùng khi mất cả mã: mở phpMyAdmin, chọn CSDL, thẻ SQL, chạy lệnh dưới đây (thay `admin` bằng tên đăng nhập). Mật khẩu trở về `admin123` dưới dạng mật khẩu tạm, đăng nhập xong phải đặt mật khẩu mới ngay:

  ```sql
  UPDATE staff_user SET password_hash = '$2y$10$Ziqb/u9HjPMZ3qpxQ2Dvm..MzsqYzKfy8Fk7QOq85Hc2EwboE.yQG',
    must_change_password = 1, temp_expires_at = NULL, password_changed_at = UTC_TIMESTAMP(), active = 1
  WHERE username = 'admin';
  DELETE FROM login_attempt WHERE account = 'admin';
  ```
- **Đặt lại mật khẩu ở trang Nhân viên** (nút "Đặt lại mật khẩu") từ v1.7.0 cũng là mật khẩu tạm: nhân viên phải đổi ở lần đăng nhập tới.
- **Đổi mật khẩu:** nhân viên có liên kết "Đổi mật khẩu" trên đầu trang quản trị. Đổi hoặc đặt lại mật khẩu (khách hay nhân viên) thì mọi máy khác đang đăng nhập tài khoản đó bị đăng xuất.
- Trang quản trị có thẻ `noindex`, và `public/robots.txt` báo máy tìm kiếm bỏ qua `/admin/`.
- API cũ `POST /auth/login` và `POST /customers/login` vẫn dùng được và cũng có khóa tạm.

### Thêm, xóa, ngừng kinh doanh sản phẩm (bổ sung ở v1.3.0)

Trang "Sản phẩm" của Chủ cửa hàng (`admin`) có thêm:

- Nút **Thêm sản phẩm**: nhập hãng, dòng máy, mô tả, thông số, link ảnh và một hoặc nhiều phiên bản (mã SKU, dung lượng, màu, tình trạng, % pin với máy Likenew, giá bán, giá nhập, tồn kho ban đầu). Mã SKU phải trùng mã trên POS; giá bán và tồn kho nhập lúc này là số ban đầu, sau đó POS tự cập nhật qua Webhook.
- **Thêm phiên bản** cho sản phẩm đã có (ví dụ thêm màu mới), và nút **Xóa** ở phiên bản chưa từng bán.
- Nút **Sửa** ở từng phiên bản (từ v1.8.0): sửa dung lượng, màu, tình trạng, % pin, giá bán, giá nhập, tồn kho. Mã SKU không đổi được; đơn đã đặt giữ giá đã chốt; tồn kho không sửa xuống dưới số máy đang giữ cho đơn.
- **Xóa sản phẩm**: chỉ hiện với sản phẩm chưa từng có đơn hàng, giữ hàng, yêu cầu tìm hàng hay hồ sơ trả góp (ví dụ thêm nhầm).
- **Ngừng kinh doanh**: dùng cho máy cũ đã ngừng sản xuất. Sản phẩm bị gỡ khỏi Website, khách không đặt mua, không gửi yêu cầu tìm hàng hay hồ sơ trả góp mới được; đơn và hồ sơ đã có vẫn xử lý và tra cứu bình thường, Thu ngân vẫn bán được máy còn tồn tại quầy. Nút **Kinh doanh lại** mở bán trở lại.

Phân quyền: chỉ Chủ cửa hàng thêm, xóa, ngừng kinh doanh (vì phải nhập giá nhập, dữ liệu chỉ Chủ cửa hàng được xem theo BR06). Marketing vẫn sửa nội dung và ẩn/hiện như trước, nhưng không mở bán lại được sản phẩm đã ngừng kinh doanh. Sale, Kho, Thu ngân chỉ xem. Mọi thao tác được ghi nhật ký (`PRODUCT_CREATE`, `VARIANT_CREATE`, `VARIANT_UPDATE`, `VARIANT_DELETE`, `PRODUCT_DELETE`, `PRODUCT_DISCONTINUE`, `PRODUCT_RESUME`).

### Ảnh tải lên, thông số chia nhóm, cam kết (bổ sung ở v1.4.0)

- Khi thêm sản phẩm hoặc ở mục "Sửa nội dung hiển thị", chọn ảnh từ máy để tải lên (tối đa 8 ảnh JPG, PNG, WebP). Ảnh đầu tiên là ảnh chính; có nút "Đặt làm ảnh chính" và "Xóa". Trang sản phẩm của khách hiện ảnh lớn kèm hàng ảnh nhỏ.
- Thông số nhập theo 6 nhóm, mỗi dòng dạng "Tên: giá trị"; khách bấm vào từng nhóm để mở.
- Ô "Cam kết" (mỗi dòng một ý) hiện ngay dưới hình sản phẩm; để trống thì dùng cam kết chung của cửa hàng.
- Ảnh lưu ở `public/uploads/products/`. Trên XAMPP và host, thư mục `public` phải cho PHP ghi (mặc định là được).

### Quản lý nhân viên (bổ sung ở v1.2.0)

Chủ cửa hàng (`admin`) có thêm mục "Nhân viên" trên menu: tạo tài khoản cho nhân viên mới, đổi vai trò, đặt lại mật khẩu, khóa và mở khóa. Danh sách sắp xếp được theo ngày thêm (mới nhất hoặc lâu nhất trước) hoặc theo vai trò (từ v1.7.2). Mọi thao tác được ghi vào nhật ký (xem ở trang Tổng quan); nhật ký không ghi mật khẩu.

- Khóa tài khoản và đổi vai trò có hiệu lực ngay, kể cả khi nhân viên đó đang đăng nhập: máy chủ đọc lại tài khoản từ CSDL ở mỗi yêu cầu.
- Không có xóa hẳn tài khoản, vì tên nhân viên còn nằm trong lịch sử đơn hàng và nhật ký. Nhân viên nghỉ việc thì khóa tài khoản.
- Chủ cửa hàng không tự khóa và không tự đổi vai trò của mình; hệ thống luôn giữ ít nhất một Chủ cửa hàng đang hoạt động.
- Mọi nhân viên đang hoạt động đều có trong ô "Điền nhanh tài khoản" của trang đăng nhập. Mật khẩu được điền sẵn nếu trình duyệt đó đã biết: tài khoản mẫu, tài khoản vừa tạo hoặc vừa đặt lại mật khẩu ở trang này, và tài khoản đã đăng nhập thành công một lần. Tài khoản chưa biết mật khẩu có ghi "(tự nhập mật khẩu)". Mật khẩu chỉ được nhớ trong `localStorage` của trình duyệt; máy chủ chỉ lưu mật khẩu đã băm và chỉ cho trang đăng nhập biết tên đăng nhập, vai trò.

### Tài khoản khách hàng (bổ sung ở v1.1.0)

Tài khoản khách là tùy chọn: không đăng nhập vẫn đặt hàng và tra cứu đơn bằng OTP như trước. Nút "Đăng nhập" ở thanh đầu trang mở `login.html`, ở đó có thẻ "Tạo tài khoản" (họ tên, số điện thoại, mật khẩu từ 6 ký tự). Khi đã đăng nhập:

- Giỏ hàng tự điền họ tên, số điện thoại và địa chỉ mặc định.
- Đơn đặt lúc đang đăng nhập nằm trong "Đơn hàng của tôi" (`account.html`): xem tiến trình và hủy đơn không cần mã OTP.
- Đơn đặt lúc chưa đăng nhập, đơn tạo tại quầy và đơn tạo từ yêu cầu tìm nguồn hàng không nằm trong danh sách này; xem các đơn đó ở trang tra cứu bằng OTP.

Chưa có dữ liệu mẫu cho tài khoản khách: tự tạo một tài khoản khi demo. Số điện thoại chưa được xác minh bằng OTP khi đăng ký, vì vậy danh sách đơn chỉ lấy theo tài khoản đã đặt đơn chứ không lấy theo số điện thoại.

## 3. Kịch bản demo theo Sprint

Mở sẵn 3 tab: Website, trang quản trị và trang giả lập.

**Sprint 1 – Danh mục, đồng bộ POS, phân quyền**
1. Trang chủ: lọc theo hãng, giá, dung lượng, tình trạng. Mở iPhone 15 Pro Max, bấm các phiên bản để thấy giá và màu đổi theo (US1.1).
2. Trang giả lập → "Phần mềm POS": gõ tên máy, dung lượng hoặc màu để xem giá và số lượng; nhân viên không sửa được. Việc Website nhận giá, tồn kho từ POS qua Webhook (US1.2) xem ở kết quả `php tests/test_ac.php`, các dòng AC1.2.1, AC1.2.2.
3. Đăng nhập `sale1` → Sản phẩm: không có cột giá nhập. Đăng nhập `admin`: có giá nhập và lợi nhuận gộp (US6.1).
4. Đăng nhập `mkt1` → Sản phẩm → "Sửa nội dung hiển thị" (US1.4).

**Sprint 2 – Đặt hàng, thanh toán QR, thông báo, tìm nguồn hàng, tra cứu đơn**
1. Mua một máy, chọn "Giao ngoại thành / đi tỉnh": hệ thống tự tính cọc 5% và yêu cầu tích đồng ý quy định đồng kiểm (US3.1).
2. Ở trang mã QR, sang trang giả lập → "Ngân hàng" → "Chuyển khoản". Trang thanh toán tự chuyển sang "Đặt cọc thành công" (US3.2). Thử "Gửi lặp giao dịch vừa rồi" (không ghi trùng) hoặc sửa số tiền để thấy "Thanh toán lệch".
3. Cột "Tin nhắn đã gửi" có thông báo ĐƠN MỚI. Đăng nhập `sale1` → Đơn hàng → "Nhận xử lý đơn" → "Đã gọi xác nhận"; đăng nhập `sale2` ở một thẻ khác sẽ không nhận được cùng đơn (US5.1).
4. Đăng nhập `admin` → Sản phẩm, sửa tồn kho một biến thể về 0 (hoặc mở iPhone 15 Xanh lá): nút mua đổi thành "Yêu cầu tìm nguồn hàng nhanh". Gửi yêu cầu rồi đăng nhập `kho1` → Tìm nguồn hàng để trả kết quả (US1.3).
5. Trang Tra cứu đơn hàng: nhập SĐT đặt hàng, lấy OTP ở cột tin nhắn của trang giả lập, xem tiến trình và hủy đơn (US3.4).

**Sprint 3 – Trả góp, thu ngân, đóng gói**
1. Trang sản phẩm → "Ước tính trả góp": đổi mức trả trước, kỳ hạn; xem tab thẻ tín dụng (US2.1, US2.2). Bấm "Đăng ký" để gửi hồ sơ (US2.3).
2. Đăng nhập `sale1` → Hồ sơ trả góp → "Đã duyệt": hệ thống tạo đơn, giữ máy và nhắn khách.
3. Đăng nhập `thungan1` → nhập SĐT khách: hóa đơn tự trừ tiền cọc và khoản giải ngân. Thu phần còn lại bằng tiền mặt, thẻ hoặc QR, nhập IMEI 15 số rồi "Hoàn tất" (US3.3). Với đơn khách tự đặt trên Website, nút "Hoàn tất" dùng được sau khi Sale đã bấm "Đã gọi xác nhận".
4. Đơn đi tỉnh đã được Sale gọi xác nhận: đăng nhập `kho1` → Đóng gói, giao vận → nhập IMEI, link video, mã vận đơn (US5.2 cơ bản).
5. Đăng nhập `admin` → Tổng quan: lợi nhuận gộp, lịch sử đồng bộ POS, nhật ký thao tác.

**Bổ sung v1.9.0 – Hoàn hàng, bảo hành, doanh thu, vận hành**
1. Đơn đi tỉnh đang giao mà khách không nhận: đăng nhập `sale1` → Đơn hàng → "Hoàn hàng". Hộp thoại báo trước số tiền hoàn sau khi trừ phí vận chuyển hai chiều; máy được cộng lại vào tồn kho, Thu ngân có yêu cầu hoàn tiền (BR08).
2. Trang Tra cứu bảo hành: nhập IMEI của máy vừa bán tại quầy. Đăng nhập `kho1` → Bảo hành → lập phiếu sửa chữa, chuyển từng bước; khách tra lại thấy tiến độ, xong thì có tin nhắn (US5.3).
3. Đăng nhập `admin` → Doanh thu: chọn khoảng thời gian, xem biểu đồ, bấm "Xuất Excel" (US6.2).
4. `admin` → Tổng quan → Vận hành hệ thống: phiên bản, bản sao lưu mỗi ngày, nhật ký hệ thống, các việc cần xử lý trước khi bán thật.

## 4. Cấu trúc thư mục

```
config.php             Cấu hình: kết nối MySQL, khóa bí mật, tỉ lệ cọc, các mốc SLA
.htaccess              Apache: chuyển mọi yêu cầu vào thư mục public/
index.php              Trang hướng dẫn, chỉ hiện khi Apache chưa bật .htaccess
server.php             Dùng cho "php -S": giao /api/v1/... cho public/api/index.php
cron.php               Chạy job nền bằng dòng lệnh (tùy chọn)
database/
  minhtri_mobile.sql   Câu lệnh tạo 26 bảng và dữ liệu mẫu (tài khoản, sản phẩm, lãi suất)
  reset.php            Tạo lại CSDL
  restore.php          Phục hồi CSDL từ bản sao lưu (v1.9.0)
backup/                Bản sao lưu CSDL, chương trình tự tạo (không đưa lên GitHub, không mở được từ trình duyệt)
lib/                   Phần khung dùng chung
  helpers.php          Hàm nhỏ: config(), AppError, thời gian, kiểm tra SĐT/IMEI
  db.php               Kết nối PDO, tự tạo CSDL lần đầu, tự nâng cấp CSDL của bản cũ, các hàm db_one/db_all/db_run, transaction
  router.php           Hàm route() khai báo API và dispatch() tìm API khớp với yêu cầu
  auth.php             JWT và phân quyền theo vai trò (RBAC) - hàm auth(); từ chối tài khoản đã bị khóa
  bootstrap.php        Nạp các file trên và thư mục services/
services/              Nghiệp vụ dùng chung
  stock.php            Tồn khả dụng (ATP), khóa dòng và giữ hàng, xuất kho
  order_status.php     Máy trạng thái đơn hàng (BR11)
  order_service.php    Tính tiền, tạo đơn, tạo mã QR, hủy đơn, hoàn hàng, kiểm tra IMEI
  order_otp.php        Mã OTP tra cứu đơn và bảo hành: gửi, kiểm tra, giới hạn số lần (v1.9.0)
  security.php         Chữ ký Webhook HMAC-SHA256, mã hóa CCCD AES-256
  sourcing.php         Voucher đền bù, đóng yêu cầu tìm hàng
  jobs.php             Job nền: hết hạn QR, nhắc SLA, hết hạn tìm hàng, sao lưu mỗi ngày
  backup.php           Sao lưu CSDL ra tệp .sql, giữ 7 bản gần nhất (v1.9.0)
  log.php              Thông báo (giả lập), nhật ký thao tác, nhật ký hệ thống, lịch sử đồng bộ
  login_security.php   Khóa tạm khi nhập sai nhiều lần, mật khẩu tạm, mã khôi phục (v1.7.0)
  customer.php         Tài khoản khách hàng: token của khách, kiểm tra đơn thuộc tài khoản (bổ sung v1.1.0)
  product.php          Cột ngừng kinh doanh, kiểm tra máy đã từng bán, chặn đặt mua sản phẩm đã gỡ (bổ sung v1.3.0)
routes/                API chia theo Epic, mỗi User Story một file (xem bảng dưới)
  epic1_san_pham/      Epic 1: sản phẩm, đồng bộ kho - giá, tìm nguồn hàng, nội dung
  epic2_tra_gop/       Epic 2: ước tính trả góp, hồ sơ gửi Tổ chức tín dụng
  epic3_dat_hang/      Epic 3: đặt hàng, thanh toán QR, thu ngân tại quầy, tra cứu/hủy đơn
  epic5_xu_ly_don/     Epic 5: Sale nhận xử lý đơn, Kho đóng gói và giao vận, hoàn hàng, bảo hành
  epic6_phan_quyen/    Epic 6: đăng nhập, phân quyền, báo cáo lợi nhuận và doanh thu, nhật ký
  bo_sung/             Chức năng bổ sung ngoài 6 Epic: tài khoản khách hàng (v1.1.0), quản lý nhân viên (v1.2.0),
                       quản lý sản phẩm (v1.3.0), đăng nhập chung và lấy lại mật khẩu (v1.7.0), vận hành (v1.9.0)
  simulator.php        Tra giá, tồn kho như trên POS; giả lập ngân hàng (công cụ demo, không thuộc Epic nào)
public/                Thư mục duy nhất trình duyệt truy cập được
  .htaccess            Apache: giao api/v1/... cho api/index.php
  api/index.php        Điểm vào của mọi API: nạp route, chạy job, trả JSON, xử lý lỗi chung
  index, product, cart, payment, track, warranty .html     Website bán hàng
  login.html, account.html                       Đăng nhập chung, tạo tài khoản khách, quên mật khẩu; đơn hàng của tôi
  robots.txt                                     Báo máy tìm kiếm bỏ qua trang quản trị
  admin/*.html                                   Trang quản trị theo vai trò
  simulator.html                                 Trang giả lập
  js/common.js, js/admin.js                      JavaScript dùng chung của giao diện
  js/qrcode.min.js                               Thư viện vẽ mã QR (bên thứ ba, giấy phép MIT, kèm file LICENSE)
  fonts/                                         Phông Be Vietnam Pro (giấy phép SIL OFL 1.1, kèm file LICENSE)
tests/
  test_unit.php        Kiểm thử đơn vị: từng hàm nhỏ, phân vùng tương đương và giá trị biên (v1.9.0)
  test_ac.php          Kiểm thử hệ thống qua API theo Acceptance Criteria
  test_dong_thoi.php   Thử nhiều khách cùng giữ một máy (NFR04)
```

| Epic | File trong `routes/` | User Story | API chính |
|---|---|---|---|
| 1 | `epic1_san_pham/us1_1_xem_san_pham.php` | US1.1 | `GET /products`, `GET /products/:id`, `GET /products/:id/variants/:sku` |
| 1 | `epic1_san_pham/us1_2_dong_bo_pos.php` | US1.2 | `POST /webhooks/pos`, `GET /admin/sync-logs` |
| 1 | `epic1_san_pham/us1_3_tim_nguon_hang.php` | US1.3 | `POST /sourcing-requests`, `PATCH /sourcing-requests/:id` |
| 1 | `epic1_san_pham/us1_4_noi_dung.php` | US1.4 | `PUT /admin/products/:id/content` |
| 2 | `epic2_tra_gop/us2_1_uoc_tinh.php` | US2.1, US2.2 | `POST /installments/estimate`, `PUT /admin/creditor-rates/:id` |
| 2 | `epic2_tra_gop/us2_3_ho_so.php` | US2.3 | `POST /installments/applications`, `PATCH /installments/applications/:id` |
| 3 | `epic3_dat_hang/us3_1_dat_hang.php` | US3.1 | `POST /orders/quote`, `POST /orders` |
| 3 | `epic3_dat_hang/us3_2_thanh_toan_qr.php` | US3.2 | `POST /orders/:id/payments/qr`, `POST /webhooks/bank`, `POST /cashier/payments/:id/confirm` |
| 3 | `epic3_dat_hang/us3_3_thu_ngan.php` | US3.3 | `GET /cashier/orders`, `POST /orders/:id/payments`, `POST /cashier/orders/:id/complete` |
| 3 | `epic3_dat_hang/us3_4_tra_cuu_huy_don.php` | US3.4 | `GET /orders/track`, `POST /orders/:id/cancel`, `POST /cashier/refunds/:id/done` |
| 5 | `epic5_xu_ly_don/us5_1_nhan_don.php` | US5.1 | `GET /admin/orders`, `POST /orders/:id/claim`, `POST /orders/:id/called` |
| 5 | `epic5_xu_ly_don/us5_2_giao_van.php` | US5.2 | `POST /orders/:id/shipments`, `POST /orders/:id/delivered`, `POST /orders/:id/returned` (v1.9.0) |
| 5 | `epic5_xu_ly_don/us5_3_bao_hanh.php` | US5.3 | `GET /warranty`, `GET /admin/repairs`, `POST /admin/repairs`, `PATCH /admin/repairs/:id` |
| 6 | `epic6_phan_quyen/us6_1_phan_quyen.php` | US6.1 | `POST /auth/login`, `GET /admin/products`, `GET /admin/reports/profit`, `GET /admin/audit-logs` |
| 6 | `epic6_phan_quyen/us6_2_doanh_thu.php` | US6.2 | `GET /admin/reports/revenue` |
| - | `bo_sung/tai_khoan_khach.php` | bổ sung v1.1.0 | `POST /customers/register`, `POST /customers/login`, `GET /customers/me`, `GET /customers/me/orders`, `POST /customers/me/orders/:code/cancel` |
| - | `bo_sung/quan_ly_nhan_vien.php` | bổ sung v1.2.0 | `GET /admin/staff`, `POST /admin/staff`, `PATCH /admin/staff/:id` |
| - | `bo_sung/quan_ly_san_pham.php` | bổ sung v1.3.0 | `POST /admin/products`, `POST /admin/products/:id/variants`, `PUT /admin/products/:id/variants/:sku` (v1.8.0), `DELETE /admin/products/:id/variants/:sku`, `DELETE /admin/products/:id`, `PATCH /admin/products/:id/status` |
| - | `bo_sung/dang_nhap.php` | bổ sung v1.7.0 | `POST /auth/login-any`, `POST /customers/password/otp`, `POST /customers/password/reset`, `POST /auth/forgot`, `GET /admin/password-requests`, `POST /admin/password-requests/:id/approve`, `POST /admin/password-requests/:id/reject`, `POST /auth/change-password`, `GET/POST /admin/recovery-codes`, `POST /auth/recover` |
| - | `bo_sung/van_hanh.php` | bổ sung v1.9.0 | `GET /health`, `GET /admin/system`, `POST /admin/backups`, `GET /admin/backups/:file` |
| - | `simulator.php` | công cụ demo | `GET /sim/state`, `GET /sim/messages`, `POST /sim/bank` |

Epic 4 (khuyến mãi, Pre-order) và story US2.4 (thu cũ đổi mới) thuộc Phase 2, chưa làm nên chưa có file. Thư mục `services/` chứa nghiệp vụ mà nhiều Epic cùng dùng (tồn kho, tạo đơn, máy trạng thái, thông báo) nên không chia theo Epic.

Mọi API có tiền tố `/api/v1`. Lỗi trả về theo một định dạng: `{"error": {"code": "STOCK_UNAVAILABLE", "message": "..."}}`.

Đường đi của một yêu cầu: trình duyệt gọi `/api/v1/orders` → `.htaccess` (hoặc `server.php`) chuyển tới `public/api/index.php` → `dispatch()` tìm hàm đã khai báo bằng `route('POST', '/orders', ...)` trong `routes/epic3_dat_hang/us3_1_dat_hang.php` → hàm này gọi các hàm trong `services/` → kết quả trả về được đổi thành JSON.

## 5. Phần giả lập

| Hệ thống thật | Trong đồ án | Thay bằng hệ thống thật như thế nào |
|---|---|---|
| Phần mềm POS | Trang giả lập chỉ để tìm máy, xem giá và tồn kho. `POST /webhooks/pos` đã làm xong, được `tests/test_ac.php` gọi thử bằng gói tin có chữ ký | Cấu hình POS gọi `POST /api/v1/webhooks/pos` với cùng khóa bí mật |
| Ngân hàng / VietQR | Mã QR mô phỏng; trang giả lập đưa gói tin vào hàm xử lý của `POST /webhooks/bank` | Đăng ký dịch vụ báo biến động số dư gọi `POST /api/v1/webhooks/bank`, sinh mã VietQR chuẩn Napas |
| Telegram, Zalo, SMS, Email | Hàm `notify()` ghi vào bảng `message_log`, xem ở trang giả lập | Sửa một hàm `notify()` trong `services/log.php` để gọi API của từng kênh |
| Tổ chức tín dụng | Sale cập nhật kết quả thẩm định thay cho TCTD | Thêm API/Email nhận kết quả từ TCTD |

Hai địa chỉ Webhook là API thật, gọi được từ bên ngoài bằng gói tin có chữ ký (4 phép kiểm ở nhóm "BỔ SUNG" của `tests/test_ac.php` làm đúng việc này).
Tắt trang giả lập khi triển khai thật: đặt biến môi trường `ENABLE_SIMULATOR=false`.

## 6. Những điểm đơn giản hóa so với thiết kế ở Bước 3

- Chạy trên một máy chủ Apache + MySQL, chưa có load balancer; job nền chạy kèm theo yêu cầu (mục 7) thay cho Redis Queue.
- JWT thời hạn 8 giờ, chưa có refresh token; vai trò lưu thẳng trong bảng `staff_user` (chưa có bảng `role`, `permission`).
- Thông tin khách hàng lưu trong đơn hàng; danh mục là cột hãng và dòng máy của sản phẩm. Tài khoản khách hàng (bảng `customer_account`, từ v1.1.0) là tùy chọn và chưa xác minh số điện thoại bằng OTP khi đăng ký.
- Có giới hạn số lần (mã 429) cho đăng nhập, OTP lấy lại mật khẩu (v1.7.0), OTP tra cứu đơn và yêu cầu tìm hàng (v1.9.0). Các API công khai khác chưa giới hạn tần suất gọi.
- Trả góp thẻ tín dụng: có bảng tính và ghi mã chuẩn chi khi quẹt thẻ tại quầy; chưa có cổng thanh toán thẻ trực tuyến (FR24, FR25).
- Chưa có nút "Đồng bộ cưỡng bức" (FR10) vì không có API của POS thật để kéo dữ liệu.
- Giao vận: nhập mã vận đơn thủ công; chưa gọi API GHTK/Viettel Post, phí vận chuyển là bảng phí cố định. Hoàn hàng do Sale xác nhận bằng tay khi máy đã về cửa hàng (v1.9.0).
- Bảo hành: chỉ có gói tiêu chuẩn 12 tháng, chưa có gói VIP 1 đổi 1. Phiếu sửa chữa do Kho nhập trên Website, chưa đồng bộ từ POS. Điều khoản bảo hành ở trang tra cứu là nội dung mẫu.
- Các tính năng Phase 2 chưa làm: Trade-in (US2.4), Pre-order (US4.1), Flash Sale/Cross-sell (US4.2), kết nối đơn vị vận chuyển (FR71, FR73).

## 7. Ghi chú kỹ thuật

| Nội dung | Cách làm trong mã nguồn |
|---|---|
| Cơ sở dữ liệu | MySQL/MariaDB, 26 bảng InnoDB, các bảng nghiệp vụ chính nối với nhau bằng khóa ngoại. CSDL tạo từ bản cũ được tự thêm cột và bảng còn thiếu (`upgrade_database()` trong `lib/db.php`). Tiền là số nguyên VNĐ; thời gian lưu kiểu `DATETIME` theo giờ UTC, khi trả về trình duyệt được đổi sang chuẩn ISO 8601 |
| Nhiều yêu cầu cùng lúc | Apache xử lý nhiều yêu cầu song song, nên các thao tác ghi nhiều bước chạy trong transaction và khóa dòng bằng `SELECT ... FOR UPDATE`: khóa mẫu máy khi giữ hàng (`services/stock.php`), khóa đơn hàng khi đổi trạng thái hoặc ghi khoản thu (hàm `get_order($id, true)`) |
| Job nền | PHP không có tiến trình chạy thường trực. Đầu mỗi yêu cầu API, hệ thống xem đã đến chu kỳ (10 giây) chưa rồi chạy job (`services/jobs.php`). Khi không có ai truy cập thì job không chạy; muốn chạy đều thì đặt lịch `php cron.php` mỗi phút bằng Task Scheduler |
| Mã QR | Máy chủ trả về nội dung mã ở trường `qr_text`, trình duyệt vẽ thành hình bằng `js/qrcode.min.js` (không cần extension vẽ ảnh của PHP) |
| OTP tra cứu đơn, bảo hành | Lưu ở 2 cột `otp_code`, `otp_expires_at` của bảng `customer_order`, hiệu lực 5 phút; sai 5 lần thì khóa 15 phút, mỗi số nhận tối đa 5 mã trong 15 phút (`services/order_otp.php`) |
| Lợi nhuận gộp | Giá nhập được chốt vào từng máy lúc xuất kho (`order_item.cost_price`), nên sửa giá nhập về sau không làm đổi lợi nhuận của đơn đã bán |
| Doanh thu theo ngày | Tính theo `payment.paid_at` (lúc tiền được xác nhận), ngày theo giờ Việt Nam |
| Trang giả lập ngân hàng | Gọi thẳng hàm xử lý Webhook với gói tin đã ký, vì máy chủ `php -S` mỗi lúc chỉ phục vụ một yêu cầu nên không tự gọi HTTP vào chính nó được |
| Đăng nhập | JWT chuẩn HS256 tự viết bằng `hash_hmac` (`lib/auth.php`); mật khẩu dùng `password_hash`/`password_verify` có sẵn của PHP |

## 8. Gặp lỗi khi cài đặt

| Hiện tượng | Nguyên nhân và cách xử lý |
|---|---|
| Mở `http://localhost/minh-tri-mobile-php/` thấy trang "Apache chưa áp dụng file .htaccess" hoặc danh sách file | Apache chưa bật `mod_rewrite` hoặc đang để `AllowOverride None`. Làm theo 4 bước ghi trên trang đó (sửa `C:\xampp\apache\conf\httpd.conf` rồi khởi động lại Apache), hoặc dùng cách B |
| Trang hiện nhưng báo "Không kết nối được MySQL" | MySQL chưa Start trong XAMPP, hoặc tài khoản/mật khẩu/cổng trong `config.php` chưa đúng |
| Báo "PHP chưa bật extension pdo_mysql / openssl" | Mở `C:\xampp\php\php.ini`, bỏ dấu `;` trước dòng `extension=pdo_mysql` (hoặc `extension=openssl`), khởi động lại Apache |
| Báo "Website cần PHP 7.4 trở lên" | Cài bản XAMPP mới hơn |
| Dữ liệu bị thiếu hoặc muốn làm lại từ đầu | Chạy `php database/reset.php`, hoặc Import lại file `database/minhtri_mobile.sql` trong phpMyAdmin (toàn bộ dữ liệu cũ bị xóa) |
| `php tests/test_ac.php` báo cần extension curl | Bỏ dấu `;` trước dòng `extension=curl` trong `php.ini` |
| Kiểm thử báo máy chủ thử nghiệm không khởi động được | Cổng 8999 đang bị chương trình khác dùng, hoặc MySQL chưa chạy. Xem thêm file `mtm-test-server.log` trong thư mục tạm của máy |

Khi trình duyệt chỉ báo "Lỗi hệ thống", Chủ cửa hàng xem chi tiết ở Tổng quan → Vận hành hệ thống → Nhật ký hệ thống. Nếu MySQL hỏng nên không mở được trang đó, xem file log của PHP hoặc Apache (với XAMPP thường là `C:\xampp\php\logs\php_error_log` hoặc `C:\xampp\apache\logs\error.log`).

## 9. Làm việc nhóm trên GitHub và tự động deploy

Mỗi thành viên làm trên nhánh riêng, mở Pull Request vào `main`, chờ kiểm thử xanh và một bạn khác xem rồi mới gộp.
Kiểm thử và deploy tự động ở `.github/workflows/kiem-thu-va-deploy.yml`:

| Khi nào | GitHub làm gì |
|---|---|
| Có Pull Request vào `main` | Kiểm tra cú pháp PHP, chạy kiểm thử đơn vị và kiểm thử qua API trên MySQL 8 tạm; PR hiện dấu xanh hoặc đỏ |
| Code vào `main` (gộp PR) | Chạy lại kiểm thử; đạt thì tải các tệp đã đổi lên `/htdocs` của InfinityFree qua FTP |
| Bấm "Run workflow" ở thẻ Actions | Kiểm thử và deploy lại bằng tay |

Khi deploy, `config.php`, `tests/`, các tệp `.md`, `cron.php`, `server.php`, `database/reset.php`, `database/restore.php`, bản sao lưu và ảnh đã tải lên
không bị đưa lên hay ghi đè. CSDL trên host tự nâng cấp ở lần mở web đầu tiên sau deploy.

Cài đặt một lần (chủ kho làm):

1. Tạo kho **Public** trên GitHub, đẩy mã nguồn lên nhánh `main`. Với tài khoản GitHub miễn phí, biểu đồ đóng góp từng thành viên (Insights) và khóa nhánh chỉ có ở kho Public; kho Private cần GitHub Pro (sinh viên được miễn phí qua GitHub Student Developer Pack). Kho Public vẫn an toàn vì mật khẩu host chỉ nằm trong Secrets và trên host.
2. Settings > Secrets and variables > Actions: thêm `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD` (lấy ở mục FTP Details của tài khoản InfinityFree).
3. Settings > Collaborators: mời các thành viên (quyền Write).
4. Settings > Branches > Add branch ruleset cho `main`: bật "Require a pull request before merging" (1 người duyệt)
   và "Require status checks to pass" (chọn "Kiểm thử").
5. Đưa Product Backlog lên thành Issue: `C:\xampp\php\php.exe scripts\tao_backlog_github.php ten-tai-khoan/ten-kho` (xem phần đầu tệp script), rồi tạo bảng Project từ các Issue đó.

## 10. Vận hành: theo dõi, sao lưu, phục hồi, quay lại bản cũ

**Theo dõi**

- `GET /api/v1/health` trả `{"status":"ok", ...}` khi Website và MySQL còn chạy, mã 503 khi mất kết nối MySQL.
- Tổng quan → Vận hành hệ thống (chỉ Chủ cửa hàng): phiên bản, lần chạy tác vụ nền gần nhất, số lỗi trong 24 giờ, nhật ký hệ thống mức INFO, WARN, ERROR và các việc cần xử lý trước khi bán thật.

**Sao lưu**

- Mỗi ngày hệ thống tự sao lưu một bản vào thư mục `backup/` ở lần truy cập đầu tiên trong ngày và giữ 7 bản gần nhất. Trước khi cập nhật phiên bản mới, bấm "Sao lưu ngay".
- Bản trên host mất theo host, nên mỗi tuần tải một bản về máy. Tệp có số điện thoại của khách: không đưa lên GitHub, không gửi cho người ngoài.

**Phục hồi**

- Trên máy cá nhân: `php database/restore.php backup/<tệp>.sql`. Thêm tên một CSDL khác ở cuối để diễn tập mà không đụng dữ liệu đang chạy.
- Trên host: phpMyAdmin → chọn CSDL → Import tệp `.sql`. Dữ liệu hiện có được thay bằng dữ liệu trong tệp.

**Quay lại bản trước khi bản mới lỗi**

1. Trên GitHub, mở Pull Request vừa gộp và bấm **Revert** (hoặc chạy `git revert <mã commit>`) rồi gộp vào `main`: hệ thống tự kiểm thử và deploy lại mã cũ.
2. Các bản chỉ thêm cột và thêm bảng nên mã cũ chạy được với CSDL mới, không cần phục hồi CSDL. Chỉ phục hồi bản sao lưu khi dữ liệu bị sai.
