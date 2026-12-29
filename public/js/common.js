// Hàm dùng chung cho mọi trang (Website bán hàng, quản trị, giả lập)
// ROOT: đường dẫn thư mục gốc của Website, tính từ vị trí của chính file này (.../js/common.js -> .../).
// Nhờ vậy Website chạy được cả ở http://localhost:8000/ lẫn trong thư mục con như http://localhost/minh-tri-mobile-php/
const ROOT = new URL('../', document.currentScript.src).pathname;
const API = ROOT + 'api/v1';

// Phiên đăng nhập của nhân viên lưu trong sessionStorage: mỗi thẻ (tab) trình duyệt là một phiên riêng.
// Nhờ vậy trên cùng một máy có thể mở thẻ Sale, thẻ Kho, thẻ Thu ngân cùng lúc mà không ghi đè tài khoản của nhau.
const session = sessionStorage;

// ---------------- Tài khoản khách hàng (tùy chọn, bổ sung ở v1.1.0) ----------------
// Lưu trong localStorage: khách đăng nhập một lần là dùng được ở mọi thẻ cho tới khi đăng xuất
// (khác với phiên của nhân viên ở trên, vốn tách riêng từng thẻ).
const getCustomer = () => JSON.parse(localStorage.getItem('customer') || 'null');
function setCustomer(info, token) {
  localStorage.setItem('customer', JSON.stringify(info));
  if (token) localStorage.setItem('customer_token', token);
}
function clearCustomer() {
  localStorage.removeItem('customer');
  localStorage.removeItem('customer_token');
}

