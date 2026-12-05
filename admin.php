<?php
declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$configPath = __DIR__ . DIRECTORY_SEPARATOR . 'admin-config.php';
if (!is_file($configPath)) {
    http_response_code(503);
    exit('Admin belum dikonfigurasi. Salin admin-config.example.php menjadi admin-config.php dan ikuti petunjuk di README.md.');
}

$config = require $configPath;
if (
    !is_array($config)
    || !isset($config['database']['host'], $config['database']['name'], $config['database']['username'], $config['database']['password'])
    || !isset($config['admin_password_hash'])
    || !is_string($config['admin_password_hash'])
    || $config['admin_password_hash'] === ''
) {
    http_response_code(503);
    exit('Konfigurasi admin tidak lengkap. Periksa admin-config.php dan petunjuk di README.md.');
}

if (!extension_loaded('pdo_mysql')) {
    http_response_code(500);
    exit('Ekstensi PDO MySQL belum aktif pada server PHP.');
}

try {
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=utf8mb4',
        $config['database']['host'],
        $config['database']['name']
    );
    $pdo = new PDO($dsn, $config['database']['username'], $config['database']['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS guest_complaints (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            guest_name VARCHAR(120) NOT NULL,
            room_number VARCHAR(30) NOT NULL,
            stay_date DATE NOT NULL,
            category VARCHAR(60) NOT NULL,
            complaint TEXT NOT NULL,
            INDEX idx_guest_complaints_created_at (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
} catch (PDOException $exception) {
    error_log('Complaint admin database error: ' . $exception->getMessage());
    http_response_code(500);
    exit('Tidak dapat terhubung ke database keluhan. Periksa konfigurasi database di admin-config.php.');
}

session_set_cookie_params([
    'httponly' => true,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['login']) && $_GET['login'] === '1') {
    $_SESSION['admin_authenticated'] = false;
    session_regenerate_id(true);
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(): bool
{
    return isset($_POST['csrf_token'], $_SESSION['csrf_token'])
        && is_string($_POST['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $_POST['csrf_token']);
}

function redirectToAdmin(): void
{
    header('Location: admin.php');
    exit;
}

function renderNotice(string $message, bool $isError = false): void
{
    $class = $isError ? 'admin-notice admin-notice-error' : 'admin-notice';
    echo '<div class="' . $class . '" role="status">' . h($message) . '</div>';
}

$error = '';
$success = '';
$categories = ['Kebersihan', 'Fasilitas', 'Pelayanan', 'Makanan & Minuman', 'Lainnya'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba kembali.';
    } elseif (($_POST['action'] ?? '') === 'login') {
        $password = $_POST['password'] ?? '';
        if (is_string($password) && password_verify($password, $config['admin_password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_authenticated'] = true;
            redirectToAdmin();
        }
        $error = 'Password admin tidak sesuai.';
    } elseif (($_POST['action'] ?? '') === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirectToAdmin();
    } elseif (
        in_array(($_POST['action'] ?? ''), ['add_complaint', 'update_complaint'], true)
        && ($_SESSION['admin_authenticated'] ?? false) === true
    ) {
        $action = $_POST['action'];
        $guestName = isset($_POST['guest_name']) && is_string($_POST['guest_name']) ? trim($_POST['guest_name']) : '';
        $roomNumber = isset($_POST['room_number']) && is_string($_POST['room_number']) ? trim($_POST['room_number']) : '';
        $stayDate = isset($_POST['stay_date']) && is_string($_POST['stay_date']) ? trim($_POST['stay_date']) : '';
        $category = isset($_POST['category']) && is_string($_POST['category']) ? trim($_POST['category']) : '';
        $complaint = isset($_POST['complaint']) && is_string($_POST['complaint']) ? trim($_POST['complaint']) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $stayDate);
        $dateErrors = DateTimeImmutable::getLastErrors();
        $validDate = $date !== false
            && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0))
            && $date->format('Y-m-d') === $stayDate;
        $recordId = isset($_POST['complaint_id']) && is_string($_POST['complaint_id']) && ctype_digit($_POST['complaint_id'])
            ? (int) $_POST['complaint_id']
            : 0;

        if (
            $guestName === ''
            || mb_strlen($guestName) > 120
            || $roomNumber === ''
            || mb_strlen($roomNumber) > 30
            || !$validDate
            || !in_array($category, $categories, true)
            || $complaint === ''
            || mb_strlen($complaint) > 10000
            || ($action === 'update_complaint' && $recordId < 1)
        ) {
            $error = 'Lengkapi semua kolom dengan benar. Keluhan maksimal 10.000 karakter.';
        } elseif ($action === 'update_complaint') {
            $findStatement = $pdo->prepare('SELECT id FROM guest_complaints WHERE id = :id');
            $findStatement->execute(['id' => $recordId]);
            if ($findStatement->fetch() === false) {
                $error = 'Data keluhan tidak ditemukan.';
            } else {
                $statement = $pdo->prepare(
                    'UPDATE guest_complaints
                     SET guest_name = :guest_name, room_number = :room_number, stay_date = :stay_date,
                         category = :category, complaint = :complaint
                     WHERE id = :id'
                );
                $statement->execute([
                    'guest_name' => $guestName,
                    'room_number' => $roomNumber,
                    'stay_date' => $stayDate,
                    'category' => $category,
                    'complaint' => $complaint,
                    'id' => $recordId,
                ]);
                $_SESSION['flash_success'] = 'Keluhan berhasil diperbarui.';
                redirectToAdmin();
            }
        } else {
            $statement = $pdo->prepare(
                'INSERT INTO guest_complaints (guest_name, room_number, stay_date, category, complaint)
                 VALUES (:guest_name, :room_number, :stay_date, :category, :complaint)'
            );
            $statement->execute([
                'guest_name' => $guestName,
                'room_number' => $roomNumber,
                'stay_date' => $stayDate,
                'category' => $category,
                'complaint' => $complaint,
            ]);
            $_SESSION['flash_success'] = 'Keluhan berhasil dicatat.';
            redirectToAdmin();
        }
    } elseif (($_POST['action'] ?? '') === 'delete_complaint' && ($_SESSION['admin_authenticated'] ?? false) === true) {
        $recordId = isset($_POST['complaint_id']) && is_string($_POST['complaint_id']) && ctype_digit($_POST['complaint_id'])
            ? (int) $_POST['complaint_id']
            : 0;
        if ($recordId < 1) {
            $error = 'Data keluhan tidak valid.';
        } else {
            $statement = $pdo->prepare('DELETE FROM guest_complaints WHERE id = :id');
            $statement->execute(['id' => $recordId]);
            if ($statement->rowCount() === 0) {
                $error = 'Data keluhan tidak ditemukan atau sudah dihapus.';
            } else {
                $_SESSION['flash_success'] = 'Keluhan berhasil dihapus.';
                redirectToAdmin();
            }
        }
    }
}

if (isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success'])) {
    $success = $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}

$authenticated = ($_SESSION['admin_authenticated'] ?? false) === true;
$editComplaint = null;
if ($authenticated && isset($_GET['edit'])) {
    $editId = is_string($_GET['edit']) && ctype_digit($_GET['edit']) ? (int) $_GET['edit'] : 0;
    if ($editId > 0) {
        $statement = $pdo->prepare(
            'SELECT id, guest_name, room_number, stay_date, category, complaint
             FROM guest_complaints WHERE id = :id'
        );
        $statement->execute(['id' => $editId]);
        $editComplaint = $statement->fetch() ?: null;
    }
    if ($editComplaint === null && $error === '') {
        $error = 'Data keluhan tidak ditemukan.';
    }
}
$formValues = $editComplaint ?: [
    'guest_name' => '',
    'room_number' => '',
    'stay_date' => date('Y-m-d'),
    'category' => $categories[0],
    'complaint' => '',
];
if (
    $authenticated
    && $editComplaint !== null
    && $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'update_complaint'
) {
    foreach (['guest_name', 'room_number', 'stay_date', 'category', 'complaint'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) {
            $formValues[$field] = trim($_POST[$field]);
        }
    }
}
if ($authenticated && isset($_GET['export']) && $_GET['export'] === 'csv') {
    $statement = $pdo->query(
        'SELECT id, created_at, guest_name, room_number, stay_date, category, complaint
         FROM guest_complaints ORDER BY created_at ASC, id ASC'
    );
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="keluhan-tamu-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        http_response_code(500);
        exit('Gagal membuat file CSV.');
    }
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['ID', 'Waktu Dicatat', 'Nama Tamu', 'Nomor Kamar', 'Tanggal Menginap', 'Kategori', 'Keluhan'], ',', '"', '');
    while ($row = $statement->fetch()) {
        $values = [
            (string) $row['id'],
            (string) $row['created_at'],
            (string) $row['guest_name'],
            (string) $row['room_number'],
            (string) $row['stay_date'],
            (string) $row['category'],
            (string) $row['complaint'],
        ];
        foreach ($values as &$value) {
            if (preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1) {
                $value = "'" . $value;
            }
        }
        unset($value);
        fputcsv($output, $values, ',', '"', '');
    }
    fclose($output);
    exit;
}

