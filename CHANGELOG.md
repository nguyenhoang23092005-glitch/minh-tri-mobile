# Release Notes – Minh Trí Mobile

Phiên bản đặt theo SemVer (MAJOR.MINOR.PATCH), mỗi bản phát hành ứng với Increment của một Sprint.

## v1.9.1 – Sắp lại bố cục trang Thu ngân

- "Khách đến nhận máy" thành một thanh ngang ở đầu trang. Tìm thấy đơn thì hóa đơn mở ngay bên dưới.
- "Bán trực tiếp tại quầy" trải hết chiều rộng: bên trái chọn máy, bên phải nhập khách và tạo hóa đơn. Tên máy không còn bị xuống nhiều dòng.
- Thêm khung "Máy đã chọn" (tên, tình trạng, giá), cuộn danh sách đi chỗ khác vẫn thấy đang bán máy nào.

## v1.9.0 – Hoàn hàng, bảo hành, báo cáo doanh thu, vận hành; sửa các lỗi về tiền

**Chức năng mới**

- **Hoàn hàng (BR08, BR11):** đơn đang giao mà khách không nhận, Sale hoặc Chủ cửa hàng bấm "Hoàn hàng" ở trang Đơn hàng. Máy được cộng lại vào tồn kho, Thu ngân có yêu cầu hoàn tiền. Đơn đi tỉnh không do lỗi của cửa hàng bị trừ phí vận chuyển hai chiều; do lỗi của cửa hàng thì hoàn đủ. API: `POST /orders/:id/returned`.
- **Tra cứu bảo hành (US5.3, FR74–FR78):** trang `warranty.html`, tra bằng IMEI hoặc bằng số điện thoại kèm OTP. Trang quản trị "Bảo hành": Kho lập phiếu sửa chữa và chuyển từng bước, khách thấy tiến độ và nhận tin nhắn khi xong.
- **Báo cáo doanh thu (US6.2, FR84):** trang "Doanh thu" của Chủ cửa hàng: chọn khoảng thời gian, gộp theo ngày, tuần, tháng; doanh thu thực thu, còn phải thu, đã hoàn, số đơn hủy và hoàn hàng, theo kênh bán, theo cách thanh toán, máy bán chạy; xuất Excel.
- **Vận hành (NFR04, NFR06):** `GET /health`; tự sao lưu CSDL mỗi ngày, giữ 7 bản, tải về được; `php database/restore.php` để phục hồi; nhật ký hệ thống mức INFO, WARN, ERROR; trang Tổng quan nhắc các cấu hình chỉ hợp khi demo.

**Sửa lỗi**

- Lợi nhuận gộp của đơn đã bán bị tính lại theo giá nhập mới mỗi khi Chủ cửa hàng sửa giá nhập. Nay giá nhập được chốt vào từng máy lúc xuất kho; lợi nhuận cũng trừ phần giảm giá voucher.
- Thu ngân hiện mã QR rồi khách trả tiền mặt: mã QR cũ vẫn nhận được tiền nên có thể thu hai lần. Nay thu tiền mặt, quẹt thẻ hoặc TCTD giải ngân thì mã đang chờ hết hiệu lực.
- Duyệt được hồ sơ trả góp của đơn đã hủy, làm khoản giải ngân ghi vào đơn không còn hiệu lực. Nay báo lỗi 409; hủy đơn đã duyệt trả góp thì bỏ khoản giải ngân và báo TCTD dừng hồ sơ.
- Một IMEI bán được cho hai khách. Nay IMEI trùng bị từ chối, trừ máy của đơn hoàn hàng.
- Nhập sai OTP tra cứu đơn bao nhiêu lần cũng được. Nay sai 5 lần thì khóa 15 phút (thiết kế UC11), mỗi số nhận tối đa 5 mã trong 15 phút; mỗi số gửi tối đa 5 yêu cầu tìm hàng trong 24 giờ (R10).
- Biểu mẫu trả góp gửi số CCCD cho công ty tài chính mà chưa hỏi khách. Nay khách phải tích đồng ý, máy chủ cũng kiểm tra (R07).
- Hạn bảo hành đếm theo ngày UTC nên máy giao trước 7 giờ sáng bị thiếu một ngày. Nay đếm theo ngày của Việt Nam.
- Import lại `minhtri_mobile.sql` lần thứ hai báo lỗi "Table 'product_image' already exists".
- Lỗi khi không ghi được tệp ảnh hoặc tạo thư mục chỉ hiện "Lỗi hệ thống"; nay hiện đúng câu hướng dẫn.

**Cải tiến**

