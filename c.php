<?php
// contact_handler.php
header('Content-Type: application/json');

// Enable error reporting for debugging (disable in production)
error_reporting(E_ALL);
ini_set('display_errors', 0); // Set to 0 in production
ini_set('log_errors', 1);

// ============================================
// UPDATE THESE WITH YOUR DATABASE CREDENTIALS
// ============================================
define('DB_HOST', 'localhost');
define('DB_USER', 'root');              // Change this to your DB username
define('DB_PASS', '');                  // Change this to your DB password
define('DB_NAME', 'contact_system');

// Rate limiting (max 3 submissions per IP per hour)
define('MAX_SUBMISSIONS_PER_HOUR', 3);

function sendJsonResponse($success, $message, $data = []) {
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ]);
    exit;
}

function getClientIP() {
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        return $_SERVER['REMOTE_ADDR'];
    }
}

function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function sanitizeInput($data) {
    return htmlspecialchars(strip_tags(trim($data)));
}

// Only accept POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJsonResponse(false, 'Invalid request method');
}

// Get and validate form data
$name = isset($_POST['name']) ? sanitizeInput($_POST['name']) : '';
$email = isset($_POST['email']) ? sanitizeInput($_POST['email']) : '';
$subject = isset($_POST['subject']) ? sanitizeInput($_POST['subject']) : '';
$message = isset($_POST['message']) ? sanitizeInput($_POST['message']) : '';

// Validation
$errors = [];

if (empty($name) || strlen($name) < 2) {
    $errors[] = 'Name must be at least 2 characters long';
}

if (empty($email) || !validateEmail($email)) {
    $errors[] = 'Please provide a valid email address';
}

if (empty($subject) || strlen($subject) < 3) {
    $errors[] = 'Subject must be at least 3 characters long';
}

if (empty($message) || strlen($message) < 10) {
    $errors[] = 'Message must be at least 10 characters long';
}

if (!empty($errors)) {
    sendJsonResponse(false, implode(', ', $errors));
}

// Connect to database
try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    error_log('Database connection error: ' . $e->getMessage());
    sendJsonResponse(false, 'Database connection failed. Please try again later.');
}

$clientIP = getClientIP();

// Check rate limiting
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as submission_count 
        FROM submission_log 
        WHERE ip_address = ? 
        AND submitted_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
    ");
    $stmt->execute([$clientIP]);
    $result = $stmt->fetch();
    
    if ($result && $result['submission_count'] >= MAX_SUBMISSIONS_PER_HOUR) {
        sendJsonResponse(false, 'Too many submissions. Please try again later.');
    }
} catch (PDOException $e) {
    // If submission_log table doesn't exist, continue anyway
    error_log('Rate limit check error: ' . $e->getMessage());
}

// Insert contact submission
try {
    $stmt = $pdo->prepare("
        INSERT INTO contacts (name, email, subject, message, ip_address, status, submitted_at) 
        VALUES (?, ?, ?, ?, ?, 'new', NOW())
    ");
    
    $result = $stmt->execute([$name, $email, $subject, $message, $clientIP]);
    
    if (!$result) {
        sendJsonResponse(false, 'Failed to save your message. Please try again.');
    }
    
    $insertedId = $pdo->lastInsertId();
    
    // Log submission for rate limiting (optional)
    try {
        $logStmt = $pdo->prepare("INSERT INTO submission_log (ip_address, submitted_at) VALUES (?, NOW())");
        $logStmt->execute([$clientIP]);
    } catch (PDOException $e) {
        // Continue even if logging fails
        error_log('Submission log error: ' . $e->getMessage());
    }
    
    // Optional: Send email notification to admin
    $adminEmail = 'info@chouvaisrael.org'; // Change this to your email
    $emailSubject = 'New Contact Form Submission: ' . $subject;
    $emailMessage = "You have received a new message from your website contact form.\n\n";
    $emailMessage .= "Name: $name\n";
    $emailMessage .= "Email: $email\n";
    $emailMessage .= "Subject: $subject\n\n";
    $emailMessage .= "Message:\n$message\n\n";
    $emailMessage .= "---\n";
    $emailMessage .= "Submitted: " . date('Y-m-d H:i:s') . "\n";
    $emailMessage .= "IP Address: $clientIP\n";
    
    $headers = "From: noreply@chouvaisrael.org\r\n";
    $headers .= "Reply-To: $email\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();
    
    // Uncomment the line below to enable email notifications
    // @mail($adminEmail, $emailSubject, $emailMessage, $headers);
    
    sendJsonResponse(true, 'Thank you! Your message has been sent successfully.', [
        'id' => $insertedId
    ]);
    
} catch (PDOException $e) {
    error_log('Database insert error: ' . $e->getMessage());
    sendJsonResponse(false, 'Failed to save your message. Please try again.');
}
?>