<?php
// contact_handler.php
header('Content-Type: application/json');

// Database configuration
define('DB_HOST', 'localhost');
define('DB_USER', 'your_username');
define('DB_PASS', 'your_password');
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
    
    if ($result['submission_count'] >= MAX_SUBMISSIONS_PER_HOUR) {
        sendJsonResponse(false, 'Too many submissions. Please try again later.');
    }
} catch (PDOException $e) {
    sendJsonResponse(false, 'Error checking submission rate. Please try again.');
}

// Insert contact submission
try {
    $stmt = $pdo->prepare("
        INSERT INTO contacts (name, email, subject, message, ip_address) 
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->execute([$name, $email, $subject, $message, $clientIP]);
    
    // Log submission for rate limiting
    $logStmt = $pdo->prepare("INSERT INTO submission_log (ip_address) VALUES (?)");
    $logStmt->execute([$clientIP]);
    
    // Optional: Send email notification
    $to = 'your-email@example.com';
    $emailSubject = 'New Contact Form Submission: ' . $subject;
    $emailMessage = "Name: $name\nEmail: $email\nSubject: $subject\n\nMessage:\n$message";
    $headers = "From: noreply@yourdomain.com\r\n";
    $headers .= "Reply-To: $email\r\n";
    
    mail($to, $emailSubject, $emailMessage, $headers);
    
    sendJsonResponse(true, 'Thank you! Your message has been sent successfully.');
    
} catch (PDOException $e) {
    sendJsonResponse(false, 'Failed to save your message. Please try again.');
}
?>
// Contact Form AJAX Handler
document.addEventListener('DOMContentLoaded', function() {
    const contactForm = document.getElementById('contactForm');
    const submitBtn = document.getElementById('submitBtn');
    const alertDiv = document.getElementById('contactAlert');

    contactForm.addEventListener('submit', async function(e) {
        e.preventDefault();
        
        // Disable submit button
        submitBtn.disabled = true;
        submitBtn.textContent = 'Sending...';
        
        // Hide previous alerts
        alertDiv.className = 'alert';
        alertDiv.style.display = 'none';
        
        // Get form data
        const formData = new FormData(contactForm);
        
        try {
            const response = await fetch('contact_handler.php', {
                method: 'POST',
                body: formData
            });
            
            const result = await response.json();
            
            // Show alert
            alertDiv.style.display = 'block';
            
            if (result.success) {
                alertDiv.className = 'alert alert-success';
                alertDiv.textContent = result.message;
                contactForm.reset();
            } else {
                alertDiv.className = 'alert alert-error';
                alertDiv.textContent = result.message;
            }
            
        } catch (error) {
            alertDiv.style.display = 'block';
            alertDiv.className = 'alert alert-error';
            alertDiv.textContent = 'An error occurred. Please try again.';
        } finally {
            // Re-enable submit button
            submitBtn.disabled = false;
            submitBtn.textContent = 'Send Message';
            
            // Auto-hide success message after 5 seconds
            if (alertDiv.classList.contains('alert-success')) {
                setTimeout(() => {
                    alertDiv.style.display = 'none';
                }, 5000);
            }
        }
    });
});

// Add CSS for alerts (if not already present)
const style = document.createElement('style');
style.textContent = `
    .alert {
        padding: 15px;
        margin-bottom: 20px;
        border-radius: 4px;
        display: none;
    }
    
    .alert-success {
        background-color: #d4edda;
        color: #155724;
        border: 1px solid #c3e6cb;
    }
    
    .alert-error {
        background-color: #f8d7da;
        color: #721c24;
        border: 1px solid #f5c6cb;
    }
`;
document.head.appendChild(style);