- Trang giả lập, phần "Phần mềm POS": bỏ chức năng đổi giá và tồn kho (trước đây ai mở trang cũng đổi được), bỏ API `POST /sim/pos`. Nay chỉ tìm máy theo tên, dung lượng, màu, mã SKU để xem giá và số lượng. Giá và tồn kho do Chủ cửa hàng sửa ở trang Sản phẩm. Webhook có chữ ký `POST /webhooks/pos` giữ nguyên để nối POS thật.
- Danh sách đơn hàng: 200 đơn cần hơn 1.000 câu truy vấn, nay còn 3 câu.
- Mã OTP tách riêng `services/order_otp.php`; phần chung của hủy đơn và hoàn hàng gom vào `refund_order()`.
- CSDL: cột mới `customer_order.channel`, `order_item.cost_price`, `payment.paid_at`, `job_state.backup_day`; bảng mới `app_log`, `repair_ticket`. CSDL của bản cũ tự nâng cấp ở lần mở web đầu tiên, dữ liệu giữ nguyên.
- README bỏ liên kết tới `CONTRIBUTING.md` (tệp đã xóa khỏi kho mã nguồn), thêm mục 10 về vận hành.

Kiểm thử: thêm `tests/test_unit.php` (63 phép kiểm đơn vị); `tests/test_ac.php` thêm 42 phép kiểm (tổng 217). GitHub Actions chạy cả hai.

## v1.8.2 – Trang Sản phẩm gọn hơn, có ô tìm kiếm

- **Ô tìm kiếm** thay cho dòng giới thiệu ở đầu trang Sản phẩm (quản trị): gõ hãng, dòng máy, mã SKU, màu hoặc dung lượng, không cần dấu. Vai trò khác Chủ cửa hàng vẫn thấy lời nhắc giá và tồn kho chỉ đọc.
- **Mỗi sản phẩm thu gọn thành một dòng**: tên, số phiên bản, tổng tồn, giá thấp nhất, số phiên bản hết hàng và trạng thái. Bấm vào tên để xổ bảng phiên bản và các nút. Khối đang mở được giữ nguyên sau khi lưu và khi tải lại trang; sản phẩm vừa thêm hiện sẵn ở trạng thái mở. Có nút "Mở tất cả / Thu gọn tất cả".
- Bảng phiên bản: chấm màu luôn đi liền dung lượng, % pin xuống dòng dưới tình trạng, nên bảng vừa khung và nút Sửa, Xóa luôn cùng một hàng.
- Số phiên bản CSS/JS tăng lên `?v=1.8.2`.

## v1.8.1 – Giỏ hàng và tra cứu đơn không còn khoảng trắng

- **Footer sát đáy** chắc chắn hơn (`margin-top: auto`), và mọi trang gọi `style.css`, `common.js`, `admin.js` kèm `?v=1.8.1` để trình duyệt và host không dùng bản CSS cũ đã lưu tạm. Lần sau sửa CSS/JS thì tăng số này.
- **Trang giỏ hàng:** thanh trên cùng "Tiếp tục mua sắm / Giỏ hàng của bạn" kèm số sản phẩm; giỏ trống hiện thẻ có hình minh họa, nút "Về trang chủ" và số hotline; khung "Thông tin đơn hàng" thêm dòng Số lượng sản phẩm và đứng yên khi cuộn trên máy tính.
- **Trang tra cứu đơn:** thẻ ở giữa có hình minh họa, 3 bước tra cứu và số hotline.

## v1.8.0 – Sửa phiên bản, tìm máy ở Thu ngân, bộ lọc và footer

- **Trang Sản phẩm (quản trị):** mỗi phiên bản có nút **Sửa** cạnh nút Xóa. Chủ cửa hàng sửa được dung lượng, màu, tình trạng, % pin, giá bán, giá nhập, tồn kho; mã SKU không đổi được. Đơn đã đặt giữ nguyên giá đã chốt. Tồn kho không sửa xuống dưới số máy đang giữ cho đơn chưa hoàn tất. Nhật ký ghi `VARIANT_UPDATE` kèm đúng phần đã đổi. API mới: `PUT /admin/products/:id/variants/:sku`.
- **Trang Thu ngân, "Bán trực tiếp tại quầy":** thay ô chọn bằng ô tìm kiếm kèm danh sách máy còn hàng. Gõ vài chữ của tên máy, màu, dung lượng hoặc mã SKU (không cần dấu, không cần đúng thứ tự); Enter chọn máy đầu tiên. Phải chọn máy mới tạo được hóa đơn.
- **Trang chủ:** bộ lọc Khoảng giá thêm "Trên 30 triệu"; Tình trạng máy luôn có "Mới Fullbox" và "Likenew" (mọi mức Likenew), kèm từng mức đang có trong cửa hàng. API `/products?condition=Likenew` trả mọi máy Likenew.
- **Footer** nằm sát đáy màn hình ở các trang ít nội dung (giỏ hàng trống, tra cứu đơn...).

