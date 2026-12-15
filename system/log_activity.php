<?php
function log_activity($conn, $username, $action, $details = null) {
    $stmt = $conn->prepare("INSERT INTO user_activity_log (username, action, details) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $username, $action, $details);
    $stmt->execute();
}
?>
