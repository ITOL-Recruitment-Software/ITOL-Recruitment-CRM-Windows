<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/parser.php';
require_once __DIR__ . '/match.php';

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $job_id = $_POST['job_id'];
    $name = $_POST['name'];
    $file = $_FILES['cv']['tmp_name'];
    $target = "uploads/" . uniqid() . ".pdf";
    
    if (move_uploaded_file($file, $target)) {
        $cvText = extractTextFromPDF($target);
        
        // Get keywords for this job
        $stmt = $conn->prepare("SELECT keywords FROM jobs WHERE id = ?");
        $stmt->bind_param("i", $job_id);
        $stmt->execute();
        $job = $stmt->get_result()->fetch_assoc();
        
        $score = calculateMatch($cvText, $job['keywords']);
        
        // Save application
        $insert = $conn->prepare("INSERT INTO applications (job_id, applicant_name, cv_path, match_score) VALUES (?, ?, ?, ?)");
        $insert->bind_param("issi", $job_id, $name, $target, $score);
        $insert->execute();
        
        echo "Application submitted! Match score: $score%";
    }
}
?>