- **Sửa lỗi phiên đăng nhập:** đổi mật khẩu hai lần trong cùng một giây thì token cấp giữa hai lần đổi vẫn dùng được. Nay mỗi lần đổi luôn tạo mốc mới (`password_stamp()` trong `services/login_security.php`). Lỗi này từng làm phép kiểm DN10 lúc đạt lúc không trên GitHub Actions.

Kiểm thử: `tests/test_ac.php` thêm SP14–SP16 và DN21 (tổng 175).

## v1.7.3 – Theo dõi tiến độ nhóm trên GitHub

- Mẫu Issue "User Story" và "Báo lỗi" (`.github/ISSUE_TEMPLATE/`); mẫu PR có dòng `Closes #` để Issue tự đóng khi gộp.
- `scripts/tao_backlog_github.php` + `scripts/backlog.json`: đưa Product Backlog lên GitHub thành nhãn, mốc và 27 Issue (chạy bằng PHP của XAMPP, có chế độ chạy thử `--thu`).
- `CONTRIBUTING.md` thêm mục 5–6: tạo bảng Project, chỗ xem tiến độ từng thành viên, cách commit để GitHub tính đúng người.
- Deploy không tải thư mục `scripts/` lên host. Không đổi chức năng của web.

## v1.7.2 – Sắp xếp danh sách nhân viên

- Trang Nhân viên: ô "Sắp xếp" với ba cách: Mới thêm trước (mặc định), Thêm lâu nhất trước, Theo vai trò (Chủ cửa hàng, Sale, Kho, Thu ngân, Marketing; cùng vai trò thì tài khoản thêm trước đứng trước). Lựa chọn được nhớ trên trình duyệt.
- Thêm cột "Ngày thêm". CSDL: cột mới `staff_user.created_at`. CSDL của bản cũ tự nâng cấp: tài khoản tạo ở trang Nhân viên lấy ngày từ nhật ký, tài khoản mẫu có từ trước thì ghi "Không rõ" (vẫn sắp đúng thứ tự vì so theo thứ tự tạo).

Kiểm thử: `tests/test_ac.php` thêm NV11 (tổng 171).

## v1.7.1 – Làm việc nhóm trên GitHub, deploy tự động

- Thêm GitHub Actions `.github/workflows/kiem-thu-va-deploy.yml`: chạy kiểm thử cho mỗi Pull Request; code vào nhánh `main` và kiểm thử đạt thì tự tải lên InfinityFree qua FTP (không đụng `config.php` và ảnh đã tải lên trên host).
- Thêm `CONTRIBUTING.md` (quy trình làm việc nhóm) và mẫu Pull Request. README thêm mục 9.
- Không đổi chức năng của web.

## v1.7.0 – Đăng nhập chung, khóa tạm, lấy lại mật khẩu

- **Đăng nhập chung:** khách và nhân viên đăng nhập ở cùng trang `login.html` (ô "Số điện thoại hoặc tên đăng nhập"); máy chủ nhận ra loại tài khoản và trả về trang cần chuyển tới. Bỏ đường dẫn "Nhân viên cửa hàng? Đăng nhập trang quản trị". `admin/login.html` chỉ còn chuyển hướng về `login.html?demo`; ô "Điền nhanh tài khoản" chỉ hiện khi có `?demo` (và `ENABLE_QUICK_LOGIN` bật). Câu báo lỗi chung "Sai thông tin đăng nhập".
- **Khóa tạm:** sai 5 lần liên tiếp thì khóa 15 phút, áp dụng cả cho API cũ `/auth/login`, `/customers/login`.
- **Khách quên mật khẩu:** OTP qua SMS, hiệu lực 5 phút, sai 5 lần thì hủy, tối đa 5 mã mỗi ngày và cách nhau 1 phút; câu trả lời như nhau dù số có tài khoản hay không.
- **Nhân viên quên mật khẩu:** gửi yêu cầu, Chủ cửa hàng duyệt ở trang Nhân viên và nhận mật khẩu tạm; nhân viên phải đặt mật khẩu mới ở lần đăng nhập đầu (trang mới `admin/change-password.html`, các API khác báo 403 `PASSWORD_CHANGE_REQUIRED`). Yêu cầu hết hạn sau 24 giờ, không tự duyệt cho mình.
- **Mã khôi phục cho Chủ cửa hàng:** 8 mã dùng một lần, tạo ở trang Nhân viên; nhắc tạo Chủ cửa hàng dự phòng khi chỉ có một.
- Đặt lại mật khẩu ở trang Nhân viên nay cũng là mật khẩu tạm. Nhân viên có liên kết "Đổi mật khẩu" trên đầu trang quản trị.
- Đổi hoặc đặt lại mật khẩu thì các phiên đăng nhập khác của tài khoản đó hết hiệu lực (token ghi thời điểm đổi mật khẩu gần nhất).
- Tên đăng nhập nhân viên mới phải có ít nhất một chữ cái (để không trùng dạng số điện thoại).
- Thêm `public/robots.txt` và thẻ `noindex` cho trang quản trị.
- CSDL: bảng mới `login_attempt`, `password_reset_request`, `recovery_code`; cột mới ở `staff_user` và `customer_account`. CSDL của bản cũ được tự nâng cấp ở lần chạy đầu, không phải nạp lại; token đang dùng vẫn còn hiệu lực.
- Khác báo cáo: Bước 3 thiết kế trang đăng nhập riêng cho nhân viên; nay dùng một trang chung. Khóa tạm sau nhiều lần sai đã có trong thiết kế Bước 3, nay mới làm. Quên mật khẩu và mã khôi phục là chức năng bổ sung, không có FR riêng.

