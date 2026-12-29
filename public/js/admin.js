// Dùng chung cho các trang quản trị: kiểm tra đăng nhập, vẽ menu theo vai trò
const user = JSON.parse(session.getItem('user') || 'null');
if (!user) location.replace('../login.html');            // trang đăng nhập chung cho khách và nhân viên (v1.7.0)

// ROLE_NAME (tên hiển thị của từng vai trò) khai báo trong js/common.js

// Mỗi vai trò chỉ thấy phần việc của mình (Sitemap trang quản trị theo vai trò ở Bước 3).
// Đây chỉ là ẩn/hiện trên giao diện; việc chặn thật sự nằm ở máy chủ (hàm auth() trong lib/auth.php).
const MENU = [
  { href: 'orders.html', label: 'Đơn hàng', roles: ['SALE'] },
  { href: 'sourcing.html', label: 'Tìm nguồn hàng', roles: ['SALE', 'KHO'] },
  { href: 'installments.html', label: 'Hồ sơ trả góp', roles: ['SALE'] },
  { href: 'packing.html', label: 'Đóng gói, giao vận', roles: ['KHO'] },
  { href: 'warranty.html', label: 'Bảo hành', roles: ['KHO', 'SALE', 'THUNGAN'] },      // US5.3 (v1.9.0)
  { href: 'cashier.html', label: 'Thu ngân', roles: ['THUNGAN'] },
  { href: 'products.html', label: 'Sản phẩm', roles: ['SALE', 'KHO', 'THUNGAN', 'MARKETING'] },
  { href: 'staff.html', label: 'Nhân viên', roles: [] },                    // chỉ Chủ cửa hàng (bổ sung v1.2.0)
  { href: 'revenue.html', label: 'Doanh thu', roles: [] },                  // chỉ Chủ cửa hàng (US6.2, v1.9.0)
  { href: 'dashboard.html', label: 'Tổng quan', roles: [] }                 // chỉ Chủ cửa hàng
];
const menuOf = (role) => MENU.filter((m) => role === 'ADMIN' || m.roles.includes(role));
const PAGE = location.pathname.split('/').pop();
const CHANGE_PAGE = 'change-password.html';             // trang đổi mật khẩu: vai trò nào cũng mở được (v1.7.0)

// Đang dùng mật khẩu tạm (Chủ cửa hàng vừa cấp): phải đổi mật khẩu trước khi làm việc khác
if (user && user.must_change_password && PAGE !== CHANGE_PAGE) location.replace(CHANGE_PAGE);

// Gõ thẳng địa chỉ một trang không thuộc vai trò của mình (ví dụ Sale mở trang Thu ngân):
// đưa về trang đầu tiên của vai trò đó kèm một dòng giải thích, thay vì hiện trang trống
const DENIED = user && PAGE !== CHANGE_PAGE && !menuOf(user.role).some((m) => m.href === PAGE);
if (DENIED) {
  const target = MENU.find((m) => m.href === PAGE);
  session.setItem('flash', `Tài khoản ${ROLE_NAME[user.role]} không có quyền mở trang "${target ? target.label : PAGE}".`);
  location.replace(menuOf(user.role)[0].href);
}

// Dòng thông báo ở đầu trang quản trị. kind: ok | warn | bad | info
function banner(kind, text) {
  let box = $('banner');
  if (!box) {
    box = document.createElement('div');
    box.id = 'banner';
    box.style.marginBottom = '16px';
    document.querySelector('main').prepend(box);
  }
  box.className = 'notice ' + kind;
  box.textContent = text;
}

function renderAdminHeader() {
  const menu = menuOf(user.role);
  const links = menu.map((m) => `<a href="${m.href}" class="${m.href === PAGE ? 'active' : ''}">${m.label}</a>`).join('');
  $('header').className = 'topbar admin' + (menu.length > 5 ? ' many' : '');      // nhiều mục: menu xuống dòng riêng (css/style.css)
  $('header').innerHTML = `
    <div class="inner">
      <a class="logo" href="../index.html">Minh Trí <span>Mobile</span></a>
      <nav>${links}</nav>
      <div class="who">${esc(user.full_name)} (${ROLE_NAME[user.role]})
        ${PAGE === CHANGE_PAGE ? '' : `<a class="change-pw" href="${CHANGE_PAGE}">Đổi mật khẩu</a>`}
        <button class="btn small outline" onclick="logout()">Đăng xuất</button></div>
    </div>`;
}

function logout() {
  session.removeItem('token');
  session.removeItem('user');
  location.href = '../login.html';
}

// Chạy một thao tác gọi API, báo lỗi nếu có, rồi tải lại dữ liệu của trang (mỗi trang tự định nghĩa hàm load)
async function act(action) {
  try {
    await action();
  } catch (err) {
    alert(err.message);
  }
  load();
}

// Lưu một tệp về máy người dùng (báo cáo doanh thu, bản sao lưu CSDL)
function saveFile(blob, name) {
  const link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = name;
  link.click();
  URL.revokeObjectURL(link.href);
}

// Lỗi khi tải dữ liệu định kỳ (mất kết nối, máy chủ báo lỗi) được hiện ở đầu trang thay vì chỉ nằm trong Console
window.addEventListener('unhandledrejection', (event) => {
  if (user && !DENIED && event.reason && event.reason.message) banner('bad', 'Không tải được dữ liệu: ' + event.reason.message);
});

// Chủ cửa hàng có thể vừa đổi vai trò hoặc họ tên của tài khoản này (trang Nhân viên): hỏi lại máy chủ khi mở trang,
// nếu khác với thông tin đang lưu ở thẻ này thì cập nhật và tải lại để menu đúng với vai trò mới.
// (Tài khoản bị khóa thì api() nhận lỗi 401 và tự đưa về trang đăng nhập.)
if (user) {
  api('/auth/me').then((me) => {
    if (me.must_change_password && !user.must_change_password) {
      // Chủ cửa hàng vừa cấp mật khẩu tạm cho tài khoản này (v1.7.0)
      session.setItem('user', JSON.stringify(me));
      return location.replace(CHANGE_PAGE);
    }
    if (me.role === user.role && me.full_name === user.full_name) return;
    session.setItem('user', JSON.stringify(me));
    session.setItem('flash', me.role === user.role ? 'Thông tin tài khoản của bạn vừa được cập nhật.'
      : `Vai trò của bạn vừa được đổi thành ${ROLE_NAME[me.role]}.`);
    location.replace(menuOf(me.role).some((m) => m.href === PAGE) ? PAGE : menuOf(me.role)[0].href);
  }, () => {});
}

if (user && !DENIED) {
  renderAdminHeader();
  const flash = session.getItem('flash');
  if (flash) {
    session.removeItem('flash');
    banner('warn', flash);
  }
}
