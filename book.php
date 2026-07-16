<?php
session_start();
header('Content-Type: application/json');

$adminUser = getenv('BARBER_ADMIN_USER') ?: 'admin';
$adminPass = getenv('BARBER_ADMIN_PASS') ?: 'admin123';
$toEmail = getenv('BARBER_BOOKING_EMAIL') ?: 'your-email@example.com';

function getDbConnection() {
    static $mysqli = null;

    if ($mysqli !== null) {
        return $mysqli;
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $mysqli = new mysqli('127.0.0.1', 'root', '', '', 3306);
    if ($mysqli->connect_error) {
        throw new Exception('Database connection failed: ' . $mysqli->connect_error);
    }

    $mysqli->query("CREATE DATABASE IF NOT EXISTS barbershop");
    $mysqli->select_db('barbershop');
    $mysqli->set_charset('utf8mb4');
    $mysqli->query("CREATE TABLE IF NOT EXISTS bookings (
        id VARCHAR(50) PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        phone VARCHAR(50) NOT NULL,
        service VARCHAR(100) NOT NULL,
        appointment_date DATE NOT NULL,
        appointment_time TIME NOT NULL,
        notes TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    return $mysqli;
}

function sendBookingEmail($toEmail, $booking) {
    if ($toEmail === 'your-email@example.com') {
        return;
    }

    $subject = 'New barber booking request';
    $message = "New booking request:\n\nName: {$booking['name']}\nPhone: {$booking['phone']}\nService: {$booking['service']}\nDate: {$booking['date']}\nTime: {$booking['time']}\nNotes: {$booking['notes']}";
    $headers = "From: no-reply@barbershop.local\r\nReply-To: {$booking['phone']}\r\nX-Mailer: PHP/" . phpversion();
    @mail($toEmail, $subject, $message, $headers);
}

function getJsonStorageFile() {
    $file = __DIR__ . '/bookings.json';
    if (!file_exists($file)) {
        file_put_contents($file, json_encode(['bookings' => []], JSON_PRETTY_PRINT));
    }
    return $file;
}

function loadJsonBookings() {
    $file = getJsonStorageFile();
    $content = file_get_contents($file);
    $data = json_decode($content, true);
    if (!is_array($data)) {
        $data = ['bookings' => []];
    }
    return $data['bookings'] ?? [];
}

function saveJsonBookings($bookings) {
    $file = getJsonStorageFile();
    file_put_contents($file, json_encode(['bookings' => $bookings], JSON_PRETTY_PRINT));
    return $file;
}

$mysqli = null;
try {
    $mysqli = getDbConnection();
} catch (Throwable $e) {
    $mysqli = null;
}

$action = $_POST['action'] ?? ($_GET['action'] ?? 'list');

if ($action === 'login') {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if ($username === $adminUser && $password === $adminPass) {
        $_SESSION['admin'] = true;
        echo json_encode(['success' => true, 'message' => 'Admin logged in.']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Invalid admin credentials.']);
    }
    exit;
}

if ($action === 'logout') {
    session_destroy();
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'book') {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $service = trim($_POST['service'] ?? '');
    $date = trim($_POST['date'] ?? '');
    $time = trim($_POST['time'] ?? '');
    $notes = trim($_POST['notes'] ?? '');

    if ($name === '' || $phone === '' || $service === '' || $date === '' || $time === '') {
        echo json_encode(['success' => false, 'message' => 'Please fill in all required fields.']);
        exit;
    }

    $id = uniqid('bk_', true);
    $status = 'pending';

    $booking = [
        'id' => $id,
        'name' => $name,
        'phone' => $phone,
        'service' => $service,
        'date' => $date,
        'time' => $time,
        'notes' => $notes,
        'status' => $status,
        'created_at' => date('Y-m-d H:i:s')
    ];

    if ($mysqli !== null) {
        $stmt = $mysqli->prepare("INSERT INTO bookings (id, name, phone, service, appointment_date, appointment_time, notes, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param('ssssssss', $id, $name, $phone, $service, $date, $time, $notes, $status);
        $stmt->execute();
    } else {
        $bookings = loadJsonBookings();
        $bookings[] = $booking;
        saveJsonBookings($bookings);
    }

    sendBookingEmail($toEmail, $booking);

    echo json_encode(['success' => true, 'message' => 'Booking request sent. Your appointment is pending approval.', 'booking' => $booking]);
    exit;
}

if ($action === 'approve' || $action === 'reject') {
    if (empty($_SESSION['admin'])) {
        echo json_encode(['success' => false, 'message' => 'Admin access required.']);
        exit;
    }

    $id = $_POST['id'] ?? '';
    $newStatus = $action === 'approve' ? 'approved' : 'rejected';

    if ($mysqli !== null) {
        $stmt = $mysqli->prepare("UPDATE bookings SET status = ? WHERE id = ?");
        $stmt->bind_param('ss', $newStatus, $id);
        $stmt->execute();

        if ($stmt->affected_rows > 0) {
            echo json_encode(['success' => true, 'message' => 'Booking updated.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Booking not found.']);
        }
    } else {
        $bookings = loadJsonBookings();
        $updated = false;
        foreach ($bookings as &$item) {
            if (($item['id'] ?? '') === $id) {
                $item['status'] = $newStatus;
                $updated = true;
                break;
            }
        }
        unset($item);
        if ($updated) {
            saveJsonBookings($bookings);
            echo json_encode(['success' => true, 'message' => 'Booking updated.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Booking not found.']);
        }
    }
    exit;
}

if ($action === 'status') {
    $phone = trim($_POST['phone'] ?? '');
    if ($mysqli !== null) {
        $stmt = $mysqli->prepare("SELECT * FROM bookings WHERE phone = ? ORDER BY created_at DESC LIMIT 1");
        $stmt->bind_param('s', $phone);
        $stmt->execute();
        $result = $stmt->get_result();
        $booking = $result->fetch_assoc();
    } else {
        $bookings = loadJsonBookings();
        $booking = null;
        foreach (array_reverse($bookings) as $item) {
            if (($item['phone'] ?? '') === $phone) {
                $booking = $item;
                break;
            }
        }
    }

    echo json_encode(['success' => true, 'booking' => $booking]);
    exit;
}

if ($action === 'list') {
    if (empty($_SESSION['admin'])) {
        echo json_encode(['success' => false, 'message' => 'Admin access required.']);
        exit;
    }

    if ($mysqli !== null) {
        $result = $mysqli->query("SELECT * FROM bookings ORDER BY created_at DESC");
        $bookings = $result->fetch_all(MYSQLI_ASSOC);
    } else {
        $bookings = loadJsonBookings();
        usort($bookings, function ($a, $b) {
            return strcmp($b['created_at'] ?? '', $a['created_at'] ?? '');
        });
    }
    echo json_encode(['success' => true, 'bookings' => $bookings]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Invalid action.']);