Kiểm thử: `tests/test_ac.php` thêm 20 phép kiểm DN01–DN20 (tổng 170).

## v1.6.1 – Bỏ đoạn giới thiệu ở trang chủ

- Trang chủ: bỏ tiêu đề "Giá và tồn kho đúng như tại quầy" và đoạn giới thiệu dưới header (nội dung này đã có ở footer); bộ lọc và danh sách máy hiện ngay dưới header. Tiêu đề trang vẫn còn cho trình đọc màn hình (lớp `.sr-only`).

## v1.6.0 – Header có logo và ô tìm kiếm, thêm footer

- Đầu trang Website bán hàng: logo (ô vuông chữ M như favicon và chữ MINH TRÍ / MOBILE), ô tìm kiếm ở giữa, các nút có biểu tượng: Tra cứu đơn hàng, Đăng nhập (hoặc Tài khoản), Quản trị (khi nhân viên đã đăng nhập ở thẻ đó), Giỏ hàng có số đếm. Trên điện thoại: logo và biểu tượng ở hàng trên, ô tìm kiếm ở hàng dưới.
- Tìm kiếm: gõ hãng hoặc tên máy, kết quả hiện ở trang chủ kèm dòng "Kết quả cho ...", kết hợp được với bộ lọc (dùng tham số `q` sẵn có của `GET /products`).
- Chân trang mới trên mọi trang của Website bán hàng: giới thiệu ngắn, liên kết hỗ trợ khách hàng, liên hệ, hình thức thanh toán. Thông tin liên hệ là số liệu minh họa, sửa ở hằng `STORE` đầu phần header trong `public/js/common.js`.
- Trang quản trị và trang Giả lập giữ nguyên đầu trang cũ.
- Thêm tệp `.gitignore` (bỏ qua ảnh tải lên, tệp .zip và gói đưa lên host khi đưa mã lên GitHub).

## v1.5.2 – Thu gọn khối ước tính trả góp

- Trang sản phẩm: khối "Ước tính trả góp" thu gọn sẵn thành một dòng; khách bấm vào thì xổ ra bảng tính và biểu mẫu hồ sơ như cũ. Khi vào từ liên kết "Đăng ký trả góp cho …" ở trang tra cứu đơn thì khối mở sẵn.

## v1.5.1 – Cam kết xếp hàng ngang

- Trang sản phẩm: trên màn hình rộng, khối cam kết thành một hàng ngang trải hết chiều rộng, nằm dưới cả hình và khối mua hàng (trước đây nằm trong cột hình nên bên phải bị trống). Trên điện thoại vẫn xếp dọc ngay dưới hình.

## v1.5.0 – Tra cứu đơn hàng chỉ bằng số điện thoại

- Trang "Tra cứu đơn hàng" bỏ ô mã đơn: khách nhập số điện thoại, nhận mã OTP qua SMS, rồi xem các đơn của số đó. Một đơn thì mở thẳng chi tiết; nhiều đơn thì hiện danh sách (mới nhất trước) để chọn. Xem chi tiết và hủy đơn như trước.
- Vẫn bắt buộc OTP: mã chỉ gửi về chính số điện thoại đặt hàng, nên người khác biết số cũng không xem được đơn (AC3.4.1). Một mã OTP dùng chung cho mọi đơn của số đó, hiệu lực 5 phút.
- API: `POST /orders/track/otp` nhận `{ phone }`; `GET /orders/track?phone=&otp=` trả danh sách đơn. Cách cũ (kèm `order_code`) vẫn dùng được.
- Khác thiết kế: FR52 và UC ghi tra cứu bằng mã đơn + SĐT + OTP; web giờ chỉ cần SĐT + OTP.

Kiểm thử: `tests/test_ac.php` thêm 4 phép kiểm TC01–TC04 (tổng 150).

## v1.4.0 – Tải ảnh từ máy, nhiều ảnh, thông số chia nhóm, cam kết