$complaints = [];
if ($authenticated) {
    $complaints = $pdo->query(
        'SELECT id, created_at, guest_name, room_number, stay_date, category, complaint
         FROM guest_complaints ORDER BY created_at DESC, id DESC'
    )->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Keluhan | The Himana Hotel</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Jost:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
</head>
<body class="admin-body">
<main class="admin-shell<?php echo $authenticated ? '' : ' admin-login'; ?>">
    <?php if (!$authenticated): ?>
        <a class="admin-back" href="index.html">&larr; Kembali ke halaman utama</a>
        <section class="admin-card">
            <h1>Admin<span>Keluhan Tamu</span></h1>
            <h2>Masuk</h2>
            <?php if ($error !== ''): renderNotice($error, true); endif; ?>
            <form class="admin-form" method="post" action="admin.php">
                <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                <input type="hidden" name="action" value="login">
                <div class="admin-field">
                    <label for="password">Password admin</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <div class="admin-actions">
                    <button class="admin-button" type="submit">Masuk</button>
                </div>
            </form>
        </section>
    <?php else: ?>
        <header class="admin-header">
            <h1>Keluhan Tamu<span>The Himana Hotel &middot; Malang</span></h1>
            <div class="admin-actions">
                <a class="admin-link-button" href="admin.php?export=csv">Unduh CSV</a>
                <form method="post" action="admin.php">
                    <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                    <input type="hidden" name="action" value="logout">
                    <button class="admin-button admin-button-secondary" type="submit">Keluar</button>
                </form>
            </div>
        </header>
        <?php if ($error !== ''): renderNotice($error, true); endif; ?>
        <?php if ($success !== ''): renderNotice($success); endif; ?>
        <section class="admin-card">
            <h2><?php echo $editComplaint !== null ? 'Edit Keluhan' : 'Catat Keluhan Baru'; ?></h2>
            <form class="admin-form" method="post" action="admin.php<?php echo $editComplaint !== null ? '?edit=' . (int) $editComplaint['id'] : ''; ?>">
                <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                <input type="hidden" name="action" value="<?php echo $editComplaint !== null ? 'update_complaint' : 'add_complaint'; ?>">
                <?php if ($editComplaint !== null): ?>
                    <input type="hidden" name="complaint_id" value="<?php echo (int) $editComplaint['id']; ?>">
                <?php endif; ?>
                <div class="admin-field">
                    <label for="guest_name">Nama tamu</label>
                    <input id="guest_name" name="guest_name" maxlength="120" value="<?php echo h((string) $formValues['guest_name']); ?>" required>
                </div>
                <div class="admin-field">
                    <label for="room_number">Nomor kamar</label>
                    <input id="room_number" name="room_number" maxlength="30" value="<?php echo h((string) $formValues['room_number']); ?>" required>
                </div>
                <div class="admin-field">
                    <label for="stay_date">Tanggal menginap</label>
                    <input id="stay_date" name="stay_date" type="date" value="<?php echo h((string) $formValues['stay_date']); ?>" required>
                </div>
                <div class="admin-field">
                    <label for="category">Kategori keluhan</label>
                    <select id="category" name="category" required>
                        <?php foreach ($categories as $categoryOption): ?>
                            <option value="<?php echo h($categoryOption); ?>"<?php echo $formValues['category'] === $categoryOption ? ' selected' : ''; ?>><?php echo h($categoryOption); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="admin-field admin-field-full">
                    <label for="complaint">Keluhan tamu</label>
                    <textarea id="complaint" name="complaint" maxlength="10000" required><?php echo h((string) $formValues['complaint']); ?></textarea>
                </div>
                <div class="admin-actions admin-field-full">
                    <button class="admin-button" type="submit"><?php echo $editComplaint !== null ? 'Simpan Perubahan' : 'Simpan Keluhan'; ?></button>
                    <?php if ($editComplaint !== null): ?>
                        <a class="admin-link-button admin-button-secondary" href="admin.php">Batal</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>
        <section class="admin-card">
            <h2>Data Keluhan (<?php echo count($complaints); ?>)</h2>
            <?php if (count($complaints) === 0): ?>
                <p class="admin-muted">Belum ada keluhan yang tercatat.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead>
                        <tr>
                            <th>Waktu dicatat</th>
                            <th>Tamu / Kamar</th>
                            <th>Tanggal menginap</th>
                            <th>Kategori</th>
                            <th>Keluhan</th>
                            <th>Aksi</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($complaints as $complaintRow): ?>
                            <tr>
                                <td><?php echo h((string) $complaintRow['created_at']); ?></td>
                                <td><?php echo h((string) $complaintRow['guest_name']); ?><br><span class="admin-muted">Kamar <?php echo h((string) $complaintRow['room_number']); ?></span></td>
                                <td><?php echo h((string) $complaintRow['stay_date']); ?></td>
                                <td><?php echo h((string) $complaintRow['category']); ?></td>
                                <td class="admin-complaint"><?php echo h((string) $complaintRow['complaint']); ?></td>
                                <td>
                                    <div class="admin-row-actions">
                                        <a class="admin-link-button admin-button-small" href="admin.php?edit=<?php echo (int) $complaintRow['id']; ?>">Edit</a>
                                        <form method="post" action="admin.php" onsubmit="return confirm('Hapus keluhan ini? Tindakan ini tidak dapat dibatalkan.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo h(csrfToken()); ?>">
                                            <input type="hidden" name="action" value="delete_complaint">
                                            <input type="hidden" name="complaint_id" value="<?php echo (int) $complaintRow['id']; ?>">
                                            <button class="admin-button admin-button-danger admin-button-small" type="submit">Hapus</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <a class="admin-back" href="index.html">&larr; Kembali ke halaman utama</a>
    <?php endif; ?>
</main>
</body>
</html>
