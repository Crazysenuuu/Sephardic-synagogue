<?php
// admin_api.php
header('Content-Type: application/json');

// Database configuration
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'contact_system');

function get_ip_address() {
    foreach (['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR'] as $key){
        if (array_key_exists($key, $_SERVER) === true){
            foreach (explode(',', $_SERVER[$key]) as $ip){
                $ip = trim($ip); // just to be safe
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false){
                    return $ip;
                }
            }
        }
    }
    return 'UNKNOWN';
}

function sendJsonResponse($success, $message, $data = []) {
    echo json_encode([
        'success' => $success,
        'message' => $message
    ] + $data);
    exit;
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
    sendJsonResponse(false, 'Database connection failed');
}

$action = $_REQUEST['action'] ?? '';

switch ($action) {
    case 'list':
        // Get all contacts with filters
        $status = $_GET['status'] ?? '';
        $search = $_GET['search'] ?? '';
        
        $sql = "SELECT * FROM contacts WHERE 1=1";
        $params = [];
        
        if (!empty($status)) {
            $sql .= " AND status = ?";
            $params[] = $status;
        }
        
        if (!empty($search)) {
            $sql .= " AND (name LIKE ? OR email LIKE ? OR subject LIKE ? OR message LIKE ?)";
            $searchTerm = "%$search%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }
        
        $sql .= " ORDER BY submitted_at DESC";
        
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $contacts = $stmt->fetchAll();
            
            // Get statistics
            $statsStmt = $pdo->query("
                SELECT 
                    COUNT(*) as total,
                    SUM(CASE WHEN status = 'new' THEN 1 ELSE 0 END) as new,
                    SUM(CASE WHEN status = 'read' THEN 1 ELSE 0 END) as `read`,
                    SUM(CASE WHEN status = 'replied' THEN 1 ELSE 0 END) as replied,
                    SUM(CASE WHEN status = 'archived' THEN 1 ELSE 0 END) as archived
                FROM contacts
            ");
            $stats = $statsStmt->fetch();
            
            sendJsonResponse(true, 'Contacts loaded', [
                'contacts' => $contacts,
                'stats' => $stats
            ]);
        } catch (PDOException $e) {
            sendJsonResponse(false, 'Failed to load contacts');
        }
        break;
    
    case 'get':
        // Get single contact
        $id = $_GET['id'] ?? 0;
        
        if (!$id) {
            sendJsonResponse(false, 'Invalid contact ID');
        }
        
        try {
            $stmt = $pdo->prepare("SELECT * FROM contacts WHERE id = ?");
            $stmt->execute([$id]);
            $contact = $stmt->fetch();
            
            if (!$contact) {
                sendJsonResponse(false, 'Contact not found');
            }
            
            // Mark as read if status is new
            if ($contact['status'] === 'new') {
                $updateStmt = $pdo->prepare("UPDATE contacts SET status = 'read' WHERE id = ?");
                $updateStmt->execute([$id]);
                $contact['status'] = 'read';
            }
            
            sendJsonResponse(true, 'Contact loaded', ['contact' => $contact]);
        } catch (PDOException $e) {
            sendJsonResponse(false, 'Failed to load contact');
        }
        break;
    
    case 'update_status':
        // Update contact status
        $id = $_POST['id'] ?? 0;
        $status = $_POST['status'] ?? '';
        
        if (!$id || !in_array($status, ['new', 'read', 'replied', 'archived'])) {
            sendJsonResponse(false, 'Invalid parameters');
        }
        
        try {
            $stmt = $pdo->prepare("UPDATE contacts SET status = ? WHERE id = ?");
            $stmt->execute([$status, $id]);
            
            sendJsonResponse(true, 'Status updated successfully');
        } catch (PDOException $e) {
            sendJsonResponse(false, 'Failed to update status');
        }
        break;
    
    case 'delete':
        // Delete contact
        $id = $_POST['id'] ?? 0;
        
        if (!$id) {
            sendJsonResponse(false, 'Invalid contact ID');
        }
        
        try {
            $stmt = $pdo->prepare("DELETE FROM contacts WHERE id = ?");
            $stmt->execute([$id]);
            
            sendJsonResponse(true, 'Contact deleted successfully');
        } catch (PDOException $e) {
            sendJsonResponse(false, 'Failed to delete contact');
        }
        break;
    
    case 'bulk_delete':
        // Bulk delete contacts
        $ids = $_POST['ids'] ?? '';
        
        if (empty($ids)) {
            sendJsonResponse(false, 'No contacts selected');
        }
        
        $idArray = explode(',', $ids);
        $placeholders = str_repeat('?,', count($idArray) - 1) . '?';
        
        try {
            $stmt = $pdo->prepare("DELETE FROM contacts WHERE id IN ($placeholders)");
            $stmt->execute($idArray);
            
            sendJsonResponse(true, 'Contacts deleted successfully');
        } catch (PDOException $e) {
            sendJsonResponse(false, 'Failed to delete contacts');
        }
        break;
    
    case 'export':
        // Export contacts to CSV
        $status = $_GET['status'] ?? '';
        
        $sql = "SELECT * FROM contacts WHERE 1=1";
        $params = [];
        
        if (!empty($status)) {
            $sql .= " AND status = ?";
            $params[] = $status;
        }
        
        $sql .= " ORDER BY submitted_at DESC";
        
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $contacts = $stmt->fetchAll();
            
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="contacts_' . date('Y-m-d') . '.csv"');
            
            $output = fopen('php://output', 'w');
            fputcsv($output, ['ID', 'Name', 'Email', 'Subject', 'Message', 'Status', 'IP Address', 'Submitted At']);
            
            foreach ($contacts as $contact) {
                fputcsv($output, [
                    $contact['id'],
                    $contact['name'],
                    $contact['email'],
                    $contact['subject'],
                    $contact['message'],
                    $contact['status'],
                    $contact['ip_address'],
                    $contact['submitted_at']
                ]);
            }
            
            fclose($output);
            exit;
        } catch (PDOException $e) {
            sendJsonResponse(false, 'Failed to export contacts');
        }
        break;
    
    default:

    case 'submit':
        // Handle contact form submission
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $message = trim($_POST['message'] ?? '');
        $ip_address = get_ip_address();

        if (empty($name) || empty($email) || empty($subject) || empty($message)) {
            sendJsonResponse(false, 'Please fill in all fields.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            sendJsonResponse(false, 'Invalid email format.');
        }

        try {
            $sql = "INSERT INTO contacts (name, email, subject, message, ip_address) VALUES (?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$name, $email, $subject, $message, $ip_address]);

            sendJsonResponse(true, 'Thank you for your message! It has been sent.');
        } catch (PDOException $e) {
            // In a real app, you would log this error
            sendJsonResponse(false, 'An error occurred while sending your message. Please try again later.');
        }
        break;
        sendJsonResponse(false, 'Invalid action');
}
?>