Chức năng bổ sung theo yêu cầu, không có FR riêng nên không có trong báo cáo Bước 4–5.

- **Tải ảnh từ máy:** biểu mẫu "Thêm sản phẩm" và mục "Sửa nội dung hiển thị" có ô chọn ảnh (chọn được nhiều ảnh). Tối đa 8 ảnh JPG, PNG, WebP cho một sản phẩm, mỗi ảnh tối đa 2 MB; ảnh lớn hơn 1,5 MB được trình duyệt tự thu nhỏ trước khi gửi. Vẫn dán link ảnh được như trước.
- **Nhiều ảnh:** trang sản phẩm có ảnh lớn và hàng ảnh nhỏ để chọn. Ảnh đầu tiên là ảnh chính (hiện ở trang chủ); đổi ảnh chính và xóa ảnh ở trang quản trị.
- **Thông số chia nhóm:** 6 nhóm (Cấu hình & Bộ nhớ, Camera & Màn hình, Pin & Sạc, Tiện ích, Kết nối, Thiết kế & Chất liệu), khách bấm để mở/đóng từng nhóm. Thông số vẫn lưu trong cột `specs`, dòng `## Tên nhóm` mở một nhóm. Thông số cũ chưa chia nhóm được tự xếp nhóm theo từ khóa.
- **Cam kết dưới hình sản phẩm:** mỗi sản phẩm ghi cam kết riêng (mỗi dòng một ý); để trống thì hiện cam kết chung trong `services/product.php` (hàm `default_commitments`).
- Phân quyền: ảnh, thông số, cam kết là nội dung hiển thị nên Marketing và Chủ cửa hàng sửa được; vai trò khác nhận 403. Thêm/xóa ảnh ghi nhật ký `PRODUCT_IMAGE`.
- An toàn: loại tệp xác định theo nội dung ảnh, không theo tên; tệp lưu với tên ngẫu nhiên trong `public/uploads/products/`; thư mục `public/uploads` không chạy mã PHP. Link ảnh phải bắt đầu bằng http(s).
- API mới: `POST /admin/products/:id/images` (multipart), `DELETE /admin/products/:id/images/:imageId`, `PATCH /admin/products/:id/images/:imageId/cover`, `GET /admin/product-defaults`. `GET /products/:id` trả thêm `images` và `commitments`.
- CSDL: thêm bảng `product_image` và cột `product.commitments`; CSDL của bản cũ tự được nâng cấp khi mở web.
- Lưu ý: ảnh tải lên là tệp trong `public/uploads/products/`, không nằm trong CSDL. Chép CSDL sang máy khác thì phải chép cả thư mục này.

Kiểm thử: `tests/test_ac.php` thêm 10 phép kiểm AN01–AN10 (tổng 146).

## v1.3.1 – Trang Hồ sơ trả góp không lỗi khi đổi khóa mã hóa

- Sửa lỗi: khi chép CSDL từ máy lên host dùng `AES_KEY` khác (gói đưa lên host tạo khóa mới), các số CCCD cũ không giải mã được và trang Hồ sơ trả góp báo lỗi 500. Giờ hồ sơ đó hiện "(không đọc được: mã hóa bằng khóa khác)", các hồ sơ khác vẫn hiện bình thường (`services/security.php`).
- Kiểm thử: thêm phép kiểm HS01 (tổng 136).

## v1.3.0 – Thêm, xóa, ngừng kinh doanh sản phẩm

Chức năng bổ sung theo yêu cầu, ứng với dòng "Sản phẩm, biến thể, giá bán" của ma trận phân quyền ở Bước 3 (Super Admin có CRUD) nhưng không có FR riêng nên không có trong báo cáo Bước 4–5.

- Trang `admin/products.html` (Chủ cửa hàng): nút "Thêm sản phẩm" với nhiều phiên bản; "Thêm phiên bản" cho sản phẩm đã có; xóa phiên bản và xóa sản phẩm chưa từng bán; "Ngừng kinh doanh" và "Kinh doanh lại".
- Phân quyền: chỉ Chủ cửa hàng thêm, xóa, ngừng kinh doanh, vì phải nhập giá nhập (BR06). Marketing vẫn chỉ sửa nội dung và ẩn/hiện (FR82), không mở bán lại sản phẩm đã ngừng kinh doanh. Sale, Kho, Thu ngân chỉ xem.
- Máy đã có đơn hàng, giữ hàng, yêu cầu tìm hàng hoặc hồ sơ trả góp thì không xóa hẳn được (các bản ghi cũ còn trỏ tới mã SKU), chỉ được ngừng kinh doanh.
- Sửa lỗi có từ bản v1.0.0: sản phẩm Marketing đã ẩn khỏi Website vẫn đặt mua được nếu khách đã bỏ vào giỏ từ trước. Giờ sản phẩm ẩn hoặc ngừng kinh doanh không đặt mua, không gửi yêu cầu tìm hàng hay hồ sơ trả góp mới được trên Website (giỏ hàng tự bỏ máy đó ra); nhân viên vẫn bán tại quầy được. Khách đang mở trang sản phẩm thì thấy dòng "vừa ngừng bán" và không còn nút mua.
- Nhật ký thao tác ghi `PRODUCT_CREATE`, `VARIANT_CREATE`, `VARIANT_DELETE`, `PRODUCT_DELETE`, `PRODUCT_DISCONTINUE`, `PRODUCT_RESUME`.
- API mới ở `routes/bo_sung/quan_ly_san_pham.php`, hàm dùng chung ở `services/product.php`.
- CSDL: bảng `product` thêm cột `discontinued`. Với CSDL tạo từ bản cũ, chương trình tự thêm cột này khi mở trang Sản phẩm: chép đè mã nguồn là dùng được, không phải nạp lại CSDL.

