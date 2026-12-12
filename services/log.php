<?php
// Ghi nhật ký và gửi thông báo.
// Trong đồ án, Telegram/Zalo/SMS/Email được GIẢ LẬP: tin nhắn được lưu vào bảng message_log
// và hiển thị ở trang simulator.html thay vì gửi ra ngoài.

// Gửi thông báo (FR64-FR65). $channel: TELEGRAM | ZALO | SMS | EMAIL
function notify($channel, $recipient, $content) {
    db_run('INSERT INTO message_log (channel, recipient, content, ts) VALUES (?, ?, ?, ?)',
        [$channel, $recipient, $content, now()]);
}

// Nhật ký thao tác (FR83, NFR06): ai làm gì, trên đối tượng nào, lúc nào
function audit($username, $action, $entity, $detail = '') {
    db_run('INSERT INTO audit_log (username, action, entity, detail, ts) VALUES (?, ?, ?, ?, ?)',
        [$username, $action, cut($entity, 100), $detail, now()]);
}

// Lịch sử đồng bộ với POS (FR09)
function sync_log($source, $event, $status, $detail = '') {
    db_run('INSERT INTO sync_log (source, event, status, detail, ts) VALUES (?, ?, ?, ?, ?)',
        [$source, cut($event, 50), $status, $detail, now()]);
}
