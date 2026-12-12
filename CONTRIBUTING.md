# Làm việc nhóm trên GitHub – Nhóm 6

Mã nguồn chung nằm ở nhánh `main`. **Nhánh `main` luôn là bản đang chạy trên host**: mỗi lần có code mới vào `main`,
GitHub tự chạy kiểm thử rồi tự đưa lên InfinityFree (xem `.github/workflows/kiem-thu-va-deploy.yml`).
Vì vậy không ai sửa thẳng trên `main`; mọi thay đổi đi qua Pull Request (PR) và có một bạn khác duyệt.

## 1. Cài đặt lần đầu (mỗi thành viên)

1. Cài XAMPP, Git (hoặc GitHub Desktop).
2. Clone kho về **trong** `C:\xampp\htdocs` để có thư mục `C:\xampp\htdocs\minh-tri-mobile-php`.
   - GitHub Desktop: File > Clone repository > chọn kho > Local path chọn `C:\xampp\htdocs`.
3. Bật Apache và MySQL trong XAMPP, mở http://localhost/minh-tri-mobile-php/ (lần đầu web tự tạo CSDL với dữ liệu mẫu).
4. `config.php` trong kho là cấu hình cho máy cá nhân (XAMPP: root, không mật khẩu). Không đưa thông tin host vào file này.

## 2. Mỗi lần làm một việc

0. Mọi việc bắt đầu từ một **Issue** (thẻ công việc). Mở Issue của mình trên bảng Project, bấm **Assignees** chọn tên mình
   và kéo thẻ sang cột **In progress**. Chưa có Issue thì tạo mới (New issue > chọn mẫu "User Story" hoặc "Báo lỗi").
1. Lấy code mới nhất: chuyển sang `main`, bấm **Fetch origin / Pull** (`git checkout main && git pull`).
2. Tạo nhánh riêng cho việc đó, đặt tên theo loại việc và **số Issue**:
   - `tinh-nang/12-ten-ngan` khi thêm chức năng, ví dụ `tinh-nang/12-flash-sale`
   - `sua-loi/15-ten-ngan` khi sửa lỗi, ví dụ `sua-loi/15-gio-hang-am-so-luong`
   - `tai-lieu/ten-ngan` khi chỉ sửa tài liệu
3. Sửa code, thử trên XAMPP, chạy kiểm thử: `C:\xampp\php\php.exe tests\test_ac.php` (phải ra "0 không đạt").
4. Commit với lời nhắn rõ ràng bằng tiếng Việt, ví dụ `Sửa lỗi giỏ hàng cho nhập số lượng âm`.
5. Push nhánh lên GitHub rồi bấm **Create Pull Request** vào `main`. Điền mẫu có sẵn, nhớ dòng `Closes #12`
   (số Issue): khi PR được gộp, Issue tự đóng và thẻ trên bảng tự sang **Done**. Kéo thẻ sang cột **In review**.
6. GitHub tự chạy kiểm thử trên PR. Dấu xanh: chờ một bạn duyệt. Dấu đỏ: bấm "Details" xem phép kiểm nào hỏng, sửa rồi push lại cùng nhánh.
7. Người duyệt đọc code ở thẻ "Files changed", thử nếu cần, bấm **Approve**. Sau đó bấm **Squash and merge**.
   Khoảng 2–4 phút sau web trên host tự cập nhật (theo dõi ở thẻ **Actions**).
8. Xóa nhánh đã gộp, quay lại bước 1 cho việc tiếp theo.

## 3. Quy tắc để không giẫm chân nhau

- Mỗi việc một nhánh, mỗi PR nhỏ (vài tệp). PR càng nhỏ càng dễ duyệt và ít xung đột.
- Chia việc theo Epic/thư mục: `routes/epicX_.../` là của người phụ trách Epic đó. Sửa tệp dùng chung
  (`public/js/common.js`, `public/css/style.css`, `lib/`, `services/`) thì báo nhóm trước.
- Bị **conflict** khi gộp: pull `main` mới nhất về nhánh của mình (GitHub Desktop: Branch > Update from main),
  mở tệp bị đánh dấu, giữ phần đúng, xóa các dòng `<<<<<<<`, `=======`, `>>>>>>>`, chạy lại kiểm thử rồi commit.