Kiểm thử: `tests/test_ac.php` thêm 13 phép kiểm cho quản lý sản phẩm (tổng 135).

## v1.2.2 – Ô điền nhanh liệt kê mọi nhân viên

- Sửa lỗi của v1.2.1: nhân viên được tạo trước khi cập nhật, hoặc tạo ở trình duyệt khác, không có trong ô "Điền nhanh tài khoản". Giờ ô này lấy danh sách tài khoản đang hoạt động từ máy chủ (`GET /auth/quick-logins`, chỉ gồm tên đăng nhập và vai trò) nên nhân viên nào cũng có; tài khoản bị khóa thì không.
- Tài khoản mà trình duyệt chưa biết mật khẩu có ghi "(tự nhập mật khẩu)": chọn thì tên đăng nhập được điền, con trỏ nhảy vào ô mật khẩu. Đăng nhập thành công một lần là từ lần sau được điền sẵn. Mật khẩu đã nhớ không còn đúng thì trình duyệt tự quên.
- Thêm `ENABLE_QUICK_LOGIN` trong `config.php`: đặt `false` khi triển khai thật để tắt API trên và ẩn ô điền nhanh.

Kiểm thử: `tests/test_ac.php` thêm 1 phép kiểm (tổng 122).

## v1.2.1 – Ô điền nhanh tài khoản ở trang đăng nhập nhân viên

- Hàng nút chọn nhanh vai trò được thay bằng một ô chọn (combobox) "Điền nhanh tài khoản".
- Nhân viên vừa tạo hoặc vừa được đặt lại mật khẩu ở trang Nhân viên có trong ô này, ở nhóm "Nhân viên mới tạo", trên đúng trình duyệt đã thao tác. Danh sách đi theo thay đổi ở trang Nhân viên: đổi vai trò thì đổi nhãn, khóa thì ẩn, mở khóa thì hiện lại.
- Mật khẩu của các tài khoản này được nhớ trong `localStorage` của trình duyệt, không gửi lên máy chủ và không có API nào trả về mật khẩu; máy chủ vẫn chỉ lưu mật khẩu đã băm. Ô điền nhanh chỉ dành cho bản demo.

## v1.2.0 – Quản lý nhân viên

Chức năng bổ sung theo yêu cầu, ứng với dòng "Người dùng và Vai trò" của ma trận phân quyền ở Bước 3 của báo cáo nhưng nằm ngoài 84 FR nên không có trong báo cáo Bước 4–5.

- Trang `admin/staff.html` (mục "Nhân viên", chỉ Chủ cửa hàng): tạo tài khoản nhân viên mới, đổi vai trò, đặt lại mật khẩu, khóa và mở khóa. Không có xóa hẳn để giữ lịch sử đơn hàng và nhật ký.
- Khóa tài khoản và đổi vai trò có hiệu lực ngay: hàm `auth()` đọc lại tài khoản từ CSDL ở mỗi yêu cầu thay vì chỉ tin vào token. Nhân viên bị khóa được đưa về trang đăng nhập kèm lý do; nhân viên bị đổi vai trò thấy menu mới khi mở trang.
- Chủ cửa hàng không tự khóa, không tự đổi vai trò của mình; luôn còn ít nhất một Chủ cửa hàng đang hoạt động.
- Nhật ký thao tác ghi `STAFF_CREATE`, `STAFF_UPDATE`; không ghi mật khẩu.
- API mới ở `routes/bo_sung/quan_ly_nhan_vien.php`; thêm `GET /auth/me`.
- CSDL: bảng `staff_user` thêm cột `active`. Với CSDL tạo từ bản cũ, chương trình tự thêm cột này khi có nhân viên đăng nhập hoặc gọi API quản trị: chép đè mã nguồn là dùng được, không phải nạp lại CSDL.

