<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../config/config.php';

header("Content-Type: application/json");


// ==========================================
// AUTHENTICATION
// ==========================================
if (!isset($_SESSION['username'])) {
    echo json_encode(["success" => false, "error" => "Not logged in"]);
    exit;
}

$username = $_SESSION['username'];


// ==========================================
// GET MESSAGE
// ==========================================
$message = trim($_POST['message'] ?? '');

if ($message === '') {
    echo json_encode(["success" => false, "error" => "Message is empty"]);
    exit;
}


// ==========================================
// LOAD GEMINI API KEY
// ==========================================
$apiKey = $_ENV['GEMINI_API_KEY'] ?? getenv('GEMINI_API_KEY') ?? null;

if (!$apiKey) {
    echo json_encode(["success" => false, "error" => "Gemini API key missing"]);
    exit;
}


// ==========================================
// LOAD CHAT HISTORY FROM SESSION
// ==========================================
if (!isset($_SESSION['chat_history'])) {
    $_SESSION['chat_history'] = [];
}

// Append new user message to history
$_SESSION['chat_history'][] = [
    "role" => "user",
    "parts" => [["text" => $message]]
];


// ==========================================
// SYSTEM INSTRUCTION
// ==========================================
$systemInstruction = [
    "parts" => [[
        "text" => "You are a recruitment CRM AI assistant. Your tasks:
- Help recruiters manage candidates
- Analyse CVs
- Match candidates to jobs
- Create interview questions
- Write recruitment emails
- Explain recruitment processes
Be concise, professional, and practical."
    ]]
];


// ==========================================
// GEMINI CONFIG
// ==========================================
$model = "gemini-flash-latest";     // ✅ Most reliable, fast & free tier
// $model = "gemini-1.5-pro";        // ✅ More powerful
// $model = "gemini-2.0-flash";      // ✅ If your API key has access

$url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";


// ==========================================
// REQUEST BODY
// ==========================================
$payload = [
    "contents" => $_SESSION['chat_history']
];

// ==========================================
// CURL REQUEST WITH RETRY
// ==========================================
$maxRetries = 3;
$attempt = 0;
$httpCode = 0;
$response = false;

while ($attempt < $maxRetries && $httpCode !== 200) {

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => ["Content-Type: application/json"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 503) {
        $attempt++;
        sleep(2); // wait 2 seconds before retrying
    } else {
        break;
    }
}

if ($httpCode === 503) {
    echo json_encode([
        "success" => false,
        "error"   => "AI service is temporarily busy. Please try again in a moment."
    ]);
    exit;
}


// ==========================================
// DECODE GEMINI RESPONSE
// ==========================================
$result = json_decode($response, true);

if (!$result) {
    echo json_encode(["success" => false, "error" => "Invalid JSON from Gemini", "raw" => $response]);
    exit;
}

if ($httpCode !== 200) {
    echo json_encode([
        "success" => false,
        "error"   => "Gemini API error (HTTP {$httpCode})",
        "details" => $result['error']['message'] ?? $result
    ]);
    exit;
}


// ==========================================
// EXTRACT REPLY
// ==========================================
$reply = $result['candidates'][0]['content']['parts'][0]['text'] ?? null;

if (!$reply) {
    // Could be blocked by safety filters
    $finishReason = $result['candidates'][0]['finishReason'] ?? 'unknown';
    echo json_encode([
        "success" => false,
        "error"   => "No text returned. Finish reason: {$finishReason}",
        "debug"   => $result
    ]);
    exit;
}


// ==========================================
// APPEND AI REPLY TO HISTORY
// ==========================================
$_SESSION['chat_history'][] = [
    "role"  => "model",
    "parts" => [["text" => $reply]]
];

// Keep history to last 20 turns (40 entries) to avoid token bloat
if (count($_SESSION['chat_history']) > 40) {
    $_SESSION['chat_history'] = array_slice($_SESSION['chat_history'], -40);
}


// ==========================================
// SAVE TO DATABASE
// ==========================================
$stmt = $conn->prepare(
    "INSERT INTO crm_ai_chat (username, user_message, ai_response) VALUES (?, ?, ?)"
);

if (!$stmt) {
    echo json_encode(["success" => false, "error" => "DB prepare failed: " . $conn->error]);
    exit;
}

$stmt->bind_param("sss", $username, $message, $reply);

if (!$stmt->execute()) {
    echo json_encode(["success" => false, "error" => "DB insert failed: " . $stmt->error]);
    $stmt->close();
    exit;
}

$stmt->close();


// ==========================================
// RETURN RESPONSE
// ==========================================
echo json_encode([
    "success" => true,
    "reply"   => $reply
]);

exit;