// Gọi API. Tự gắn token đăng nhập (nếu có); khi máy chủ báo lỗi thì ném Error kèm thông báo tiếng Việt.
async function api(path, method = 'GET', body) {
  // body là FormData (tải ảnh lên) thì để trình duyệt tự đặt Content-Type; còn lại gửi JSON
  const isForm = body instanceof FormData;
  const headers = isForm ? {} : { 'Content-Type': 'application/json' };
  const token = session.getItem('token');
  if (token) headers.Authorization = 'Bearer ' + token;
  // Token của khách đi ở header riêng để không lẫn với token của nhân viên
  const customerToken = localStorage.getItem('customer_token');
  if (customerToken) headers['X-Customer-Token'] = customerToken;

  const response = await fetch(API + path, { method, headers, body: isForm ? body : (body ? JSON.stringify(body) : undefined) });
  const data = await response.json().catch(() => ({}));
  // Các API đăng nhập tự báo "sai thông tin" bằng 401: trang đăng nhập tự hiện lỗi, không xóa phiên đang có
  const signingIn = path.startsWith('/auth/login') || path === '/auth/recover';
  if (response.status === 401 && token && !signingIn && data.error && data.error.code === 'UNAUTHENTICATED') {
    // Token hết hạn hoặc không còn hợp lệ: xóa phiên và đưa nhân viên về trang đăng nhập chung (v1.7.0)
    session.removeItem('token');
    session.removeItem('user');
    // Ba lý do: token hết hạn, Chủ cửa hàng vừa khóa tài khoản này, hoặc mật khẩu vừa được đổi/đặt lại
    session.setItem('flash', data.error.message.includes('khóa')
      ? 'Tài khoản này đã bị khóa. Vui lòng liên hệ Chủ cửa hàng.'
      : data.error.message.includes('Mật khẩu') ? data.error.message
      : 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.');
    location.href = ROOT + 'login.html';
  }
  // Đang dùng mật khẩu tạm: chỉ được đổi mật khẩu (v1.7.0)
  if (response.status === 403 && data.error && data.error.code === 'PASSWORD_CHANGE_REQUIRED' && !location.pathname.endsWith('change-password.html')) {
    location.href = ROOT + 'admin/change-password.html';
  }
  if (response.status === 401 && customerToken && path !== '/customers/login' && data.error && data.error.code === 'CUSTOMER_UNAUTHENTICATED') {
    clearCustomer();          // token của khách hết hạn: coi như đã đăng xuất, trang đang mở tự xử lý tiếp
  }
  if (!response.ok) {
    const error = new Error(data.error ? data.error.message : 'Lỗi ' + response.status);
    error.status = response.status;
    error.code = data.error ? data.error.code : '';
    throw error;
  }
  return data;
}

const $ = (id) => document.getElementById(id);
const param = (name) => new URLSearchParams(location.search).get(name);
const money = (amount) => Number(amount).toLocaleString('vi-VN') + 'đ';
const time = (iso) => (iso ? new Date(iso).toLocaleString('vi-VN') : '');
const day = (ymd) => (ymd ? ymd.split('-').reverse().join('/') : '');      // '2027-11-21' -> '21/11/2027'

// Chống chèn mã HTML: mọi dữ liệu do người dùng nhập đều đi qua esc() trước khi đưa vào innerHTML
function esc(text) {
  return String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// Vẽ mã QR ngay trên trình duyệt từ nội dung do máy chủ trả về (thư viện js/qrcode.min.js). Trả về ảnh dạng data URL.
const qrImage = (text) => QRCode.toDataURL(text, { margin: 1, width: 260 });

// Đổi số giây thành mm:ss cho các đồng hồ đếm
function clock(seconds) {
  const s = Math.max(0, Math.round(seconds));
  return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
}

// Hiện thông báo trong một khối có sẵn trên trang. kind: ok | warn | bad | info
function show(id, kind, text) {
  $(id).className = 'notice ' + kind;
  $(id).textContent = text;
}

// Trạng thái đơn hàng: tên hiển thị và màu nhãn theo Design System
const ORDER_STATUS = {
  MOI_TAO: ['Mới tạo', 'off'],
  CHO_THANH_TOAN: ['Chờ thanh toán', 'warn'],
  THANH_TOAN_LECH: ['Thanh toán lệch', 'warn'],
  DA_COC: ['Đã cọc', 'info'],
  DA_THANH_TOAN: ['Đã thanh toán', 'info'],
  DA_XAC_NHAN: ['Sale đã gọi xác nhận', 'info'],
  DA_DONG_GOI: ['Đã đóng gói', 'info'],
  DANG_GIAO: ['Đang giao', 'info'],
  HOAN_TAT: ['Hoàn tất', 'ok'],
  DA_HUY: ['Đã hủy', 'bad'],
  HOAN_HANG: ['Hoàn hàng', 'bad']
};
function statusTag(status) {
  const [label, kind] = ORDER_STATUS[status] || [status, 'off'];
  return `<span class="tag ${kind}">${label}</span>`;
}
const DELIVERY = { PICKUP: 'Nhận tại cửa hàng', CITY: 'Giao nội thành', PROVINCE: 'Giao ngoại thành / đi tỉnh' };
const PAY_METHOD = { QR: 'Chuyển khoản QR', CASH: 'Tiền mặt', CARD: 'Quẹt thẻ', INSTALLMENT: 'TCTD giải ngân', COD: 'Thu hộ COD' };
const PAY_STATUS = { PENDING: ['Chờ chuyển khoản', 'warn'], PAID: ['Đã nhận', 'ok'], MISMATCH: ['Lệch số tiền', 'warn'], EXPIRED: ['Hết hạn', 'off'] };

// ---------------- Giỏ hàng: lưu trong trình duyệt (localStorage) ----------------
function getCart() {
  return JSON.parse(localStorage.getItem('cart') || '[]');      // [{ sku, qty }]
}
function saveCart(cart) {
  localStorage.setItem('cart', JSON.stringify(cart));
}
function addToCart(sku) {
  const cart = getCart();
  const line = cart.find((item) => item.sku === sku);
  if (line) line.qty += 1;
  else cart.push({ sku, qty: 1 });
  saveCart(cart);
}

// Tên hiển thị của từng vai trò nhân viên
const ROLE_NAME = { ADMIN: 'Chủ cửa hàng', SALE: 'Sale', KHO: 'Kho', THUNGAN: 'Thu ngân', MARKETING: 'Marketing' };

// ---------------- Đăng nhập nhanh khi demo ----------------
// Ô "Điền nhanh tài khoản" ở trang đăng nhập liệt kê mọi tài khoản đang hoạt động (máy chủ chỉ cho biết tên đăng nhập
// và vai trò). Mật khẩu để điền sẵn được nhớ TRÊN TRÌNH DUYỆT NÀY, trong localStorage, ở ba lúc: tạo tài khoản,
// đặt lại mật khẩu (trang Nhân viên) và đăng nhập thành công. Mật khẩu không gửi đi đâu; máy chủ chỉ lưu mật khẩu đã băm.
// Đây là tiện ích cho bản demo: triển khai thật thì đặt ENABLE_QUICK_LOGIN = false trong config.php.
const getQuickLogins = () => JSON.parse(localStorage.getItem('quick_logins') || '[]');
const saveQuickLogins = (list) => localStorage.setItem('quick_logins', JSON.stringify(list));
function rememberLogin(username, password) {
  const list = getQuickLogins();
  const old = list.find((a) => a.username === username);
  if (old) old.password = password; else list.push({ username, password });
  saveQuickLogins(list);
}

// Trang đầu tiên của từng vai trò sau khi đăng nhập
const FIRST_PAGE = { ADMIN: 'dashboard.html', SALE: 'orders.html', KHO: 'sourcing.html', THUNGAN: 'cashier.html', MARKETING: 'products.html' };

// ---------------- Thanh đầu trang của Website bán hàng ----------------
// ---------------- Đầu trang và chân trang của Website bán hàng (đổi giao diện ở v1.6.0) ----------------
// Thông tin liên hệ hiện ở chân trang. Đây là SỐ LIỆU MINH HỌA của đồ án: thay bằng thông tin thật của cửa hàng tại đây.
const STORE = {
  hotline: '1900 0000',
  email: 'hotro@minhtrimobile.vn',
  hours: '8:00 – 21:30, tất cả các ngày',
  address: 'Cửa hàng Minh Trí Mobile'
};

// Biểu tượng nét đơn, tô theo màu chữ (currentColor)
const ICON = {
  search: '<path d="M10.5 18a7.5 7.5 0 1 1 5.3-2.2L21 21"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>',
  bag: '<path d="M5 8h14l-1.2 12.2a1 1 0 0 1-1 .8H7.2a1 1 0 0 1-1-.8z"/><path d="M9 10V7a3 3 0 0 1 6 0v3"/>',
  receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
  admin: '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
  phone: '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a1 1 0 0 1-1 1A16 16 0 0 1 4 5a1 1 0 0 1 1-1z"/>',
  mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'
};
const icon = (name) => `<svg class="ico" viewBox="0 0 24 24" aria-hidden="true">${ICON[name]}</svg>`;

// Logo: ô vuông chữ M (giống favicon) và tên cửa hàng hai dòng
const LOGO = `<span class="mark" aria-hidden="true"><svg viewBox="0 0 32 32"><path d="M8 23V9h3.2l4.8 7.4L20.8 9H24v14h-3v-8.6l-4.2 6.4h-1.6L11 14.4V23z"/></svg></span>
  <span class="word"><b>MINH TRÍ</b><small>MOBILE</small></span>`;

function renderHeader(active) {
  const count = getCart().reduce((sum, item) => sum + item.qty, 0);
  // Góc phải: khách chưa đăng nhập thấy "Đăng nhập" (trang đó có cả tạo tài khoản và lối vào cho nhân viên),
  // khách đã đăng nhập thấy "Tài khoản"; nhân viên đã đăng nhập ở thẻ này có thêm "Quản trị"
  const staff = JSON.parse(session.getItem('user') || 'null');
  const customer = getCustomer();
  const action = (href, key, ico, label, sub, extra = '') =>
    `<a class="act ${active === key ? 'active' : ''}" href="${href}" ${extra}>${ico}<span><b>${label}</b><small>${sub}</small></span></a>`;
  const account = customer
    ? action('account.html', 'account', icon('user'), 'Tài khoản', 'Đơn hàng của tôi', `title="${esc(customer.full_name)}"`)
    : action('login.html', 'login', icon('user'), 'Đăng nhập', 'Tạo tài khoản');
  const admin = staff
    ? action(`admin/${FIRST_PAGE[staff.role]}`, '', icon('admin'), 'Quản trị', ROLE_NAME[staff.role] || '', `title="${esc(staff.full_name)}"`)
    : '';
  const cart = action('cart.html', 'cart', `<span class="badge-wrap">${icon('bag')}<span class="badge" id="cartCount">${count}</span></span>`,
    'Giỏ hàng', 'Của bạn', `aria-label="Giỏ hàng, ${count} sản phẩm"`);
  const q = location.pathname.endsWith('index.html') || /\/$/.test(location.pathname) ? (param('q') || '') : '';

  $('header').className = 'topbar shop';
  $('header').innerHTML = `
    <div class="inner">
      <a class="logo" href="index.html" aria-label="Minh Trí Mobile, về trang chủ">${LOGO}</a>
      <!-- Tìm theo hãng hoặc tên máy; kết quả hiện ở trang chủ -->
      <form class="search" action="index.html" method="get" role="search">
        <input type="search" name="q" value="${esc(q)}" placeholder="Bạn muốn tìm điện thoại nào?" aria-label="Tìm điện thoại" maxlength="60">
        <button type="submit" aria-label="Tìm">${icon('search')}</button>
      </form>
      <nav class="actions">
        ${action('track.html', 'track', icon('receipt'), 'Tra cứu', 'Đơn hàng')}
        <span class="staff">${account}${admin}</span>
        ${cart}
      </nav>
    </div>`;
  renderFooter();
}

// Chân trang: vẽ một lần cho mọi trang của Website bán hàng
function renderFooter() {
  if (document.getElementById('footer')) return;
  const year = new Date().getFullYear();
  document.body.insertAdjacentHTML('beforeend', `
    <footer class="footer" id="footer">
      <div class="inner">
        <div class="about">
          <a class="logo" href="index.html" aria-label="Minh Trí Mobile">${LOGO}</a>
          <p>Điện thoại chính hãng, giá và tồn kho đúng như tại quầy. Hết máy, cửa hàng tìm hàng cho bạn trong 10 đến 30 phút.</p>
        </div>
        <div>
          <h3>Hỗ trợ khách hàng</h3>
          <ul>
            <li><a href="index.html">Điện thoại</a></li>
            <li><a href="track.html">Tra cứu đơn hàng</a></li>
            <li><a href="warranty.html">Tra cứu bảo hành</a></li>
            <li><a href="cart.html">Giỏ hàng</a></li>
            <li><a href="${getCustomer() ? 'account.html' : 'login.html'}">Tài khoản khách hàng</a></li>
          </ul>
        </div>
        <div>
          <h3>Liên hệ</h3>
          <ul class="contact">
            <li>${icon('phone')}<span>Hotline: <b>${esc(STORE.hotline)}</b></span></li>
            <li>${icon('mail')}<span>${esc(STORE.email)}</span></li>
            <li>${icon('clock')}<span>${esc(STORE.hours)}</span></li>
          </ul>
        </div>
        <div>
          <h3>Thanh toán</h3>
          <ul class="pay">
            <li>Tiền mặt</li><li>Chuyển khoản QR</li><li>Quẹt thẻ</li><li>Trả góp</li>
          </ul>
        </div>
      </div>
      <div class="legal"><div class="inner">© ${year} Minh Trí Mobile. Website đồ án Tích hợp hệ thống, Nhóm 6.</div></div>
    </footer>`);
}

// ---------------- Hiển thị một đơn hàng cho khách ----------------
// Dùng chung cho trang tra cứu (track.html) và trang tài khoản (account.html). Hai trang có cùng các phần tử:
// orderCode, status, items, money, installmentLink, timeline, cancelBox, noCancel.
function drawOrder(o) {
  $('orderCode').textContent = 'Đơn ' + o.order_code;
  $('status').innerHTML = statusTag(o.status);
  $('items').innerHTML = o.items.map((i) => `<div class="row spread"><span>${esc(i.product_name)}</span><span class="price">${money(i.unit_price)}</span></div>`).join('');
  $('money').innerHTML = `
    <span>Hình thức nhận</span><span>${DELIVERY[o.delivery_type]}</span>
    <span>Tổng tiền</span><span>${money(o.total)}</span>
    <span>Đã thanh toán</span><b>${money(o.paid)}</b>
    ${o.status === 'DA_HUY' || o.status === 'HOAN_HANG'
      ? (o.refund_amount ? `<span>${o.refund_done ? 'Đã hoàn lại cho bạn' : 'Sẽ hoàn lại cho bạn'}</span><span>${money(o.refund_amount)}</span>` : '')
      : `<span>Còn phải trả</span><span>${money(o.remaining)}</span>`}`;

  // Đơn nhận tại cửa hàng đã cọc, còn tiền phải trả: khách có thể đăng ký trả góp phần còn lại (AC3.3.1)
  const canInstall = o.delivery_type === 'PICKUP' && o.remaining > 0 && ['DA_COC', 'DA_XAC_NHAN'].includes(o.status);
  $('installmentLink').classList.toggle('hidden', !canInstall);
  if (canInstall) {
    $('installmentLink').innerHTML = 'Muốn trả góp phần còn lại? ' + o.items.map((i) =>
      `<a href="product.html?id=${i.product_id}&sku=${encodeURIComponent(i.sku)}&order=${o.order_code}">Đăng ký trả góp cho ${esc(i.product_name)}</a>`).join(', ') + '.';
  }
  $('timeline').innerHTML = o.history.map((h) => `
    <li><b>${ORDER_STATUS[h.to_status][0]}</b><br><span class="small muted">${time(h.ts)}${h.note ? ' - ' + esc(h.note) : ''}</span></li>`).join('');
  $('cancelBox').classList.toggle('hidden', !o.can_cancel);
  $('noCancel').classList.toggle('hidden', o.can_cancel || ['DA_HUY', 'HOAN_TAT', 'HOAN_HANG'].includes(o.status));
}

// ---------------- Thông số chia nhóm (v1.4.0) ----------------
// Thông số lưu trong một ô văn bản: dòng "## Tên nhóm" mở một nhóm, các dòng "Tên: giá trị" bên dưới thuộc nhóm đó.
// Dữ liệu cũ chưa chia nhóm được tự xếp vào nhóm theo từ khóa ở đầu dòng.
const SPEC_GROUPS = [
  { title: 'Cấu hình & Bộ nhớ', hint: 'Chip: Apple A18 Pro\nRAM: 8 GB\nBộ nhớ trong: 256 GB\nHệ điều hành: iOS 18', keys: ['chip', 'cpu', 'ram', 'bộ nhớ', 'rom', 'hệ điều hành', 'gpu', 'vi xử lý'] },
  { title: 'Camera & Màn hình', hint: 'Màn hình: 6,3 inch OLED 120Hz\nCamera sau: 48 MP\nCamera trước: 12 MP', keys: ['màn hình', 'camera', 'độ phân giải', 'tần số quét', 'độ sáng', 'quay phim'] },
  { title: 'Pin & Sạc', hint: 'Dung lượng pin: 3582 mAh\nSạc nhanh: 25 W\nCổng sạc: USB-C', keys: ['pin', 'sạc', 'dung lượng pin'] },
  { title: 'Tiện ích', hint: 'Bảo mật: Face ID\nKháng nước, bụi: IP68', keys: ['bảo mật', 'kháng', 'chống nước', 'bút', 'vân tay', 'face id', 'loa', 'tính năng'] },
  { title: 'Kết nối', hint: 'Mạng di động: 5G\nSIM: 1 Nano SIM và 1 eSIM\nWi-Fi: Wi-Fi 7\nBluetooth: 5.3', keys: ['mạng', 'sim', 'wi-fi', 'wifi', 'bluetooth', 'nfc', 'gps', 'kết nối', 'jack'] },
  { title: 'Thiết kế & Chất liệu', hint: 'Chất liệu: Khung titan, mặt lưng kính\nKích thước: 149,6 x 71,5 x 8,25 mm\nKhối lượng: 199 g', keys: ['thiết kế', 'chất liệu', 'kích thước', 'khối lượng', 'trọng lượng', 'khung', 'mặt lưng'] }
];

// Dòng chưa có nhóm thuộc nhóm nào? So từ khóa với phần tên thông số (trước dấu hai chấm); không khớp thì vào "Tiện ích".
function guessSpecGroup(line) {
  const name = line.split(':')[0].trim().toLowerCase();
  // "Cổng sạc", "Sạc nhanh", "Pin" -> Pin & Sạc trước khi xét các nhóm khác
  const order = [SPEC_GROUPS[2], ...SPEC_GROUPS.filter((g, i) => i !== 2)];
  const found = order.find((g) => g.keys.some((k) => name.includes(k)));
  return found ? found.title : 'Tiện ích';
}

// Văn bản thông số -> [{ title, lines: ['Tên: giá trị', ...] }], đủ 6 nhóm chuẩn theo thứ tự (kể cả nhóm rỗng),
// sau đó là các nhóm có tên khác (nếu ai đó tự đặt).
function parseSpecs(text) {
  const groups = SPEC_GROUPS.map((g) => ({ title: g.title, lines: [] }));
  let currentGroup = null;
  for (const raw of String(text || '').split('\n')) {
    const line = raw.trim();
    if (!line) continue;
    if (line.startsWith('##')) {
      const title = line.replace(/^#+\s*/, '');
      currentGroup = groups.find((g) => g.title.toLowerCase() === title.toLowerCase());
      if (!currentGroup) { currentGroup = { title, lines: [] }; groups.push(currentGroup); }
      continue;
    }
    (currentGroup || groups.find((g) => g.title === guessSpecGroup(line))).lines.push(line);
  }
  return groups;
}

// [{ title, lines }] -> văn bản để lưu (bỏ nhóm rỗng)
function composeSpecs(groups) {
  return groups.filter((g) => g.lines.length).map((g) => `## ${g.title}\n${g.lines.join('\n')}`).join('\n');
}

// ---------------- Thu nhỏ ảnh trước khi tải lên (v1.4.0) ----------------
// Ảnh chụp từ điện thoại thường 3-10 MB. Ảnh lớn hơn 1,5 MB được thu về cạnh dài tối đa 1600px, lưu dạng JPEG
// (nền trắng), để tải nhanh và không vượt giới hạn của máy chủ. Ảnh nhỏ thì gửi nguyên bản.
async function shrinkImage(file) {
  if (file.size <= 1.5 * 1024 * 1024) return file;
  try {
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(bitmap.width * scale);
    canvas.height = Math.round(bitmap.height * scale);
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.85));
    return blob ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
  } catch (err) {
    return file;                      // không đọc được (không phải ảnh): cứ gửi, máy chủ sẽ báo lỗi rõ ràng
  }
}

// Tải các ảnh đã chọn lên cho một sản phẩm; trả về danh sách ảnh mới của sản phẩm
async function uploadProductImages(productId, files) {
  const form = new FormData();
  for (const file of files) form.append('images[]', await shrinkImage(file));
  return api(`/admin/products/${productId}/images`, 'POST', form);
}