Kiểm thử: `tests/test_ac.php` thêm 9 phép kiểm cho quản lý nhân viên (tổng 121).

## v1.1.0 – Tài khoản khách hàng

Chức năng bổ sung theo yêu cầu sau khi chạy thử, nằm ngoài 6 Epic của Phase 1 nên không có trong báo cáo Bước 1–5. Tài khoản là tùy chọn: khách không đăng nhập vẫn đặt hàng và tra cứu đơn bằng OTP như trước.

- Trang `login.html`: đăng nhập và tạo tài khoản khách hàng bằng số điện thoại + mật khẩu; có đường dẫn sang trang đăng nhập của nhân viên. Nút "Đăng nhập" ở thanh đầu trang dẫn tới trang này; đã đăng nhập thì nút thành "Tài khoản".
- Trang `account.html`: "Đơn hàng của tôi" (xem tiến trình, mở lại mã QR, hủy đơn không cần OTP), sửa họ tên và địa chỉ mặc định, đổi mật khẩu.
- Giỏ hàng tự điền họ tên, số điện thoại, địa chỉ của tài khoản; đơn đặt khi đang đăng nhập được gắn với tài khoản.
- API mới ở `routes/bo_sung/tai_khoan_khach.php`, hàm dùng chung ở `services/customer.php`. Token của khách đi ở header `X-Customer-Token` và không dùng được cho API quản trị.
- CSDL thêm hai bảng `customer_account`, `customer_account_order`. Với CSDL đã tạo từ bản v1.0.x, chương trình tự tạo hai bảng này khi cần: chép đè mã nguồn là dùng được, không phải nạp lại CSDL và không mất dữ liệu đang có.
- Giới hạn: chưa xác minh số điện thoại bằng OTP khi đăng ký, chưa có "quên mật khẩu".

Kiểm thử: `tests/test_ac.php` thêm 12 phép kiểm cho tài khoản khách (tổng 112).

## v1.0.1 – Sửa lỗi sau khi chạy thử

Không thêm chức năng, không đổi cấu trúc CSDL: chép đè mã nguồn là dùng được, không cần tạo lại CSDL.

Trang giả lập
- "Cập nhật trên POS" khi giá và tồn kho chưa đổi không còn báo lỗi; tích "chữ ký sai" thì gói tin luôn được gửi để thấy Website từ chối.
- Kết quả hiện bằng một câu tiếng Việt (đã cập nhật giá, gói tin lặp, thanh toán lệch...), gói tin JSON nằm trong phần mở rộng bên dưới. Có dòng giá và tồn kho hiện tại của biến thể đang chọn.
- Bấm "Chuyển khoản" khi chưa có mã QR hiện thông báo của trang thay cho hộp thoại tiếng Anh của trình duyệt.
- Đường dẫn trong tin nhắn (mở đơn, đặt cọc giữ máy) đúng cả khi Website đặt trong thư mục con và bấm được.

Trang của khách
- Trang sản phẩm: nhãn "(tạm hết)" của các phiên bản khác tự cập nhật; kỳ hạn trả góp qua thẻ lấy theo ngân hàng đang chọn; lỗi khi tính trả góp được hiện ra; tiêu đề biểu mẫu đăng ký đi theo mức trả trước và kỳ hạn đang chọn.
- Giỏ hàng: tự bỏ mã máy không còn bán (trước đây bảng trống và không xóa được); trên điện thoại nút "Xóa" không còn bị che.
- Tra cứu đơn: nhấn Enter trong ô OTP là xem đơn (trước đây xin mã mới, làm mã vừa nhập hết hiệu lực); đơn đã hủy hiện số tiền hoàn thay cho "Còn phải trả"; đơn đã cọc nhận tại cửa hàng có đường dẫn "Đăng ký trả góp" cho phần còn lại.
- Voucher đền bù: tin nhắn, trang sản phẩm và trang Tìm nguồn hàng ghi rõ voucher giảm bao nhiêu, dùng thế nào và hạn đến ngày nào (trước đây trang sản phẩm chỉ hiện mã); giỏ hàng ghi mã đang áp dụng.
- Trang thanh toán: thiếu mã đơn hoặc đơn không còn chờ thanh toán thì có đường dẫn đi tiếp.
- Thanh đầu trang của Website có nút "Đăng nhập" dẫn tới trang đăng nhập nhân viên (trước đây phải gõ địa chỉ `admin/login.html`); đã đăng nhập ở thẻ đó thì nút đổi thành "Quản trị".