- Thay đổi CSDL (thêm bảng/cột): sửa `database/minhtri_mobile.sql` **và** thêm đoạn tự nâng cấp
  (xem `login_schema()` trong `services/login_security.php`), vì CSDL trên host không được nạp lại.
- Thêm chức năng thì thêm phép kiểm vào `tests/test_ac.php`.

## 4. Tuyệt đối không

- Không commit `config.php` của host, mật khẩu FTP, mật khẩu CSDL thật. Các thông tin này chỉ nằm ở GitHub Secrets và trên host.
- Không sửa tệp trực tiếp trên host bằng FileZilla nữa: lần deploy sau sẽ ghi đè. Sửa trong code rồi đi qua PR.
- Không push thẳng lên `main` (đã khóa bằng Branch protection, xem README).

## 5. Theo dõi tiến độ (cho cả nhóm và thầy)

**Nhóm trưởng cài đặt một lần:**

1. Chạy script đưa Product Backlog lên GitHub (27 Issue: các User Story Phase 1 và chức năng bổ sung đã xong được đóng sẵn,
   Phase 2 để mở):
   `C:\xampp\php\php.exe scripts\tao_backlog_github.php ten-tai-khoan/ten-kho`
   (chạy thử trước với `--thu`; cách lấy mã truy cập ghi ở đầu tệp `scripts/tao_backlog_github.php`).
2. Tạo bảng: trong kho, thẻ **Projects** > **New project** > mẫu **Kanban** (hoặc **Team planning**), đặt tên "Nhóm 6 – Minh Trí Mobile".
   - Thêm cột **In review** giữa In progress và Done.
   - Menu ⋯ > **Workflows**: bật "Auto-add to project" (lọc `is:issue,pr`), "Item closed" và "Pull request merged" (chuyển sang Done).
   - Bấm **+ Add item** để thêm các Issue đã có (gõ `#` rồi chọn).
   - Thêm trường **Sprint** (loại Iteration, mỗi kỳ 1 hoặc 2 tuần) và **Story point** (loại Number) nếu nhóm chạy Sprint.
   - Tạo thêm một view kiểu **Board**, "Group by: Assignees" để nhìn việc của từng người; một view **Roadmap** theo Sprint.
3. Settings > Collaborators: mời cả thầy (quyền Read) nếu thầy cần xem; kho Public thì thầy xem được mà không cần mời.
4. Đầu mỗi Sprint: họp lập kế hoạch, chọn Issue đưa vào Sprint, mỗi Issue gán đúng một người (Assignees).

**Chỗ xem tiến độ:**

| Muốn biết | Xem ở |
|---|---|
| Ai đang làm gì, việc nào xong | Bảng Project (view theo Assignees) |
| Tiến độ một Sprint / Phase | Thẻ Issues > Milestones (thanh % hoàn thành) |
| Mỗi người đã đẩy bao nhiêu code, vào những ngày nào | Insights > Contributors (kho Public, hoặc chủ kho có GitHub Pro) |
| Tóm tắt tuần: PR đã gộp, Issue đã đóng, ai tham gia | Insights > Pulse |
| Từng thay đổi cụ thể của một người | Thẻ Pull requests (lọc `author:ten`) và Commits |
| Mỗi lần web trên host được cập nhật | Thẻ Actions |

## 6. Để GitHub tính đúng phần đóng góp của bạn

- Mỗi người commit bằng **tài khoản GitHub của chính mình**, trên máy của mình. Không nhờ người khác commit hộ:
  biểu đồ đóng góp sẽ tính hết cho người đó.
- Email trong Git phải là email đã thêm vào tài khoản GitHub. GitHub Desktop tự đặt khi bạn đăng nhập
  (File > Options > Git để kiểm tra). Dùng dòng lệnh thì: `git config --global user.email "email-cua-ban@..."`.
- Commit nhỏ và thường xuyên (mỗi buổi làm ít nhất một commit) thay vì dồn một lần cuối kỳ.
- Gộp PR bằng **Squash and merge** thì người viết PR vẫn được tính là tác giả.
- Việc không phải code (viết báo cáo, vẽ sơ đồ, kiểm thử tay) cũng tạo Issue, gán người, đính kèm tệp hoặc ghi kết quả
  vào phần bình luận rồi đóng Issue, để bảng tiến độ thấy được.
