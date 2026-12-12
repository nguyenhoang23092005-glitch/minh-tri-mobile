<?php
// Đưa Product Backlog của nhóm lên GitHub: tạo nhãn (label), mốc (milestone) và Issue theo scripts/backlog.json.
// Chạy MỘT lần sau khi đã tạo kho trên GitHub. Chạy lại cũng an toàn: thứ gì đã có (trùng tên) thì bỏ qua.
//
// Cách chạy trên Windows (XAMPP), trong thư mục dự án:
//   C:\xampp\php\php.exe scripts\tao_backlog_github.php ten-tai-khoan/ten-kho
// Thêm --thu để chỉ in ra những gì sẽ tạo, không gửi gì lên GitHub.
//
// Script hỏi mã truy cập (Personal access token). Tạo mã ở GitHub: Settings > Developer settings >
// Personal access tokens > Fine-grained tokens > Generate new token, chọn đúng kho này,
// Repository permissions > Issues: Read and write. Dùng xong có thể xóa mã đi.
// Mã chỉ dùng trong lần chạy này, không được lưu vào tệp nào.

if (PHP_SAPI !== 'cli') exit("Chỉ chạy bằng dòng lệnh.\n");

$args = array_slice($argv, 1);
$dryRun = in_array('--thu', $args, true);
$repo = current(array_filter($args, function ($a) { return strpos($a, '--') !== 0; }));
if (!$repo || !preg_match('#^[\w.-]+/[\w.-]+$#', $repo)) {
    exit("Cách dùng: php scripts/tao_backlog_github.php ten-tai-khoan/ten-kho [--thu]\n");
}
$data = json_decode(file_get_contents(__DIR__ . '/backlog.json'), true);
if (!$data) exit("Không đọc được scripts/backlog.json\n");

if ($dryRun) {
    echo "CHẠY THỬ: không gửi gì lên GitHub.\n";
    foreach ($data['labels'] as $l) echo "Nhãn      {$l['name']}\n";
    foreach ($data['milestones'] as $m) echo "Mốc       {$m['title']} ({$m['state']})\n";
    foreach ($data['issues'] as $i) echo "Issue     [{$i['state']}] {$i['title']}  <- {$i['milestone']}\n";
    exit;
}

$api = rtrim(getenv('GITHUB_API') ?: 'https://api.github.com', '/');    // GITHUB_API chỉ dùng khi kiểm thử với máy chủ giả
$token = getenv('GITHUB_TOKEN');
if (!$token) {
    echo "Dán mã truy cập GitHub (Personal access token) rồi Enter: ";
    $token = trim((string) fgets(STDIN));
}
if ($token === '') exit("Chưa có mã truy cập.\n");

// Gửi một yêu cầu tới GitHub, trả về [mã HTTP, dữ liệu JSON]
function github($method, $path, $body = null) {
    global $api, $token, $repo;
    $ch = curl_init($api . '/repos/' . $repo . $path);
    $headers = ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28',
                'Authorization: Bearer ' . $token, 'User-Agent: minh-tri-mobile-backlog'];
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
                            CURLOPT_TIMEOUT => 30]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    // PHP của XAMPP trên Windows thường chưa khai báo bộ chứng chỉ gốc: dùng bộ có sẵn trong XAMPP nếu tìm thấy
    if (!ini_get('curl.cainfo')) {
        foreach (['C:\\xampp\\apache\\bin\\curl-ca-bundle.crt', 'D:\\xampp\\apache\\bin\\curl-ca-bundle.crt'] as $bundle) {
            if (is_file($bundle)) { curl_setopt($ch, CURLOPT_CAINFO, $bundle); break; }
        }
    }
    $raw = curl_exec($ch);
    if ($raw === false) exit('Không kết nối được GitHub: ' . curl_error($ch) . "\n");
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, json_decode($raw, true)];
}

function stop_on_error($status, $data, $what) {
    if ($status === 401) exit("Mã truy cập sai hoặc đã hết hạn.\n");
    if ($status === 403 || $status === 404) {
        exit("$what: GitHub từ chối (HTTP $status). Kiểm tra tên kho và quyền 'Issues: Read and write' của mã truy cập.\n");
    }
    if ($status >= 300) exit("$what: lỗi HTTP $status " . ($data['message'] ?? '') . "\n");
}

// Lấy hết danh sách (GitHub trả mỗi trang tối đa 100 mục)
function github_all($path) {
    $all = [];
    for ($page = 1; ; $page++) {
        [$status, $data] = github('GET', $path . (strpos($path, '?') === false ? '?' : '&') . "per_page=100&page=$page");
        stop_on_error($status, $data, 'Đọc dữ liệu');
        $all = array_merge($all, $data);
        if (count($data) < 100) return $all;
    }
}

[$status, $info] = github('GET', '');
stop_on_error($status, $info, "Mở kho $repo");
echo "Kho: {$info['full_name']}\n";

// 1. Nhãn
$created = 0;
foreach ($data['labels'] as $label) {
    [$status, $res] = github('POST', '/labels', $label);
    if ($status === 422) continue;                                    // đã có nhãn này
    stop_on_error($status, $res, "Tạo nhãn {$label['name']}");
    $created++;
}
echo "Nhãn: tạo mới $created, đã có " . (count($data['labels']) - $created) . "\n";

// 2. Mốc (milestone)
$milestones = [];
foreach (github_all('/milestones?state=all') as $m) $milestones[$m['title']] = $m['number'];
foreach ($data['milestones'] as $m) {
    if (isset($milestones[$m['title']])) continue;
    [$status, $res] = github('POST', '/milestones', ['title' => $m['title'], 'description' => $m['description']]);
    stop_on_error($status, $res, "Tạo mốc {$m['title']}");
    $milestones[$m['title']] = $res['number'];
    echo "Mốc: {$m['title']}\n";
}

// 3. Issue. Việc đã xong thì tạo rồi đóng ngay ("completed"), để bảng tiến độ thấy phần đã làm.
$existing = [];
foreach (github_all('/issues?state=all') as $i) {
    if (!isset($i['pull_request'])) $existing[$i['title']] = true;     // danh sách này có cả PR, bỏ qua PR
}
$made = 0;
foreach ($data['issues'] as $issue) {
    if (isset($existing[$issue['title']])) continue;
    [$status, $res] = github('POST', '/issues', ['title' => $issue['title'], 'body' => $issue['body'],
        'labels' => $issue['labels'], 'milestone' => $milestones[$issue['milestone']]]);
    stop_on_error($status, $res, "Tạo Issue {$issue['title']}");
    if ($issue['state'] === 'closed') {
        [$status, $res2] = github('PATCH', '/issues/' . $res['number'], ['state' => 'closed', 'state_reason' => 'completed']);
        stop_on_error($status, $res2, "Đóng Issue #{$res['number']}");
    }
    echo "Issue #{$res['number']}: {$issue['title']}\n";
    $made++;
    usleep(getenv("GITHUB_API") ? 0 : 800000);              // GitHub giới hạn tốc độ tạo nội dung: nghỉ một chút giữa hai Issue
}

// 4. Đóng các mốc đã xong (sau khi đã gắn Issue vào)
foreach ($data['milestones'] as $m) {
    if ($m['state'] === 'closed') github('PATCH', '/milestones/' . $milestones[$m['title']], ['state' => 'closed']);
}
echo "Xong: tạo $made Issue mới. Mở https://github.com/$repo/issues để xem.\n";