Trang quản trị
- Trang đăng nhập: bấm vào một vai trò (Chủ cửa hàng, Sale, Kho, Thu ngân, Marketing) là tên đăng nhập và mật khẩu của tài khoản mẫu được điền sẵn. Khối này chỉ dành cho bản demo.
- Mỗi thẻ trình duyệt là một phiên đăng nhập riêng. Trước đây đăng nhập tài khoản khác ở thẻ thứ hai làm thẻ đầu chạy bằng quyền của tài khoản mới: dữ liệu đứng yên, thao tác báo "không có quyền".
- Phiên hết hạn thì về trang đăng nhập kèm lý do; mở trang không thuộc vai trò thì về trang của vai trò đó kèm giải thích; lỗi tải dữ liệu hiện ở đầu trang.
- Thu ngân: bấm "Hoàn tất" khi Sale chưa gọi xác nhận thì thông báo nói rõ việc cần làm; đơn đã hoàn tất, đơn giao tận nơi và đơn chưa thanh toán trước không còn hiện phần thu tiền; ô "Số tiền" đi theo phần còn phải thu; máy chủ từ chối thu tiền tại quầy cho đơn chưa thanh toán trước.
- Hồ sơ trả góp: danh sách cập nhật ngay sau khi chọn "Chuyển TCTD khác".
- Đơn hàng: mỗi đơn có dòng việc tiếp theo (chờ khách chuyển khoản, chờ Sale gọi, chờ Thu ngân, chờ Kho).
- Thanh đầu trang của Chủ cửa hàng (7 mục) xếp gọn thành hai dòng.

Kiểm thử: `tests/test_ac.php` thêm 7 phép kiểm hồi quy (tổng 100).

## v1.0.0 – MVP (Sprint 3)

- US2.1 Bảng tính trả góp qua công ty tài chính: chọn mức trả trước 0–70%, kỳ hạn 6/9/12/18 tháng, so sánh 3 tổ chức tín dụng.
- US2.2 Bảng tính trả góp 0% qua thẻ tín dụng; ghi mã chuẩn chi khi quẹt thẻ tại quầy.
- US2.3 Gửi hồ sơ trả góp: số CCCD mã hóa AES-256, cập nhật kết quả thẩm định, chuyển sang tổ chức tín dụng khác; hồ sơ được duyệt thì tự giữ máy.
- US3.3 Màn hình Thu ngân: tìm đơn theo mã đơn/SĐT, cấn trừ tiền cọc và khoản giải ngân, thanh toán nhiều phương thức, QR tại quầy, quét IMEI, in phiếu xuất kho kiêm bảo hành.
- US5.2 (cơ bản) Kho gán IMEI, đính kèm video đóng gói, nhập mã vận đơn; xác nhận giao thành công và thu hộ COD.
- Trang Tổng quan cho Chủ cửa hàng: lợi nhuận gộp, lịch sử đồng bộ POS, nhật ký thao tác.

Hạn chế đã biết: xem mục 6 và mục 7 của README.

## v0.2.0 (Sprint 2)

- US5.1 Thông báo đơn mới cho nhóm Sale, "Nhận xử lý đơn", đo SLA gọi xác nhận, nhắc lần 2 khi quá hạn.
- US3.1 Giỏ hàng, đặt hàng, tự tính cọc 5% cho đơn đi tỉnh, voucher.
- US3.2 Mã QR động, giữ hàng 15 phút, Webhook ngân hàng có chữ ký HMAC, chống ghi trùng, xử lý thanh toán lệch.
- US1.3 Yêu cầu tìm nguồn hàng khi hết máy, đồng hồ SLA, tự tặng voucher khi không tìm được hàng.
- US3.4 Tra cứu đơn bằng mã đơn + SĐT + OTP, hủy đơn và tạo yêu cầu hoàn tiền.
- Giữ hàng dùng transaction và khóa dòng (`SELECT ... FOR UPDATE`) để nhiều khách đặt cùng lúc không bán âm (NFR04).

## v0.1.0 (Sprint 1)

- US1.1 Danh sách sản phẩm, bộ lọc, trang chi tiết đổi giá và hình theo biến thể, nhãn tồn kho.
- US1.2 Webhook POS đồng bộ giá và tồn kho, tính tồn khả dụng (ATP), lịch sử đồng bộ.
- US6.1 Đăng nhập JWT, phân quyền 5 vai trò, ẩn giá nhập và lợi nhuận gộp, nhật ký thao tác.
- US1.4 Marketing sửa nội dung sản phẩm; giá bán và tồn kho chỉ đọc.

## v0.0.1 (Sprint 0)

- Khung dự án PHP thuần: bộ định tuyến `route()`/`dispatch()`, định dạng lỗi chung, tiền tố `/api/v1`, chạy được trên XAMPP và `php -S`.
- CSDL MySQL (file `database/minhtri_mobile.sql`) và dữ liệu mẫu, tự cài đặt ở lần chạy đầu; trang giả lập POS và ngân hàng phục vụ PoC.
- PoC TC1–TC4: đồng bộ giá/tồn kho, chống bán trùng máy cuối, luồng hết hàng, Webhook thanh toán.
