<?php
declare(strict_types=1);
require_once __DIR__ . '/functions.php';

try {
    $pdo = db();
    $pdo->exec(
        "INSERT IGNORE INTO license_types (license_type_name, description) VALUES
         ('Business operation', 'License for operating a registered business.'),
         ('Construction', 'License for construction and building activity.'),
         ('Event', 'License for a public or private event.'),
         ('Occupancy', 'Certificate for approved occupancy of a building.')"
    );
    $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
} catch (PDOException $exception) {
    http_response_code(503);
    $dbError = $exception->getMessage();
    require __DIR__ . '/setup-error.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create_admin') {
            $name = trim((string) ($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                throw new RuntimeException('Enter your name, a valid email address, and a password of at least 10 characters.');
            }
            $lockName = 'civicpermit_initial_admin';
            $lockAcquired = false;
            try {
                $lockAcquired = (int) $pdo->query("SELECT GET_LOCK('$lockName', 10)")->fetchColumn() === 1;
                if (!$lockAcquired) {
                    throw new RuntimeException('Administrator setup is busy. Please try again.');
                }
                if ((int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
                    throw new RuntimeException('The initial administrator account has already been created.');
                }
                $pdo->beginTransaction();
                $statement = $pdo->prepare(
                    'INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, "admin")'
                );
                $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                $adminId = (int) $pdo->lastInsertId();
                audit($pdo, 'created', 'user', $adminId, ['role' => 'admin']);
                $pdo->commit();
            } finally {
                if ($lockAcquired) {
                    $released = (int) $pdo->query("SELECT RELEASE_LOCK('$lockName')")->fetchColumn();
                    if ($released !== 1) {
                        error_log('CivicPermit could not release the initial administrator setup lock.');
                    }
                }
            }
            $_SESSION['user_id'] = $adminId;
            session_regenerate_id(true);
            flash('Administrator account created. Welcome to CivicPermit.');
            redirect('index.php');
        }

        if ($action === 'register') {
            if ($userCount === 0) {
                throw new RuntimeException('Create the administrator account before registering applicants.');
            }
            $name = trim((string) ($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $business = trim((string) ($_POST['business_name'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                throw new RuntimeException('Enter your name, a valid email address, and a password of at least 10 characters.');
            }
            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'INSERT INTO applicants (applicant_name, email, phone, business_name) VALUES (?, ?, ?, ?)'
            );
            $statement->execute([$name, $email, $phone ?: null, $business ?: null]);
            $applicantId = (int) $pdo->lastInsertId();
            $statement = $pdo->prepare(
                'INSERT INTO users (applicant_id, full_name, email, password_hash, role) VALUES (?, ?, ?, ?, "applicant")'
            );
            $statement->execute([$applicantId, $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            audit($pdo, 'registered', 'applicant', $applicantId);
            $pdo->commit();
            flash('Your account has been created. Please sign in to continue.');
            redirect('index.php?page=login');
        }

        if ($action === 'login') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $statement = $pdo->prepare(
                'SELECT id, password_hash FROM users WHERE email = ? AND is_active = 1'
            );
            $statement->execute([$email]);
            $account = $statement->fetch();
            if (!$account || !password_verify((string) ($_POST['password'] ?? ''), $account['password_hash'])) {
                throw new RuntimeException('The email or password you entered is incorrect.');
            }
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $account['id'];
            audit($pdo, 'signed_in', 'user', (int) $account['id']);
            flash('Welcome back.');
            redirect('index.php');
        }

        if ($action === 'logout') {
            $user = current_user();
            if ($user) {
                audit($pdo, 'signed_out', 'user', (int) $user['id']);
            }
            $_SESSION = [];
            session_regenerate_id(true);
            flash('You have signed out.');
            redirect('index.php?page=login');
        }

        $user = require_login();
        if ($action === 'apply_permit') {
            if ($user['role'] !== 'applicant') {
                throw new RuntimeException('Only applicant accounts can submit a permit application.');
            }
            $type = trim((string) ($_POST['permit_type'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            if (!in_array($type, ['Business', 'Construction', 'Event', 'Other'], true) || strlen($description) < 10) {
                throw new RuntimeException('Choose a permit type and provide a description of at least 10 characters.');
            }
            $number = 'PL-' . date('y') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $statement = $pdo->prepare(
                'INSERT INTO permits (applicant_id, permit_number, permit_type, application_date, description)
                 VALUES (?, ?, ?, CURRENT_DATE(), ?)'
            );
            $statement->execute([(int) $user['applicant_id'], $number, $type, $description]);
            $permitId = (int) $pdo->lastInsertId();
            audit($pdo, 'submitted', 'permit', $permitId, ['permit_number' => $number]);
            flash('Application ' . $number . ' has been submitted.');
            redirect('index.php?page=permit&id=' . $permitId);
        }

        if ($action === 'update_status') {
            require_role(['admin']);
            $permitId = (int) ($_POST['permit_id'] ?? 0);
            $status = (string) ($_POST['decision'] ?? $_POST['status'] ?? '');
            if (!in_array($status, ['pending', 'under_review', 'approved', 'denied'], true)) {
                throw new RuntimeException('Choose a valid application status.');
            }
            $permit = permit_for_user($pdo, $permitId, $user);
            $expiration = trim((string) ($_POST['expiration_date'] ?? '')) ?: null;
            if ($expiration !== null && !DateTime::createFromFormat('Y-m-d', $expiration)) {
                throw new RuntimeException('Enter a valid expiration date.');
            }
            $statement = $pdo->prepare('UPDATE permits SET status = ?, expiration_date = ? WHERE id = ?');
            $statement->execute([$status, $expiration, $permitId]);
            audit($pdo, 'status_changed', 'permit', $permitId, ['from' => $permit['status'], 'to' => $status]);
            flash('Application status updated.');
            redirect('index.php?page=permit&id=' . $permitId);
        }

        if ($action === 'schedule_inspection') {
            require_role(['admin', 'inspector']);
            $permitId = (int) ($_POST['permit_id'] ?? 0);
            $permit = permit_for_user($pdo, $permitId, $user);
            $date = (string) ($_POST['inspection_date'] ?? '');
            $result = (string) ($_POST['result'] ?? 'scheduled');
            $comments = trim((string) ($_POST['comments'] ?? ''));
            if (!DateTime::createFromFormat('Y-m-d', $date) || !in_array($result, ['scheduled', 'pass', 'fail'], true)) {
                throw new RuntimeException('Enter a valid inspection date and result.');
            }
            $statement = $pdo->prepare(
                'INSERT INTO inspections (permit_id, inspection_date, inspector_user_id, inspector_name, result, comments)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([$permitId, $date, (int) $user['id'], $user['full_name'], $result, $comments ?: null]);
            audit($pdo, 'inspection_recorded', 'inspection', (int) $pdo->lastInsertId(), ['permit_number' => $permit['permit_number']]);
            flash('Inspection record saved.');
            redirect('index.php?page=permit&id=' . $permitId);
        }

        if ($action === 'issue_license') {
            require_role(['admin']);
            $permitId = (int) ($_POST['permit_id'] ?? 0);
            $permit = permit_for_user($pdo, $permitId, $user);
            $typeId = (int) ($_POST['license_type_id'] ?? 0);
            $expiration = trim((string) ($_POST['expiration_date'] ?? '')) ?: null;
            if ($permit['status'] !== 'approved') {
                throw new RuntimeException('A license can only be issued for an approved permit.');
            }
            if ($expiration !== null && !DateTime::createFromFormat('Y-m-d', $expiration)) {
                throw new RuntimeException('Enter a valid expiration date.');
            }
            $check = $pdo->prepare('SELECT id FROM license_types WHERE id = ? AND is_active = 1');
            $check->execute([$typeId]);
            if (!$check->fetch()) {
                throw new RuntimeException('Select an active license type.');
            }
            $statement = $pdo->prepare(
                'INSERT INTO licenses (permit_id, license_type_id, issue_date, expiration_date)
                 VALUES (?, ?, CURRENT_DATE(), ?)'
            );
            $statement->execute([$permitId, $typeId, $expiration]);
            audit($pdo, 'issued', 'license', (int) $pdo->lastInsertId(), ['permit_number' => $permit['permit_number']]);
            flash('License issued successfully.');
            redirect('index.php?page=permit&id=' . $permitId);
        }

        if ($action === 'add_license_type') {
            require_role(['admin']);
            $name = trim((string) ($_POST['license_type_name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            if ($name === '' || strlen($name) > 120) {
                throw new RuntimeException('Enter a license type name of no more than 120 characters.');
            }
            $statement = $pdo->prepare('INSERT INTO license_types (license_type_name, description) VALUES (?, ?)');
            $statement->execute([$name, $description ?: null]);
            audit($pdo, 'created', 'license_type', (int) $pdo->lastInsertId(), ['name' => $name]);
            flash('License type added.');
            redirect('index.php?page=license-types');
        }

        if ($action === 'add_inspector') {
            require_role(['admin']);
            $name = trim((string) ($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
                throw new RuntimeException('Enter the inspector’s name, a valid email address, and a password of at least 10 characters.');
            }
            $statement = $pdo->prepare(
                'INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, "inspector")'
            );
            $statement->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            audit($pdo, 'created', 'user', (int) $pdo->lastInsertId(), ['role' => 'inspector']);
            flash('Inspector account created.');
            redirect('index.php?page=staff');
        }

        if ($action === 'toggle_inspector') {
            require_role(['admin']);
            $staffId = (int) ($_POST['user_id'] ?? 0);
            if ($staffId === (int) $user['id']) {
                throw new RuntimeException('You cannot deactivate your own account.');
            }
            $statement = $pdo->prepare('SELECT id, role, is_active FROM users WHERE id = ?');
            $statement->execute([$staffId]);
            $staff = $statement->fetch();
            if (!$staff || $staff['role'] !== 'inspector') {
                throw new RuntimeException('Only inspector accounts can be changed here.');
            }
            $active = (int) !$staff['is_active'];
            $statement = $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?');
            $statement->execute([$active, $staffId]);
            audit($pdo, $active ? 'activated' : 'deactivated', 'user', $staffId, ['role' => 'inspector']);
            flash($active ? 'Inspector account activated.' : 'Inspector account deactivated.');
            redirect('index.php?page=staff');
        }

        throw new RuntimeException('That action is not available.');
    } catch (RuntimeException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($exception->getMessage(), 'error');
        $returnPage = (string) ($_GET['page'] ?? ($action === 'create_admin'
            ? ($userCount === 0 ? 'setup' : 'login')
            : ($action === 'login' ? 'login' : ($action === 'register' ? 'register' : ($userCount === 0 ? 'setup' : 'dashboard')))));
        redirect('index.php?page=' . rawurlencode($returnPage));
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('CivicPermit database operation failed: ' . $exception->getMessage());
        flash($exception->getCode() === '23000'
            ? 'That email address or license type is already in use.'
            : 'The request could not be saved. Please try again or contact your system administrator.', 'error');
        $returnPage = (string) ($_GET['page'] ?? ($action === 'create_admin'
            ? ($userCount === 0 ? 'setup' : 'login')
            : ($action === 'login' ? 'login' : ($action === 'register' ? 'register' : ($userCount === 0 ? 'setup' : 'dashboard')))));
        redirect('index.php?page=' . rawurlencode($returnPage));
    }
}

$page = (string) ($_GET['page'] ?? (current_user() ? 'dashboard' : ($userCount === 0 ? 'setup' : 'login')));
$pageTitle = 'Overview';
ob_start();

switch ($page) {
    case 'setup':
        $pageTitle = 'Create administrator';
        if ($userCount > 0) {
            redirect('index.php?page=login');
        }
        ?>
        <section class="auth-page"><div class="auth-card">
            <span class="eyebrow">FIRST-TIME SETUP</span><h1>Create your administrator account</h1>
            <p class="muted">This one-time setup secures your portal. Use a strong password with at least 10 characters.</p>
            <form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="create_admin">
                <label>Full name<input name="full_name" required autocomplete="name" maxlength="150"></label>
                <label>Email address<input name="email" type="email" required autocomplete="email" maxlength="190"></label>
                <label>Password<span class="password-field"><input name="password" type="password" required minlength="10" autocomplete="new-password"><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false">Show</button></span></label>
                <button class="button button-primary button-wide">Create administrator <span>→</span></button>
            </form>
        </div></section>
        <?php
        break;

    case 'login':
        $pageTitle = 'Sign in';
        ?>
        <section class="auth-page"><div class="auth-card">
            <span class="eyebrow">WELCOME BACK</span><h1>Sign in to your account</h1>
            <p class="muted">Access your applications, permits, and licensing workspace.</p>
            <form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="login">
                <label>Email address<input name="email" type="email" required autocomplete="email"></label>
                <label>Password<span class="password-field"><input name="password" type="password" required autocomplete="current-password"><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false">Show</button></span></label>
                <button class="button button-primary button-wide">Sign in <span>→</span></button>
            </form>
            <p class="auth-switch">New to CivicPermit? <a href="index.php?page=register">Create an applicant account</a></p>
        </div></section>
        <?php
        break;

    case 'register':
        $pageTitle = 'Create account';
        if ($userCount === 0) {
            redirect('index.php?page=setup');
        }
        ?>
        <section class="auth-page"><div class="auth-card">
            <span class="eyebrow">APPLICANT PORTAL</span><h1>Create your account</h1>
            <p class="muted">Apply for permits and follow every update from your dashboard.</p>
            <form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="register">
                <label>Full name<input name="full_name" required autocomplete="name" maxlength="150"></label>
                <label>Email address<input name="email" type="email" required autocomplete="email" maxlength="190"></label>
                <label>Phone number <span class="optional">Optional</span><input name="phone" autocomplete="tel" maxlength="40"></label>
                <label>Business name <span class="optional">Optional</span><input name="business_name" maxlength="180"></label>
                <label>Password<span class="password-field"><input name="password" type="password" required minlength="10" autocomplete="new-password"><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false">Show</button></span></label>
                <button class="button button-primary button-wide">Create account <span>→</span></button>
            </form>
            <p class="auth-switch">Already registered? <a href="index.php?page=login">Sign in</a></p>
        </div></section>
        <?php
        break;

    case 'dashboard':
        $user = require_login();
        $pageTitle = 'Overview';
        if ($user['role'] === 'applicant') {
            $statement = $pdo->prepare('SELECT COUNT(*) FROM permits WHERE applicant_id = ?');
            $statement->execute([(int) $user['applicant_id']]);
            $total = (int) $statement->fetchColumn();
            $statement = $pdo->prepare('SELECT COUNT(*) FROM permits WHERE applicant_id = ? AND status IN ("pending", "under_review")');
            $statement->execute([(int) $user['applicant_id']]);
            $inReview = (int) $statement->fetchColumn();
            $statement = $pdo->prepare('SELECT COUNT(*) FROM licenses l JOIN permits p ON p.id = l.permit_id WHERE p.applicant_id = ? AND l.status = "active"');
            $statement->execute([(int) $user['applicant_id']]);
            $activeLicenses = (int) $statement->fetchColumn();
            $statement = $pdo->prepare('SELECT id, permit_number, permit_type, application_date, status FROM permits WHERE applicant_id = ? ORDER BY created_at DESC LIMIT 6');
            $statement->execute([(int) $user['applicant_id']]);
        } else {
            $total = (int) $pdo->query('SELECT COUNT(*) FROM permits')->fetchColumn();
            $inReview = (int) $pdo->query('SELECT COUNT(*) FROM permits WHERE status IN ("pending", "under_review")')->fetchColumn();
            $activeLicenses = (int) $pdo->query('SELECT COUNT(*) FROM licenses WHERE status = "active"')->fetchColumn();
            $statement = $pdo->query(
                'SELECT p.id, p.permit_number, p.permit_type, p.application_date, p.status, p.expiration_date, a.applicant_name
                 FROM permits p JOIN applicants a ON a.id = p.applicant_id ORDER BY p.created_at DESC LIMIT 6'
            );
        }
        $recentPermits = $statement->fetchAll();
        $applicantCount = $user['role'] === 'applicant' ? null : (int) $pdo->query('SELECT COUNT(*) FROM applicants')->fetchColumn();
        ?>
        <section class="page-heading"><div><span class="eyebrow">YOUR WORKSPACE</span><h1>Good <?= e((int) date('G') < 12 ? 'morning' : ((int) date('G') < 17 ? 'afternoon' : 'evening')) ?>, <?= e(explode(' ', $user['full_name'])[0]) ?>.</h1><p>Here’s what’s happening with your permits today.</p></div><?php if ($user['role'] === 'applicant'): ?><a class="button button-primary" href="index.php?page=apply">New application <span>＋</span></a><?php endif; ?></section>
        <section class="stats-grid">
            <article class="stat-card"><span class="stat-icon blue">▤</span><span class="stat-label"><?= $user['role'] === 'applicant' ? 'My applications' : 'Total applications' ?></span><strong><?= $total ?></strong><small>All submitted permits</small></article>
            <article class="stat-card"><span class="stat-icon amber">◷</span><span class="stat-label">In review</span><strong><?= $inReview ?></strong><small>Awaiting a decision</small></article>
            <article class="stat-card"><span class="stat-icon green">▣</span><span class="stat-label">Active licenses</span><strong><?= $activeLicenses ?></strong><small>Currently valid</small></article>
            <?php if ($applicantCount !== null): ?><article class="stat-card"><span class="stat-icon violet">♙</span><span class="stat-label">Applicants</span><strong><?= $applicantCount ?></strong><small>Registered in the portal</small></article><?php endif; ?>
        </section>
        <section class="panel">
            <div class="panel-heading"><div><h2><?= $user['role'] === 'applicant' ? 'Recent applications' : 'Latest applications' ?></h2><p>Stay up to date with the latest activity.</p></div><a class="text-link" href="index.php?page=permits">View all <span>→</span></a></div>
            <?php if (!$recentPermits): ?><div class="empty-state"><div class="empty-icon">▤</div><strong>No applications yet</strong><p>When a permit application is submitted, it will appear here.</p><?php if ($user['role'] === 'applicant'): ?><a class="button button-primary" href="index.php?page=apply">Start an application</a><?php endif; ?></div>
            <?php else: ?><div class="table-wrap"><table><thead><tr><th>Application</th><?php if ($user['role'] !== 'applicant'): ?><th>Applicant</th><?php endif; ?><th>Type</th><th>Submitted</th><th>Status</th><?php if ($user['role'] === 'admin'): ?><th>Actions</th><?php else: ?><th></th><?php endif; ?></tr></thead><tbody>
                <?php foreach ($recentPermits as $permit): ?><tr><td><a class="table-primary" href="index.php?page=permit&id=<?= (int) $permit['id'] ?>"><?= e($permit['permit_number']) ?></a></td><?php if ($user['role'] !== 'applicant'): ?><td><?= e($permit['applicant_name']) ?></td><?php endif; ?><td><?= e($permit['permit_type']) ?></td><td><?= e(date('M j, Y', strtotime($permit['application_date']))) ?></td><td><span class="status status-<?= e($permit['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $permit['status']))) ?></span></td><td><?php if ($user['role'] === 'admin' && in_array($permit['status'], ['pending', 'under_review'], true)): ?><div class="table-actions"><?php foreach (['approved' => 'Approve', 'denied' => 'Deny'] as $decision => $label): ?><form method="post" class="quick-decision"><?= csrf_field() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="permit_id" value="<?= (int) $permit['id'] ?>"><input type="hidden" name="expiration_date" value="<?= e($permit['expiration_date']) ?>"><button class="text-button <?= $decision === 'denied' ? 'text-button-danger' : '' ?>" type="submit" name="decision" value="<?= e($decision) ?>"><?= e($label) ?></button></form><?php endforeach; ?><a class="row-arrow" aria-label="View application details" href="index.php?page=permit&id=<?= (int) $permit['id'] ?>">→</a></div><?php else: ?><a class="row-arrow" aria-label="View application details" href="index.php?page=permit&id=<?= (int) $permit['id'] ?>">→</a><?php endif; ?></td></tr><?php endforeach; ?>
            </tbody></table></div><?php endif; ?>
        </section>
        <?php
        break;

    case 'apply':
        $user = require_role(['applicant']);
        $pageTitle = 'New application';
        ?>
        <section class="page-heading"><div><span class="eyebrow">PERMIT APPLICATION</span><h1>Start a new application</h1><p>Provide a few details to get your application underway.</p></div><a class="button button-secondary" href="index.php?page=permits">Cancel</a></section>
        <section class="panel form-panel"><form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="apply_permit">
            <label>Permit type<select name="permit_type" required><option value="">Select a permit type</option><option>Business</option><option>Construction</option><option>Event</option><option>Other</option></select></label>
            <label>Application description<textarea name="description" rows="6" required minlength="10" placeholder="Describe the activity, location, and any relevant details..."></textarea><small>At least 10 characters. Include enough detail to help staff review your request.</small></label>
            <div class="form-actions"><a class="text-link" href="index.php?page=permits">Back to permits</a><button class="button button-primary">Submit application <span>→</span></button></div>
        </form></section>
        <?php
        break;

    case 'permits':
        $user = require_login();
        $pageTitle = 'Permits';
        $statusFilter = (string) ($_GET['status'] ?? '');
        $allowedStatuses = ['pending', 'under_review', 'approved', 'denied'];
        $sql = 'SELECT p.id, p.permit_number, p.permit_type, p.application_date, p.status, p.expiration_date, a.applicant_name
                FROM permits p JOIN applicants a ON a.id = p.applicant_id';
        $params = [];
        $conditions = [];
        if ($user['role'] === 'applicant') {
            $conditions[] = 'p.applicant_id = ?';
            $params[] = (int) $user['applicant_id'];
        }
        if (in_array($statusFilter, $allowedStatuses, true)) {
            $conditions[] = 'p.status = ?';
            $params[] = $statusFilter;
        }
        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY p.created_at DESC';
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        $permits = $statement->fetchAll();
        ?>
        <section class="page-heading"><div><span class="eyebrow">PERMITTING</span><h1>Permits</h1><p>Review and track submitted permit applications.</p></div><?php if ($user['role'] === 'applicant'): ?><a class="button button-primary" href="index.php?page=apply">New application <span>＋</span></a><?php endif; ?></section>
        <section class="panel"><div class="panel-heading filter-heading"><div><h2>Applications <span class="count-pill"><?= count($permits) ?></span></h2><p>Applications are organized by their latest status.</p></div><div class="filter-links"><a class="<?= $statusFilter === '' ? 'selected' : '' ?>" href="index.php?page=permits">All</a><?php foreach ($allowedStatuses as $status): ?><a class="<?= $statusFilter === $status ? 'selected' : '' ?>" href="index.php?page=permits&amp;status=<?= e($status) ?>"><?= e(ucwords(str_replace('_', ' ', $status))) ?></a><?php endforeach; ?></div></div>
            <?php if (!$permits): ?><div class="empty-state"><div class="empty-icon">▤</div><strong>No permits found</strong><p>Try a different status filter or submit a new application.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Application</th><?php if ($user['role'] !== 'applicant'): ?><th>Applicant</th><?php endif; ?><th>Type</th><th>Submitted</th><th>Expires</th><th>Status</th><?php if ($user['role'] === 'admin'): ?><th>Actions</th><?php else: ?><th></th><?php endif; ?></tr></thead><tbody><?php foreach ($permits as $permit): ?><tr><td><a class="table-primary" href="index.php?page=permit&amp;id=<?= (int) $permit['id'] ?>"><?= e($permit['permit_number']) ?></a></td><?php if ($user['role'] !== 'applicant'): ?><td><?= e($permit['applicant_name']) ?></td><?php endif; ?><td><?= e($permit['permit_type']) ?></td><td><?= e(date('M j, Y', strtotime($permit['application_date']))) ?></td><td><?= e($permit['expiration_date'] ? date('M j, Y', strtotime($permit['expiration_date'])) : '—') ?></td><td><span class="status status-<?= e($permit['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $permit['status']))) ?></span></td><td><?php if ($user['role'] === 'admin' && in_array($permit['status'], ['pending', 'under_review'], true)): ?><div class="table-actions"><?php foreach (['approved' => 'Approve', 'denied' => 'Deny'] as $decision => $label): ?><form method="post" class="quick-decision"><?= csrf_field() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="permit_id" value="<?= (int) $permit['id'] ?>"><input type="hidden" name="expiration_date" value="<?= e($permit['expiration_date']) ?>"><button class="text-button <?= $decision === 'denied' ? 'text-button-danger' : '' ?>" type="submit" name="decision" value="<?= e($decision) ?>"><?= e($label) ?></button></form><?php endforeach; ?><a class="row-arrow" aria-label="View application details" href="index.php?page=permit&amp;id=<?= (int) $permit['id'] ?>">→</a></div><?php else: ?><a class="row-arrow" aria-label="View application details" href="index.php?page=permit&amp;id=<?= (int) $permit['id'] ?>">→</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        </section>
        <?php
        break;

    case 'permit':
        $user = require_login();
        $permit = permit_for_user($pdo, (int) ($_GET['id'] ?? 0), $user);
        $pageTitle = 'Application ' . $permit['permit_number'];
        $statement = $pdo->prepare(
            'SELECT i.*, u.full_name AS account_name FROM inspections i
             LEFT JOIN users u ON u.id = i.inspector_user_id WHERE i.permit_id = ? ORDER BY i.inspection_date DESC'
        );
        $statement->execute([(int) $permit['id']]);
        $inspections = $statement->fetchAll();
        $statement = $pdo->prepare(
            'SELECT l.*, t.license_type_name FROM licenses l
             JOIN license_types t ON t.id = l.license_type_id WHERE l.permit_id = ? ORDER BY l.created_at DESC'
        );
        $statement->execute([(int) $permit['id']]);
        $licenses = $statement->fetchAll();
        $licenseTypes = $user['role'] === 'admin' ? $pdo->query('SELECT id, license_type_name FROM license_types WHERE is_active = 1 ORDER BY license_type_name')->fetchAll() : [];
        ?>
        <section class="page-heading"><div><a class="back-link" href="index.php?page=permits">← All permits</a><span class="eyebrow">APPLICATION DETAILS</span><h1><?= e($permit['permit_number']) ?></h1><p><?= e($permit['permit_type']) ?> permit · submitted <?= e(date('F j, Y', strtotime($permit['application_date']))) ?></p></div><span class="status status-large status-<?= e($permit['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $permit['status']))) ?></span></section>
        <div class="detail-grid"><div class="detail-main">
            <section class="panel"><div class="panel-heading"><div><h2>Application details</h2><p>Applicant and request information.</p></div></div><dl class="detail-list"><div><dt>Applicant</dt><dd><?= e($permit['applicant_name']) ?></dd></div><div><dt>Email address</dt><dd><a href="mailto:<?= e($permit['applicant_email']) ?>"><?= e($permit['applicant_email']) ?></a></dd></div><div><dt>Business</dt><dd><?= e($permit['business_name'] ?: '—') ?></dd></div><div><dt>Permit type</dt><dd><?= e($permit['permit_type']) ?></dd></div><div class="description-row"><dt>Description</dt><dd><?= nl2br(e($permit['description'])) ?></dd></div></dl></section>
            <section class="panel"><div class="panel-heading"><div><h2>Inspections</h2><p>Inspection visits and recorded outcomes.</p></div></div><?php if (!$inspections): ?><div class="inline-empty">No inspections have been recorded for this application.</div><?php else: ?><div class="timeline"><?php foreach ($inspections as $inspection): ?><article class="timeline-item"><span class="timeline-dot dot-<?= e($inspection['result']) ?>"></span><div><div class="timeline-top"><strong><?= e(ucfirst($inspection['result'])) ?> inspection</strong><span><?= e(date('M j, Y', strtotime($inspection['inspection_date']))) ?></span></div><p>Inspector: <?= e($inspection['inspector_name']) ?></p><?php if ($inspection['comments']): ?><p><?= nl2br(e($inspection['comments'])) ?></p><?php endif; ?></div></article><?php endforeach; ?></div><?php endif; ?>
                <?php if (in_array($user['role'], ['admin', 'inspector'], true)): ?><form method="post" class="compact-form"><?= csrf_field() ?><input type="hidden" name="action" value="schedule_inspection"><input type="hidden" name="permit_id" value="<?= (int) $permit['id'] ?>"><h3>Record an inspection</h3><div class="form-row"><label>Date<input type="date" name="inspection_date" required value="<?= e(date('Y-m-d')) ?>"></label><label>Result<select name="result"><option value="scheduled">Scheduled</option><option value="pass">Pass</option><option value="fail">Fail</option></select></label></div><label>Comments<textarea name="comments" rows="2" placeholder="Optional notes"></textarea></label><button class="button button-secondary">Save inspection</button></form><?php endif; ?>
            </section>
            <section class="panel"><div class="panel-heading"><div><h2>Licenses</h2><p>Licenses issued against this permit.</p></div></div><?php if (!$licenses): ?><div class="inline-empty">No licenses have been issued yet.</div><?php else: ?><div class="table-wrap"><table><thead><tr><th>License type</th><th>Issued</th><th>Expires</th><th>Status</th></tr></thead><tbody><?php foreach ($licenses as $license): ?><tr><td class="table-primary"><?= e($license['license_type_name']) ?></td><td><?= e(date('M j, Y', strtotime($license['issue_date']))) ?></td><td><?= e($license['expiration_date'] ? date('M j, Y', strtotime($license['expiration_date'])) : 'No expiry') ?></td><td><span class="status status-<?= e($license['status']) ?>"><?= e(ucfirst($license['status'])) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
                <?php if ($user['role'] === 'admin' && $permit['status'] === 'approved' && $licenseTypes): ?><form method="post" class="compact-form"><?= csrf_field() ?><input type="hidden" name="action" value="issue_license"><input type="hidden" name="permit_id" value="<?= (int) $permit['id'] ?>"><h3>Issue a license</h3><div class="form-row"><label>License type<select name="license_type_id" required><?php foreach ($licenseTypes as $type): ?><option value="<?= (int) $type['id'] ?>"><?= e($type['license_type_name']) ?></option><?php endforeach; ?></select></label><label>Expiration date <span class="optional">Optional</span><input type="date" name="expiration_date"></label></div><button class="button button-primary">Issue license <span>→</span></button></form><?php endif; ?>
            </section>
        </div><aside class="detail-aside">
            <?php if ($user['role'] === 'admin'): ?><section class="panel side-panel"><h2>Review application</h2><p>Approve, deny, or update the status and validity date.</p><form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="permit_id" value="<?= (int) $permit['id'] ?>"><label>Status<select name="status"><?php foreach (['pending', 'under_review', 'approved', 'denied'] as $status): ?><option value="<?= e($status) ?>" <?= $permit['status'] === $status ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $status))) ?></option><?php endforeach; ?></select></label><label>Permit expiration <span class="optional">Optional</span><input type="date" name="expiration_date" value="<?= e($permit['expiration_date']) ?>"></label><button class="button button-primary button-wide">Save decision</button><div class="decision-actions"><button class="button button-secondary" type="submit" name="decision" value="under_review">Mark under review</button><button class="button button-success" type="submit" name="decision" value="approved">Approve application</button><button class="button button-danger" type="submit" name="decision" value="denied">Deny application</button></div></form></section><?php endif; ?>
            <section class="panel side-panel"><h2>Application summary</h2><div class="summary-row"><span>Reference</span><strong><?= e($permit['permit_number']) ?></strong></div><div class="summary-row"><span>Submitted</span><strong><?= e(date('M j, Y', strtotime($permit['application_date']))) ?></strong></div><div class="summary-row"><span>Last updated</span><strong><?= e(date('M j, Y', strtotime($permit['updated_at']))) ?></strong></div><div class="summary-row"><span>Expires</span><strong><?= e($permit['expiration_date'] ? date('M j, Y', strtotime($permit['expiration_date'])) : '—') ?></strong></div></section>
        </aside></div>
        <?php
        break;

    case 'licenses':
        $user = require_role(['admin', 'inspector']);
        $pageTitle = 'Licenses';
        $licenses = $pdo->query(
            'SELECT l.id, l.issue_date, l.expiration_date, l.status, t.license_type_name,
                    p.id AS permit_id, p.permit_number, a.applicant_name
             FROM licenses l JOIN license_types t ON t.id = l.license_type_id
             JOIN permits p ON p.id = l.permit_id JOIN applicants a ON a.id = p.applicant_id
             ORDER BY l.created_at DESC'
        )->fetchAll();
        ?>
        <section class="page-heading"><div><span class="eyebrow">LICENSING</span><h1>Issued licenses</h1><p>View all licenses issued against approved permits.</p></div></section>
        <section class="panel"><div class="panel-heading"><div><h2>Licenses <span class="count-pill"><?= count($licenses) ?></span></h2><p>Active, expired, and revoked licenses.</p></div></div><?php if (!$licenses): ?><div class="empty-state"><div class="empty-icon">▣</div><strong>No licenses issued</strong><p>Licenses will appear here when an approved permit is issued one.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>License type</th><th>Applicant</th><th>Permit</th><th>Issued</th><th>Expires</th><th>Status</th></tr></thead><tbody><?php foreach ($licenses as $license): ?><tr><td class="table-primary"><?= e($license['license_type_name']) ?></td><td><?= e($license['applicant_name']) ?></td><td><a class="table-primary" href="index.php?page=permit&amp;id=<?= (int) $license['permit_id'] ?>"><?= e($license['permit_number']) ?></a></td><td><?= e(date('M j, Y', strtotime($license['issue_date']))) ?></td><td><?= e($license['expiration_date'] ? date('M j, Y', strtotime($license['expiration_date'])) : 'No expiry') ?></td><td><span class="status status-<?= e($license['status']) ?>"><?= e(ucfirst($license['status'])) ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
        <?php
        break;

    case 'inspections':
        $user = require_role(['admin', 'inspector']);
        $pageTitle = 'Inspections';
        $inspections = $pdo->query(
            'SELECT i.id, i.inspection_date, i.inspector_name, i.result, i.comments,
                    p.id AS permit_id, p.permit_number, a.applicant_name
             FROM inspections i JOIN permits p ON p.id = i.permit_id
             JOIN applicants a ON a.id = p.applicant_id ORDER BY i.inspection_date DESC, i.id DESC'
        )->fetchAll();
        ?>
        <section class="page-heading"><div><span class="eyebrow">FIELD OPERATIONS</span><h1>Inspections</h1><p>Review inspection schedules and outcomes.</p></div></section>
        <section class="panel"><div class="panel-heading"><div><h2>Inspection records <span class="count-pill"><?= count($inspections) ?></span></h2><p>Records are added from the related permit application.</p></div></div><?php if (!$inspections): ?><div class="empty-state"><div class="empty-icon">◷</div><strong>No inspections scheduled</strong><p>Open a permit application to schedule or record an inspection.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Date</th><th>Permit</th><th>Applicant</th><th>Inspector</th><th>Result</th><th>Comments</th></tr></thead><tbody><?php foreach ($inspections as $inspection): ?><tr><td><?= e(date('M j, Y', strtotime($inspection['inspection_date']))) ?></td><td><a class="table-primary" href="index.php?page=permit&amp;id=<?= (int) $inspection['permit_id'] ?>"><?= e($inspection['permit_number']) ?></a></td><td><?= e($inspection['applicant_name']) ?></td><td><?= e($inspection['inspector_name']) ?></td><td><span class="status status-<?= e($inspection['result']) ?>"><?= e(ucfirst($inspection['result'])) ?></span></td><td><?= e($inspection['comments'] ?: '—') ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
        <?php
        break;

    case 'license-types':
        $user = require_role(['admin']);
        $pageTitle = 'License types';
        $types = $pdo->query('SELECT id, license_type_name, description, is_active FROM license_types ORDER BY license_type_name')->fetchAll();
        ?>
        <section class="page-heading"><div><span class="eyebrow">PORTAL SETTINGS</span><h1>License types</h1><p>Manage the license categories available when issuing a license.</p></div></section>
        <div class="detail-grid"><section class="panel"><div class="panel-heading"><div><h2>Available types</h2><p><?= count($types) ?> license categories</p></div></div><div class="type-list"><?php foreach ($types as $type): ?><article><span class="type-icon">▣</span><div><strong><?= e($type['license_type_name']) ?></strong><p><?= e($type['description'] ?: 'No description provided.') ?></p></div><span class="status <?= $type['is_active'] ? 'status-active' : 'status-denied' ?>"><?= $type['is_active'] ? 'Active' : 'Inactive' ?></span></article><?php endforeach; ?></div></section>
            <section class="panel side-panel"><h2>Add a license type</h2><p>New types become available to administrators when issuing licenses.</p><form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="add_license_type"><label>Type name<input name="license_type_name" required maxlength="120" placeholder="e.g. Food service"></label><label>Description <span class="optional">Optional</span><textarea name="description" rows="4" maxlength="500" placeholder="What this license covers"></textarea></label><button class="button button-primary button-wide">Add type <span>→</span></button></form></section>
        </div>
        <?php
        break;

    case 'staff':
        $user = require_role(['admin']);
        $pageTitle = 'Staff accounts';
        $staffMembers = $pdo->query(
            'SELECT id, full_name, email, role, is_active, created_at
             FROM users WHERE role IN ("admin", "inspector") ORDER BY role, full_name'
        )->fetchAll();
        ?>
        <section class="page-heading"><div><span class="eyebrow">PORTAL ACCESS</span><h1>Staff accounts</h1><p>Create inspector accounts and manage their access to the portal.</p></div></section>
        <div class="detail-grid"><section class="panel"><div class="panel-heading"><div><h2>Government staff</h2><p><?= count($staffMembers) ?> staff accounts</p></div></div><div class="table-wrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Access</th><th>Joined</th><th></th></tr></thead><tbody><?php foreach ($staffMembers as $staff): ?><tr><td class="table-primary"><?= e($staff['full_name']) ?><?= (int) $staff['id'] === (int) $user['id'] ? ' <span class="optional">(you)</span>' : '' ?></td><td><?= e($staff['email']) ?></td><td><?= e(ucfirst($staff['role'])) ?></td><td><span class="status <?= $staff['is_active'] ? 'status-active' : 'status-denied' ?>"><?= $staff['is_active'] ? 'Active' : 'Inactive' ?></span></td><td><?= e(date('M j, Y', strtotime($staff['created_at']))) ?></td><td><?php if ($staff['role'] === 'inspector'): ?><form method="post" class="inline-action"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_inspector"><input type="hidden" name="user_id" value="<?= (int) $staff['id'] ?>"><button class="text-button" type="submit"><?= $staff['is_active'] ? 'Deactivate' : 'Activate' ?></button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
            <section class="panel side-panel"><h2>Add an inspector</h2><p>Inspectors can review permits, record inspection outcomes, and view reports.</p><form method="post" class="form-stack"><?= csrf_field() ?><input type="hidden" name="action" value="add_inspector"><label>Full name<input name="full_name" required maxlength="150" autocomplete="name"></label><label>Email address<input name="email" type="email" required maxlength="190" autocomplete="email"></label><label>Temporary password<span class="password-field"><input name="password" type="password" required minlength="10" autocomplete="new-password"><button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false">Show</button></span><small class="field-help">At least 10 characters. Share this securely with the inspector.</small></label><button class="button button-primary button-wide">Create inspector account <span>→</span></button></form></section>
        </div>
        <?php
        break;

    case 'reports':
        $user = require_role(['admin', 'inspector']);
        $pageTitle = 'Reports';
        $reportRows = $pdo->query(
            'SELECT p.permit_number, p.permit_type, p.application_date, p.status, p.expiration_date,
                    a.applicant_name, a.business_name,
                    (SELECT COUNT(*) FROM licenses l WHERE l.permit_id = p.id) AS license_count,
                    (SELECT COUNT(*) FROM inspections i WHERE i.permit_id = p.id) AS inspection_count
             FROM permits p JOIN applicants a ON a.id = p.applicant_id ORDER BY p.created_at DESC'
        )->fetchAll();
        $statusCounts = $pdo->query('SELECT status, COUNT(*) AS total FROM permits GROUP BY status')->fetchAll();
        $summary = array_fill_keys(['pending', 'under_review', 'approved', 'denied'], 0);
        foreach ($statusCounts as $row) {
            $summary[$row['status']] = (int) $row['total'];
        }
        ?>
        <section class="page-heading"><div><span class="eyebrow">ANALYTICS</span><h1>Reports</h1><p>A high-level view of applications, decisions, and issued records.</p></div><button class="button button-secondary" onclick="window.print()">Print report <span>↗</span></button></section>
        <section class="stats-grid report-stats"><?php foreach (['pending' => 'Pending', 'under_review' => 'Under review', 'approved' => 'Approved', 'denied' => 'Denied'] as $key => $label): ?><article class="stat-card"><span class="stat-label"><?= e($label) ?></span><strong><?= $summary[$key] ?></strong><small>Permit applications</small></article><?php endforeach; ?></section>
        <section class="panel"><div class="panel-heading"><div><h2>Permit register</h2><p>Application records with inspection and license totals.</p></div></div><?php if (!$reportRows): ?><div class="empty-state"><strong>No application data</strong><p>Submitted permits will appear in this report.</p></div><?php else: ?><div class="table-wrap"><table><thead><tr><th>Reference</th><th>Applicant / business</th><th>Type</th><th>Submitted</th><th>Status</th><th>Inspections</th><th>Licenses</th></tr></thead><tbody><?php foreach ($reportRows as $row): ?><tr><td class="table-primary"><?= e($row['permit_number']) ?></td><td><?= e($row['applicant_name']) ?><small class="cell-sub"><?= e($row['business_name'] ?: '') ?></small></td><td><?= e($row['permit_type']) ?></td><td><?= e(date('M j, Y', strtotime($row['application_date']))) ?></td><td><span class="status status-<?= e($row['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $row['status']))) ?></span></td><td><?= (int) $row['inspection_count'] ?></td><td><?= (int) $row['license_count'] ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
        <?php
        break;

    default:
        http_response_code(404);
        $pageTitle = 'Page not found';
        ?><section class="empty-state"><div class="empty-icon">?</div><h1>Page not found</h1><p>The page you requested doesn't exist.</p><a class="button button-primary" href="index.php">Go to overview</a></section><?php
}

$content = ob_get_clean();
require __DIR__ . '/includes/header.php';
echo $content;
require __DIR__ . '/includes/footer.php';
