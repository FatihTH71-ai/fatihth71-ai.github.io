<?php

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

$config = require __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'functions.php';

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = [$config['FRONTEND_ORIGIN']];
if ($config['NODE_ENV'] === 'development') $allowedOrigins[] = 'http://localhost:3001';
if (!$origin || in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . ($origin ?: '*'));
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Methods: GET, HEAD, POST, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') json_response([], 204);
if ($_SERVER['HTTP_ORIGIN'] ?? '') {
    $origin = $_SERVER['HTTP_ORIGIN'];
    $isMutation = !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    if ($isMutation && !in_array($origin, $allowedOrigins, true)) {
        json_response(['error' => ['code' => 'ORIGIN_NOT_ALLOWED', 'message' => 'This origin is not allowed to modify data.']], 403);
    }
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$prefix = '/api/v1';
if (!str_starts_with($path, $prefix)) json_response(['error' => ['code' => 'NOT_FOUND', 'message' => 'The requested API route was not found.']], 404);
$route = substr($path, strlen($prefix));
$route = $route === '' ? '/' : rtrim($route, '/');

try {
    $pdo = db();

    if ($route === '/health' && $method === 'GET') {
        $pdo->query('SELECT 1');
        json_response(['status' => 'ok']);
    }

    // Authentication
    if ($route === '/auth/register' && $method === 'POST') {
        $input = json_body();
        require_fields($input, ['role', 'name', 'email', 'password']);
        $role = $input['role'];
        if (!in_array($role, ['student', 'company'], true)) api_error(400, 'VALIDATION_ERROR', 'Invalid role.');
        if ($role === 'student') require_fields($input, ['university', 'major', 'phone']);
        if ($role === 'company') require_fields($input, ['companyName', 'industry']);
        $email = strtolower(trim((string) $input['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) api_error(400, 'VALIDATION_ERROR', 'Enter a valid email address.');
        $password = (string) $input['password'];
        if (strlen($password) < 8 || strlen($password) > 72) api_error(400, 'VALIDATION_ERROR', 'Password must be 8-72 characters.');
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $id = uuid_v4();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO users (id, name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?, 'pending')")
                ->execute([$id, trim_text($input['name']), $email, $hash, $role]);
            if ($role === 'student') {
                $pdo->prepare("INSERT INTO student_profiles (user_id, university, major, nim, phone) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$id, trim_text($input['university']), trim_text($input['major']), $input['nim'] ?? null, trim_text($input['phone'])]);
            } else {
                $website = trim_text($input['website'] ?? '');
                $pdo->prepare("INSERT INTO company_profiles (user_id, company_name, industry, website) VALUES (?, ?, ?, ?)")
                    ->execute([$id, trim_text($input['companyName']), trim_text($input['industry']), $website ?: null]);
            }
            $token = random_token();
            $pdo->prepare("INSERT INTO action_tokens (id, user_id, purpose, token_hash, expires_at) VALUES (?, ?, 'verify_email', ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))")
                ->execute([uuid_v4(), $id, hash_token($token)]);
            $pdo->commit();
        } catch (mysqli_sql_exception $e) {
            $pdo->rollBack();
            if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'uq_users_email')) {
                api_error(409, 'EMAIL_IN_USE', 'An account with this email already exists.');
            }
            if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'uq_student_profiles_nim')) {
                api_error(409, 'NIM_IN_USE', 'A student account with this NIM already exists.');
            }
            throw $e;
        }
        send_action_email($email, 'Verify your InternSpace account', $config['APP_URL'] . '/verify-email?token=' . urlencode($token));
        json_response(['message' => 'Registration received. Verify your email before signing in.'], 201);
    }

    if ($route === '/auth/resend-verification' && $method === 'POST') {
        $input = json_body();
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND status = ? LIMIT 1');
        $stmt->execute([$email, 'pending']);
        if ($account = $stmt->fetch()) {
            $pdo->prepare("DELETE FROM action_tokens WHERE user_id = ? AND purpose = 'verify_email'")
                ->execute([$account['id']]);
            $token = random_token();
            $pdo->prepare("INSERT INTO action_tokens (id, user_id, purpose, token_hash, expires_at) VALUES (?, ?, 'verify_email', ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))")
                ->execute([uuid_v4(), $account['id'], hash_token($token)]);
            send_action_email($email, 'Verify your InternSpace account', $config['APP_URL'] . '/verify-email?token=' . urlencode($token));
        }
        json_response(['message' => 'If the account needs verification, a link has been sent.']);
    }

    if ($route === '/auth/verify-email' && $method === 'POST') {
        $input = json_body();
        $token = (string) ($input['token'] ?? '');
        if (strlen($token) < 20) api_error(400, 'INVALID_TOKEN', 'The verification link is invalid or expired.');
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, user_id FROM action_tokens WHERE token_hash = ? AND purpose = 'verify_email' AND used_at IS NULL AND expires_at > NOW() FOR UPDATE");
        $stmt->execute([hash_token($token)]);
        $action = $stmt->fetch();
        if (!$action) {
            $pdo->rollBack();
            api_error(400, 'INVALID_TOKEN', 'The verification link is invalid or expired.');
        }
        $pdo->prepare("UPDATE users SET status = 'active', email_verified_at = NOW() WHERE id = ? AND status = 'pending'")
            ->execute([$action['user_id']]);
        $pdo->prepare('UPDATE action_tokens SET used_at = NOW() WHERE id = ?')->execute([$action['id']]);
        $pdo->commit();
        json_response(['message' => 'Email verified. You can now sign in.']);
    }

    if ($route === '/auth/login' && $method === 'POST') {
        $input = json_body();
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $stmt = $pdo->prepare(
            "SELECT u.id, u.name, u.email, u.role, u.status, u.email_verified_at, u.password_hash,
                    u.is_premium, u.premium_until, cp.company_name, sp.university, sp.major, sp.phone, sp.portfolio_url
             FROM users u LEFT JOIN company_profiles cp ON cp.user_id = u.id
             LEFT JOIN student_profiles sp ON sp.user_id = u.id WHERE u.email = ? LIMIT 1"
        );
        $stmt->execute([$email]);
        $account = $stmt->fetch();
        if (!$account || !password_verify($password, (string) $account['password_hash']) ||
            (isset($input['role']) && $input['role'] !== $account['role'])) {
            api_error(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
        }
        if (!$account['email_verified_at']) api_error(403, 'EMAIL_NOT_VERIFIED', 'Verify your email before signing in.');
        if ($account['status'] !== 'active') api_error(403, 'ACCOUNT_UNAVAILABLE', 'This account is not active.');
        create_session((string) $account['id']);
        $premiumUntil = $account['premium_until'] ? new DateTimeImmutable($account['premium_until']) : null;
        $user = [
            'id' => (string) $account['id'], 'name' => (string) $account['name'], 'email' => (string) $account['email'],
            'role' => (string) $account['role'], 'isPremium' => (bool) $account['is_premium'] && $premiumUntil && $premiumUntil > new DateTimeImmutable(),
            'premiumUntil' => $premiumUntil?->format(DATE_ATOM),
        ];
        if ($account['role'] === 'company') $user['representativeName'] = (string) $account['name'];
        foreach (['company_name' => 'companyName', 'university' => 'university', 'major' => 'major', 'phone' => 'phone', 'portfolio_url' => 'portfolioUrl'] as $key => $output) {
            if ($account[$key]) $user[$output] = (string) $account[$key];
        }
        json_response(['user' => $user]);
    }

    if ($route === '/auth/logout' && $method === 'POST') {
        $token = $_COOKIE['internspace_session'] ?? null;
        if ($token) $pdo->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash_token($token)]);
        set_session_cookie('', true);
        json_response(null, 204);
    }

    if ($route === '/auth/me' && $method === 'GET') json_response(['user' => get_session_user()]);

    if ($route === '/auth/forgot-password' && $method === 'POST') {
        $input = json_body();
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$email]);
        $account = $stmt->fetch();
        $developmentResetUrl = null;
        if ($account) {
            $pdo->prepare("DELETE FROM action_tokens WHERE user_id = ? AND purpose = 'reset_password'")->execute([$account['id']]);
            $token = random_token();
            $pdo->prepare("INSERT INTO action_tokens (id, user_id, purpose, token_hash, expires_at) VALUES (?, ?, 'reset_password', ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))")
                ->execute([uuid_v4(), $account['id'], hash_token($token)]);
            $url = $config['APP_URL'] . '/reset-password?token=' . urlencode($token);
            send_action_email($email, 'Reset your InternSpace password', $url);
            if ($config['NODE_ENV'] === 'development' && !$config['SMTP_FROM']) $developmentResetUrl = $url;
        }
        $response = ['message' => 'If an active account matches that email, a reset link has been sent.'];
        if ($developmentResetUrl) $response['developmentResetUrl'] = $developmentResetUrl;
        json_response($response);
    }

    if ($route === '/auth/reset-password' && $method === 'POST') {
        $input = json_body();
        $token = (string) ($input['token'] ?? '');
        $password = (string) ($input['password'] ?? '');
        if (strlen($password) < 8 || strlen($password) > 72) api_error(400, 'VALIDATION_ERROR', 'Password must be 8-72 characters.');
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, user_id FROM action_tokens WHERE token_hash = ? AND purpose = 'reset_password' AND used_at IS NULL AND expires_at > NOW() FOR UPDATE");
        $stmt->execute([hash_token($token)]);
        $action = $stmt->fetch();
        if (!$action) {
            $pdo->rollBack();
            api_error(400, 'INVALID_TOKEN', 'The reset link is invalid or expired.');
        }
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND status = 'active'")
            ->execute([$hash, $action['user_id']]);
        $pdo->prepare('UPDATE action_tokens SET used_at = NOW() WHERE id = ?')->execute([$action['id']]);
        $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$action['user_id']]);
        $pdo->commit();
        json_response(['message' => 'Password updated. Sign in with your new password.']);
    }

    // Profiles
    if ($route === '/profiles/me' && $method === 'GET') {
        $user = get_session_user();
        if ($user['role'] === 'student') {
            $stmt = $pdo->prepare("SELECT university, major, nim, phone, bio, portfolio_url, resume_file_id, verification_status FROM student_profiles WHERE user_id = ? LIMIT 1");
            $stmt->execute([$user['id']]);
            $profile = $stmt->fetch() ?: [];
            $stmt = $pdo->prepare("SELECT s.name FROM student_skills ss JOIN skills s ON s.id = ss.skill_id WHERE ss.user_id = ? ORDER BY s.name");
            $stmt->execute([$user['id']]);
            $profile['skills'] = array_column($stmt->fetchAll(), 'name');
            json_response(['user' => $user, 'profile' => $profile]);
        }
        if ($user['role'] === 'company') {
            $stmt = $pdo->prepare("SELECT company_name, industry, website, verified, verification_status, logo_file_id FROM company_profiles WHERE user_id = ? LIMIT 1");
            $stmt->execute([$user['id']]);
            json_response(['user' => $user, 'profile' => $stmt->fetch() ?: null]);
        }
        json_response(['user' => $user, 'profile' => null]);
    }

    if ($route === '/profiles/student' && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['student']);
        $input = json_body();
        $name = null;
        if (array_key_exists('name', $input)) {
            $name = trim_text($input['name']);
            if ($name === '') api_error(400, 'VALIDATION_ERROR', 'Name cannot be empty.');
        }
        $hasNim = array_key_exists('nim', $input);
        $nim = $hasNim ? trim_text($input['nim']) : null;
        if ($nim === '') $nim = null;
        $hasBio = array_key_exists('bio', $input);
        if ($hasBio && $input['bio'] !== null && !is_string($input['bio'])) {
            api_error(400, 'VALIDATION_ERROR', 'Bio must be text.');
        }
        $bio = $hasBio && is_string($input['bio']) ? trim($input['bio']) : null;
        $hasPortfolioUrl = array_key_exists('portfolioUrl', $input);
        $portfolioUrl = $hasPortfolioUrl ? trim_text($input['portfolioUrl']) : null;
        if ($portfolioUrl === '') $portfolioUrl = null;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$user['id']]);
            $stmt = $pdo->prepare('SELECT user_id FROM student_profiles WHERE user_id = ? LIMIT 1');
            $stmt->execute([$user['id']]);
            if (!$stmt->fetch()) {
                $pdo->prepare("INSERT INTO student_profiles (user_id, university, major, nim, phone) VALUES (?, 'Not provided', 'Not provided', NULL, '')")
                    ->execute([$user['id']]);
            }
            if ($name !== null) {
                $pdo->prepare("UPDATE users SET name = ? WHERE id = ? AND role = 'student'")
                    ->execute([$name, $user['id']]);
            }
            $pdo->prepare("UPDATE student_profiles SET
                university = COALESCE(?, university), major = COALESCE(?, major), nim = IF(?, ?, nim),
                phone = COALESCE(?, phone), bio = IF(?, ?, bio), portfolio_url = IF(?, ?, portfolio_url),
                verification_status = 'pending' WHERE user_id = ?")
                ->execute([
                    $input['university'] ?? null, $input['major'] ?? null, $hasNim, $nim,
                    $input['phone'] ?? null, $hasBio, $bio, $hasPortfolioUrl, $portfolioUrl, $user['id'],
                ]);
            if (isset($input['skills'])) {
                if (!is_array($input['skills'])) api_error(400, 'VALIDATION_ERROR', 'Skills must be an array.');
                save_student_skills($pdo, $user['id'], $input['skills']);
            }
            $pdo->commit();
        } catch (mysqli_sql_exception $e) {
            $pdo->rollBack();
            if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'uq_student_profiles_nim')) {
                api_error(409, 'NIM_IN_USE', 'A student account with this NIM already exists.');
            }
            throw $e;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        json_response(['message' => 'Student profile updated.']);
    }

    if ($route === '/profiles/company' && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['company']);
        $input = json_body();
        $pdo->prepare("UPDATE company_profiles SET company_name = COALESCE(?, company_name), industry = COALESCE(?, industry),
            website = COALESCE(?, website), verified = FALSE, verification_status = 'pending' WHERE user_id = ?")
            ->execute([$input['companyName'] ?? null, $input['industry'] ?? null, $input['website'] ?? null, $user['id']]);
        json_response(['message' => 'Company profile updated.']);
    }

    // Project routes
    if ($route === '/projects' && $method === 'GET') {
        $search = substr(trim((string) ($_GET['q'] ?? '')), 0, 120);
        $category = substr(trim((string) ($_GET['category'] ?? '')), 0, 100);
        $duration = (string) ($_GET['duration'] ?? '');
        $where = ["p.status = 'approved'"]; $values = [];
        if ($search !== '') {
            $like = '%' . $search . '%';
            $where[] = "(p.title LIKE ? OR p.description LIKE ? OR cp.company_name LIKE ? OR EXISTS (SELECT 1 FROM project_skills ps JOIN skills s ON s.id = ps.skill_id WHERE ps.project_id = p.id AND s.name LIKE ?))";
            array_push($values, $like, $like, $like, $like);
        }
        if ($category !== '' && $category !== 'All') { $where[] = 'p.category = ?'; $values[] = $category; }
        if ($duration === '2-4 weeks') $where[] = 'p.duration_weeks BETWEEN 2 AND 4';
        elseif ($duration === '1-2 months') $where[] = 'p.duration_weeks BETWEEN 4 AND 8';
        elseif ($duration === '>2 months') $where[] = 'p.duration_weeks > 8';
        $sql = "SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend,
                       p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id
                FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id
                WHERE " . implode(' AND ', $where) . " ORDER BY p.is_featured DESC, p.created_at DESC";
        $stmt = $pdo->prepare($sql); $stmt->execute($values); $projects = $stmt->fetchAll();
        $mapped = array_map('map_project', $projects);
        foreach ($mapped as &$project) $project['skillsRequired'] = project_skills($pdo, $project['id']);
        json_response(['projects' => $mapped]);
    }

    if ($route === '/projects/recommendations' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['student']);
        $projects = $pdo->query("SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend, p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.status = 'approved' ORDER BY p.is_featured DESC, p.created_at DESC")->fetchAll();
        $stmt = $pdo->prepare("SELECT s.name FROM student_skills ss JOIN skills s ON s.id = ss.skill_id WHERE ss.user_id = ?");
        $stmt->execute([$user['id']]); $candidate = array_map(fn($r) => mb_strtolower($r['name']), $stmt->fetchAll());
        $mapped = [];
        foreach ($projects as $row) {
            $project = map_project($row);
            $project['skillsRequired'] = project_skills($pdo, $project['id']);
            $required = array_map('mb_strtolower', $project['skillsRequired']);
            $matches = count(array_intersect($required, $candidate));
            $project['skillMatchPercent'] = count($required) ? (int) round($matches / count($required) * 100) : 100;
            $mapped[] = $project;
        }
        json_response(['projects' => $mapped]);
    }

    if ($route === '/projects/mine' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['company']);
        $stmt = $pdo->prepare("SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend, p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.company_id = ? ORDER BY p.created_at DESC");
        $stmt->execute([$user['id']]); $projects = $stmt->fetchAll();
        $mapped = [];
        foreach ($projects as $row) { $project = map_project($row); $project['skillsRequired'] = project_skills($pdo, $project['id']); $mapped[] = $project; }
        json_response(['projects' => $mapped]);
    }

    if ($route === '/projects/admin/pending' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $projects = $pdo->query("SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend, p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.status = 'pending' ORDER BY p.created_at ASC")->fetchAll();
        $mapped = [];
        foreach ($projects as $row) { $project = map_project($row); $project['skillsRequired'] = project_skills($pdo, $project['id']); $mapped[] = $project; }
        json_response(['projects' => $mapped]);
    }

    if ($route === '/projects' && $method === 'POST') {
        $user = get_session_user(); require_role($user, ['company']);
        $profile = $pdo->prepare('SELECT user_id FROM company_profiles WHERE user_id = ? LIMIT 1');
        $profile->execute([$user['id']]);
        if (!$profile->fetch()) {
            api_error(409, 'COMPANY_PROFILE_REQUIRED', 'Your company profile is missing. Restore it before creating projects.');
        }
        $input = json_body();
        require_fields($input, ['title', 'category', 'description', 'durationWeeks', 'location', 'skillsRequired']);
        if (!is_array($input['skillsRequired'])) api_error(400, 'VALIDATION_ERROR', 'Required skills must be an array.');
        $id = uuid_v4();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO projects (id, company_id, title, category, description, duration_weeks, location, stipend) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $user['id'], trim_text($input['title']), trim_text($input['category']), trim_text($input['description']), (int) $input['durationWeeks'], trim_text($input['location']), trim_text($input['stipend'] ?? '')]);
            save_project_skills($pdo, $id, $input['skillsRequired']);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $stmt = $pdo->prepare("SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend, p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.id = ? LIMIT 1");
        $stmt->execute([$id]); $project = map_project($stmt->fetch()); $project['skillsRequired'] = project_skills($pdo, $id);
        json_response(['project' => $project], 201);
    }

    if (preg_match('#^/projects/([0-9a-f-]+)/approval$#i', $route, $match) && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['admin']);
        $input = json_body();
        if (!in_array($input['status'] ?? '', ['approved', 'rejected'], true)) api_error(400, 'VALIDATION_ERROR', 'Invalid project status.');
        $stmt = $pdo->prepare("UPDATE projects SET status = ? WHERE id = ? AND status = 'pending'");
        $stmt->execute([$input['status'], $match[1]]);
        if (!$stmt->rowCount()) api_error(409, 'PROJECT_NOT_PENDING', 'Project is not awaiting review.');
        json_response(['status' => $input['status']]);
    }

    if (preg_match('#^/projects/([0-9a-f-]+)$#i', $route, $match) && $method === 'GET') {
        $stmt = $pdo->prepare("SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend, p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.id = ? AND p.status = 'approved' LIMIT 1");
        $stmt->execute([$match[1]]);
        $row = $stmt->fetch();
        if (!$row) api_error(404, 'PROJECT_NOT_FOUND', 'Project not found.');
        $project = map_project($row); $project['skillsRequired'] = project_skills($pdo, $project['id']);
        json_response(['project' => $project]);
    }

    if (preg_match('#^/projects/([0-9a-f-]+)$#i', $route, $match) && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['company']);
        $input = json_body();
        require_fields($input, ['title', 'category', 'description', 'durationWeeks', 'location', 'skillsRequired']);
        if (!is_array($input['skillsRequired'])) api_error(400, 'VALIDATION_ERROR', 'Required skills must be an array.');
        $stmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND company_id = ? LIMIT 1");
        $stmt->execute([$match[1], $user['id']]);
        if (!$stmt->fetch()) api_error(404, 'PROJECT_NOT_FOUND', 'Project not found.');
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE projects SET title = ?, category = ?, description = ?, duration_weeks = ?, location = ?, stipend = ?, status = 'pending' WHERE id = ? AND company_id = ?")
                ->execute([trim_text($input['title']), trim_text($input['category']), trim_text($input['description']), (int) $input['durationWeeks'], trim_text($input['location']), trim_text($input['stipend'] ?? ''), $match[1], $user['id']]);
            save_project_skills($pdo, $match[1], $input['skillsRequired']);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $stmt = $pdo->prepare("SELECT p.id, p.company_id, p.title, p.category, p.description, p.duration_weeks, p.location, p.stipend, p.is_featured, p.status, p.created_at, cp.company_name, cp.logo_file_id FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.id = ? LIMIT 1");
        $stmt->execute([$match[1]]);
        $project = map_project($stmt->fetch()); $project['skillsRequired'] = project_skills($pdo, $match[1]);
        json_response(['project' => $project]);
    }

    if (preg_match('#^/projects/([0-9a-f-]+)$#i', $route, $match) && $method === 'DELETE') {
        $user = get_session_user(); require_role($user, ['company']);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id FROM projects WHERE id = ? AND company_id = ? FOR UPDATE');
        $stmt->execute([$match[1], $user['id']]);
        if (!$stmt->fetch()) {
            $pdo->rollBack();
            api_error(404, 'PROJECT_NOT_FOUND', 'Project not found.');
        }
        $stmt = $pdo->prepare('SELECT id FROM applications WHERE project_id = ? LIMIT 1');
        $stmt->execute([$match[1]]);
        if ($stmt->fetch()) {
            $pdo->rollBack();
            api_error(409, 'PROJECT_HAS_APPLICATIONS', 'A project with applications cannot be deleted.');
        }
        $pdo->prepare('DELETE FROM projects WHERE id = ? AND company_id = ?')->execute([$match[1], $user['id']]);
        $pdo->commit();
        json_response(null, 204);
    }

    if (preg_match('#^/projects/([0-9a-f-]+)/match$#i', $route, $match) && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['student']);
        $stmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND status = 'approved' LIMIT 1");
        $stmt->execute([$match[1]]);
        if (!$stmt->fetch()) api_error(404, 'PROJECT_NOT_FOUND', 'Project not found.');
        $required = array_map('mb_strtolower', project_skills($pdo, $match[1]));
        $stmt = $pdo->prepare("SELECT s.name FROM student_skills ss JOIN skills s ON s.id = ss.skill_id WHERE ss.user_id = ?");
        $stmt->execute([$user['id']]); $candidate = array_map(fn($r) => mb_strtolower($r['name']), $stmt->fetchAll());
        $matched = array_values(array_intersect($required, $candidate));
        $percent = count($required) ? (int) round(count($matched) / count($required) * 100) : 100;
        json_response(['matchPercent' => $percent, 'matchedSkills' => $matched]);
    }

    // Applications
    if ($route === '/applications' && $method === 'POST') {
        $user = get_session_user(); require_role($user, ['student']);
        $input = json_body();
        require_fields($input, ['projectId', 'semester', 'motivation', 'relevantExperience', 'university', 'studyProgram', 'phone']);
        $id = uuid_v4();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id, is_premium, premium_until, status, email_verified_at FROM users WHERE id = ? FOR UPDATE");
        $stmt->execute([$user['id']]); $student = $stmt->fetch();
        if (!$student || $student['status'] !== 'active' || !$student['email_verified_at']) {
            $pdo->rollBack();
            api_error(403, 'ACCOUNT_UNAVAILABLE', 'An active verified account is required.');
        }
        $stmt = $pdo->prepare('SELECT user_id FROM student_profiles WHERE user_id = ? LIMIT 1');
        $stmt->execute([$user['id']]);
        if (!$stmt->fetch()) {
            $university = trim_text($input['university']);
            $major = trim_text($input['studyProgram']);
            $phone = trim_text($input['phone']);
            if ($university === '' || $major === '' || $phone === '') {
                $pdo->rollBack();
                api_error(400, 'VALIDATION_ERROR', 'Complete your student profile before applying.');
            }
            $pdo->prepare('INSERT INTO student_profiles (user_id, university, major, nim, phone) VALUES (?, ?, ?, NULL, ?)')
                ->execute([$user['id'], $university, $major, $phone]);
        }
        $stmt = $pdo->prepare("SELECT id FROM projects WHERE id = ? AND status = 'approved' FOR UPDATE");
        $stmt->execute([$input['projectId']]);
        if (!$stmt->fetch()) {
            $pdo->rollBack();
            api_error(404, 'PROJECT_NOT_FOUND', 'This project is not available.');
        }
        $stmt = $pdo->prepare('SELECT id FROM applications WHERE project_id = ? AND student_id = ? LIMIT 1');
        $stmt->execute([$input['projectId'], $user['id']]);
        if ($existingApplication = $stmt->fetch()) {
            $pdo->commit();
            $application = application_by_id($pdo, (string) $existingApplication['id']);
            json_response(['application' => $application]);
        }
        $premiumUntil = $student['premium_until'] ? new DateTimeImmutable($student['premium_until']) : null;
        $isPremium = (bool) $student['is_premium'] && $premiumUntil && $premiumUntil > new DateTimeImmutable();
        if (!$isPremium) {
            $stmt = $pdo->prepare("SELECT COUNT(*) AS count FROM applications WHERE student_id = ? AND status IN ('submitted', 'reviewing', 'accepted')");
            $stmt->execute([$user['id']]); $count = (int) $stmt->fetch()['count'];
            if ($count >= 3) {
                $pdo->rollBack();
                api_error(409, 'FREE_APPLICATION_LIMIT', 'Free accounts can have up to three active applications.');
            }
        }
        try {
            $pdo->prepare("INSERT INTO applications (id, project_id, student_id, semester, motivation, experience, portfolio_url, linkedin_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $input['projectId'], $user['id'], trim_text($input['semester']), trim_text($input['motivation']), trim_text($input['relevantExperience']), $input['portfolioUrl'] ?: null, $input['linkedinUrl'] ?: null]);
        } catch (mysqli_sql_exception $e) {
            $pdo->rollBack();
            if ($e->getCode() === 1062) api_error(409, 'APPLICATION_EXISTS', 'You have already applied to this project.');
            throw $e;
        }
        $pdo->commit();
        $application = application_by_id($pdo, $id);
        json_response(['application' => $application], 201);
    }

    if ($route === '/applications/mine' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['student']);
        $stmt = $pdo->prepare(application_select() . " WHERE a.student_id = ? ORDER BY a.created_at DESC");
        $stmt->execute([$user['id']]); $applications = array_map(fn($r) => map_application($pdo, $r), $stmt->fetchAll());
        json_response(['applications' => $applications]);
    }

    if (preg_match('#^/applications/([0-9a-f-]+)$#i', $route, $match) && $method === 'DELETE') {
        $user = get_session_user(); require_role($user, ['student']);
        $stmt = $pdo->prepare("DELETE FROM applications WHERE id = ? AND student_id = ? AND status = 'submitted'");
        $stmt->execute([$match[1], $user['id']]);
        if (!$stmt->rowCount()) api_error(409, 'APPLICATION_NOT_WITHDRAWABLE', 'Only submitted applications can be withdrawn.');
        json_response(null, 204);
    }

    if ($route === '/applications/company' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['company']);
        $sql = application_select(true) . " WHERE p.company_id = ? ORDER BY is_priority DESC, skill_match_percent DESC, a.created_at ASC";
        $stmt = $pdo->prepare($sql); $stmt->execute([$user['id']]); $applications = array_map(fn($r) => map_application($pdo, $r), $stmt->fetchAll());
        json_response(['applications' => $applications]);
    }

    if (preg_match('#^/applications/([0-9a-f-]+)/status$#i', $route, $match) && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['company']);
        $input = json_body();
        if (!in_array($input['status'] ?? '', ['reviewing', 'accepted', 'rejected'], true)) api_error(400, 'VALIDATION_ERROR', 'Invalid application status.');
        $stmt = $pdo->prepare("UPDATE applications a JOIN projects p ON p.id = a.project_id SET a.status = ? WHERE a.id = ? AND p.company_id = ? AND a.status IN ('submitted', 'reviewing')");
        $stmt->execute([$input['status'], $match[1], $user['id']]);
        if (!$stmt->rowCount()) api_error(404, 'APPLICATION_NOT_FOUND', 'Application not found or no longer editable.');
        json_response(['status' => $input['status']]);
    }

    // Transactions
    if ($route === '/transactions/plans' && $method === 'GET') {
        json_response(['plans' => [
            ['id' => 'student_premium', 'name' => 'InternSpace Student Premium', 'amount' => 35000, 'role' => 'student'],
            ['id' => 'company_premium', 'name' => 'InternSpace Company Premium', 'amount' => 400000, 'role' => 'company'],
        ]]);
    }

    if ($route === '/transactions' && $method === 'POST') {
        $user = get_session_user();
        $input = json_body();
        $plans = [
            'student_premium' => ['role' => 'student', 'amount' => 35000, 'label' => 'InternSpace Student Premium'],
            'company_premium' => ['role' => 'company', 'amount' => 400000, 'label' => 'InternSpace Company Premium'],
        ];
        $plan = $plans[$input['plan'] ?? ''] ?? null;
        if (!$plan) api_error(400, 'VALIDATION_ERROR', 'Invalid premium plan.');
        if ($user['role'] !== $plan['role']) api_error(403, 'PLAN_NOT_AVAILABLE', 'This plan is not available for your account type.');
        $id = uuid_v4();
        $pdo->prepare("INSERT INTO transactions (id, user_id, plan, amount, method, status) VALUES (?, ?, ?, ?, ?, 'pending')")
            ->execute([$id, $user['id'], $input['plan'], $plan['amount'], $input['method']]);
        json_response(['transaction' => ['id' => $id, 'plan' => $input['plan'], 'planName' => $plan['label'], 'amount' => $plan['amount'], 'method' => $input['method'], 'status' => 'pending']], 201);
    }

    if ($route === '/transactions/mine' && $method === 'GET') {
        $user = get_session_user();
        $orderId = $_GET['order_id'] ?? null;
        $sql = "SELECT id, user_id, plan, amount, method, proof_file_id, status, created_at, verified_at FROM transactions WHERE user_id = ?";
        $values = [$user['id']];
        if ($orderId) { $sql .= ' AND id = ?'; $values[] = $orderId; }
        $sql .= ' ORDER BY created_at DESC LIMIT 50';
        $stmt = $pdo->prepare($sql); $stmt->execute($values);
        json_response(['transactions' => array_map(fn($r) => map_transaction($r), $stmt->fetchAll())]);
    }

    if ($route === '/transactions/admin' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $status = $_GET['status'] ?? 'pending';
        $sql = "SELECT t.id, t.user_id, t.plan, t.amount, t.method, t.proof_file_id, t.status, t.created_at, t.verified_at, u.name AS user_name, u.email AS user_email FROM transactions t JOIN users u ON u.id = t.user_id";
        $values = [];
        if ($status !== 'all') { $sql .= ' WHERE t.status = ?'; $values[] = $status; }
        $sql .= ' ORDER BY CASE WHEN t.status = \'pending\' THEN 0 ELSE 1 END, t.created_at ASC LIMIT 200';
        $stmt = $pdo->prepare($sql); $stmt->execute($values);
        json_response(['transactions' => array_map(fn($r) => map_transaction($r), $stmt->fetchAll())]);
    }

    if (preg_match('#^/transactions/([0-9a-f-]+)/review$#i', $route, $match) && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['admin']);
        $input = json_body();
        if (!in_array($input['status'] ?? '', ['verified', 'rejected'], true)) api_error(400, 'VALIDATION_ERROR', 'Invalid transaction status.');
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, user_id, status, proof_file_id FROM transactions WHERE id = ? FOR UPDATE');
        $stmt->execute([$match[1]]); $transaction = $stmt->fetch();
        if (!$transaction) api_error(404, 'TRANSACTION_NOT_FOUND', 'Transaction not found.');
        if ($transaction['status'] !== 'pending') api_error(409, 'TRANSACTION_ALREADY_REVIEWED', 'This transaction has already been reviewed.');
        if ($input['status'] === 'verified' && !$transaction['proof_file_id']) api_error(409, 'PAYMENT_PROOF_REQUIRED', 'Upload proof before verifying this transaction.');
        $pdo->prepare("UPDATE transactions SET status = ?, verified_by = ?, verified_at = NOW() WHERE id = ? AND status = 'pending'")
            ->execute([$input['status'], $user['id'], $match[1]]);
        if ($input['status'] === 'verified') {
            $pdo->prepare("UPDATE users SET is_premium = TRUE, premium_until = DATE_ADD(GREATEST(COALESCE(premium_until, NOW()), NOW()), INTERVAL 1 MONTH) WHERE id = ?")
                ->execute([$transaction['user_id']]);
        }
        $pdo->commit();
        json_response(['id' => $match[1], 'status' => $input['status']]);
    }

    // Admin
    if ($route === '/admin/dashboard' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $metrics = $pdo->query("SELECT
            (SELECT COUNT(*) FROM users WHERE role = 'student') AS total_students,
            (SELECT COUNT(*) FROM company_profiles) AS total_companies,
            (SELECT COUNT(*) FROM projects WHERE status = 'approved') AS approved_projects,
            (SELECT COUNT(*) FROM projects WHERE status = 'pending')
            + (SELECT COUNT(*) FROM company_profiles WHERE verification_status = 'pending')
            + (SELECT COUNT(*) FROM student_profiles sp JOIN users u ON u.id = sp.user_id WHERE sp.verification_status = 'pending' AND u.status = 'active' AND u.email_verified_at IS NOT NULL) AS pending_validations")->fetch();
        json_response(['totalStudents' => (int) $metrics['total_students'], 'totalCompanies' => (int) $metrics['total_companies'], 'approvedProjects' => (int) $metrics['approved_projects'], 'pendingValidations' => (int) $metrics['pending_validations']]);
    }

    if ($route === '/admin/companies' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($_GET['pageSize'] ?? 9)));
        $q = trim((string) ($_GET['q'] ?? ''));
        $industry = trim((string) ($_GET['industry'] ?? ''));
        $filters = []; $values = [];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $filters[] = '(cp.company_name LIKE ? OR u.name LIKE ? OR u.email LIKE ? OR cp.industry LIKE ?)';
            array_push($values, $like, $like, $like, $like);
        }
        if ($industry !== '') { $filters[] = 'cp.industry = ?'; $values[] = $industry; }
        $where = $filters ? 'WHERE ' . implode(' AND ', $filters) : '';

        $stats = $pdo->query("SELECT COUNT(*) AS total_partners,
            (SELECT COUNT(*) FROM projects WHERE status = 'approved') AS active_projects,
            COALESCE(SUM(cp.verification_status = 'pending'), 0) AS pending_verification,
            COALESCE(SUM(cp.verification_status = 'verified'), 0) AS verified_partners
            FROM company_profiles cp")->fetch();
        $industries = $pdo->query("SELECT DISTINCT industry FROM company_profiles WHERE industry IS NOT NULL AND TRIM(industry) <> '' ORDER BY industry")->fetchAll();

        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM company_profiles cp JOIN users u ON u.id = cp.user_id {$where}");
        $stmt->execute($values); $total = (int) $stmt->fetch()['total'];
        $sql = "SELECT cp.user_id AS id, cp.company_name, cp.industry, cp.website, cp.verification_status,
                u.name AS account_name, u.email, cp.logo_file_id,
                COALESCE(project_counts.active_projects, 0) AS active_projects, u.created_at
                FROM company_profiles cp JOIN users u ON u.id = cp.user_id
                LEFT JOIN (SELECT company_id, COUNT(*) AS active_projects FROM projects WHERE status = 'approved' GROUP BY company_id) project_counts
                ON project_counts.company_id = cp.user_id {$where}
                ORDER BY u.created_at DESC LIMIT ? OFFSET ?";
        $stmt = $pdo->prepare($sql);
        foreach ($values as $i => $value) $stmt->bindValue($i + 1, $value);
        $stmt->bindValue(count($values) + 1, $pageSize);
        $stmt->bindValue(count($values) + 2, ($page - 1) * $pageSize);
        $stmt->execute();
        $companies = array_map(fn($c) => [
            'id' => $c['id'], 'name' => $c['company_name'], 'industry' => $c['industry'], 'website' => $c['website'],
            'accountName' => $c['account_name'], 'email' => $c['email'], 'status' => $c['verification_status'],
            'logoUrl' => $c['logo_file_id'] ? '/api/v1/files/' . $c['logo_file_id'] : null,
            'activeProjects' => (int) $c['active_projects'], 'createdAt' => date(DATE_ATOM, strtotime($c['created_at'])),
        ], $stmt->fetchAll());
        json_response([
            'companies' => $companies,
            'stats' => [
                'totalPartners' => (int) $stats['total_partners'],
                'activeProjects' => (int) $stats['active_projects'],
                'pendingVerification' => (int) $stats['pending_verification'],
                'verifiedPartners' => (int) $stats['verified_partners'],
            ],
            'industries' => array_column($industries, 'industry'),
            'page' => $page, 'pageSize' => $pageSize, 'total' => $total,
            'totalPages' => (int) ceil($total / $pageSize),
        ]);
    }

    if ($route === '/admin/validations' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $pending = "
          (SELECT 'project' AS type, p.id, 'Project Proposal' AS label, p.title,
             CONCAT(p.category, ' • ', LEFT(p.description, 140)) AS detail,
             cp.company_name AS submitter_name, IF(cp.verified = TRUE, 'VERIFIED COMPANY', 'COMPANY ACCOUNT') AS submitter_detail,
             cp.logo_file_id AS image_file_id, NULL AS attachment_file_id, p.created_at
           FROM projects p JOIN company_profiles cp ON cp.user_id = p.company_id WHERE p.status = 'pending'
           UNION ALL
           SELECT 'company', cp.user_id, 'Company Registration', cp.company_name,
             CONCAT(COALESCE(cp.industry, 'Industry not provided'), ' • ', COALESCE(cp.website, 'Company profile')),
             u.name, u.email, cp.logo_file_id, NULL, u.created_at
           FROM company_profiles cp JOIN users u ON u.id = cp.user_id WHERE cp.verification_status = 'pending'
           UNION ALL
           SELECT 'student', sp.user_id, 'Student Verification',
             CONCAT(COALESCE(sp.university, 'University not provided'), ' • ', COALESCE(sp.major, 'Major not provided')),
             IF(sp.resume_file_id IS NULL, 'Student profile review', 'Resume attached for review'),
             u.name, u.email, NULL, sp.resume_file_id, u.created_at
           FROM student_profiles sp JOIN users u ON u.id = sp.user_id
           WHERE sp.verification_status = 'pending' AND u.status = 'active' AND u.email_verified_at IS NOT NULL)";
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = min(50, max(1, (int) ($_GET['pageSize'] ?? 4)));
        $type = (string) ($_GET['type'] ?? 'all');
        if (!in_array($type, ['all', 'project', 'company', 'student'], true)) api_error(400, 'VALIDATION_ERROR', 'Invalid validation type.');
        $where = $type === 'all' ? '' : 'WHERE type = ?';
        $values = $type === 'all' ? [] : [$type];
        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM {$pending} AS validations {$where}");
        $stmt->execute($values); $total = (int) $stmt->fetch()['total'];
        $sql = "SELECT type, id, label, title, detail, submitter_name, submitter_detail, image_file_id, attachment_file_id, created_at
                FROM {$pending} AS validations {$where} ORDER BY created_at DESC LIMIT ? OFFSET ?";
        $stmt = $pdo->prepare($sql);
        foreach ($values as $i => $value) $stmt->bindValue($i + 1, $value);
        $stmt->bindValue(count($values) + 1, $pageSize);
        $stmt->bindValue(count($values) + 2, ($page - 1) * $pageSize);
        $stmt->execute();
        $validations = array_map(fn($v) => [
            'type' => $v['type'], 'id' => $v['id'], 'label' => $v['label'], 'title' => $v['title'], 'detail' => $v['detail'],
            'submitterName' => $v['submitter_name'], 'submitterDetail' => $v['submitter_detail'],
            'imageUrl' => $v['image_file_id'] ? '/api/v1/files/' . $v['image_file_id'] : null,
            'attachmentUrl' => $v['attachment_file_id'] ? '/api/v1/files/' . $v['attachment_file_id'] : null,
            'submittedAt' => date(DATE_ATOM, strtotime($v['created_at'])),
        ], $stmt->fetchAll());
        json_response(['validations' => $validations, 'page' => $page, 'pageSize' => $pageSize, 'total' => $total, 'totalPages' => (int) ceil($total / $pageSize)]);
    }

    if (preg_match('#^/admin/validations/(company|student)/([0-9a-f-]+)$#i', $route, $match) && $method === 'PATCH') {
        $user = get_session_user(); require_role($user, ['admin']);
        $input = json_body();
        if (!in_array($input['status'] ?? '', ['verified', 'rejected'], true)) api_error(400, 'VALIDATION_ERROR', 'Invalid validation status.');
        if ($match[1] === 'company') {
            $stmt = $pdo->prepare("UPDATE company_profiles SET verification_status = ?, verified = ? WHERE user_id = ? AND verification_status = 'pending'");
            $stmt->execute([$input['status'], $input['status'] === 'verified' ? 1 : 0, $match[2]]);
        } else {
            $stmt = $pdo->prepare("UPDATE student_profiles SET verification_status = ? WHERE user_id = ? AND verification_status = 'pending'");
            $stmt->execute([$input['status'], $match[2]]);
        }
        if (!$stmt->rowCount()) api_error(409, 'VALIDATION_ALREADY_REVIEWED', 'This validation is no longer pending.');
        json_response(['status' => $input['status']]);
    }

    if ($route === '/admin/students/export' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $q = trim((string) ($_GET['q'] ?? ''));
        $where = "WHERE u.role = 'student'"; $values = [];
        if ($q !== '') { $like = '%' . $q . '%'; $where .= ' AND (u.name LIKE ? OR u.email LIKE ? OR sp.university LIKE ?)'; $values = [$like, $like, $like]; }
        $stmt = $pdo->prepare("SELECT u.id, u.name, u.email, u.status, u.email_verified_at, u.created_at, sp.university FROM users u JOIN student_profiles sp ON sp.user_id = u.id {$where} ORDER BY u.created_at DESC");
        $stmt->execute($values);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="InternSpace_Students_Directory.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Name', 'Email', 'University', 'Status', 'Join Date']);
        foreach ($stmt->fetchAll() as $student) {
            $status = $student['status'] === 'suspended' ? 'FLAGGED' : ($student['status'] === 'active' && $student['email_verified_at'] ? 'VERIFIED' : 'PENDING');
            fputcsv($out, [$student['name'], $student['email'], $student['university'], $status, date(DATE_ATOM, strtotime($student['created_at']))]);
        }
        fclose($out); exit;
    }

    if ($route === '/admin/students/invitations' && $method === 'POST') {
        $user = get_session_user(); require_role($user, ['admin']);
        $input = json_body();
        require_fields($input, ['name', 'email', 'university']);
        $email = strtolower(trim((string) $input['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) api_error(400, 'VALIDATION_ERROR', 'Enter a valid email address.');
        $id = uuid_v4(); $token = random_token();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO users (id, name, email, password_hash, role, status) VALUES (?, ?, ?, NULL, 'student', 'pending')")
                ->execute([$id, trim_text($input['name']), $email]);
            $pdo->prepare("INSERT INTO student_profiles (user_id, university, major, nim, phone) VALUES (?, ?, 'Not provided', NULL, '')")
                ->execute([$id, trim_text($input['university'])]);
            $pdo->prepare("INSERT INTO action_tokens (id, user_id, purpose, token_hash, expires_at) VALUES (?, ?, 'verify_email', ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))")
                ->execute([uuid_v4(), $id, hash_token($token)]);
            $pdo->commit();
        } catch (mysqli_sql_exception $e) {
            $pdo->rollBack();
            if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'uq_users_email')) {
                api_error(409, 'EMAIL_IN_USE', 'An account with this email already exists.');
            }
            throw $e;
        }
        send_action_email($email, 'You are invited to InternSpace — verify your account and set a password',
            $config['APP_URL'] . '/verify-email?token=' . urlencode($token) . '&invited=1');
        json_response(['message' => 'Student invitation saved. The student must verify their email, then use Forgot password to set a password.'], 201);
    }

    if ($route === '/admin/students' && $method === 'GET') {
        $user = get_session_user(); require_role($user, ['admin']);
        $page = max(1, (int) ($_GET['page'] ?? 1)); $pageSize = min(100, max(1, (int) ($_GET['pageSize'] ?? 4))); $q = trim((string) ($_GET['q'] ?? ''));
        $where = "WHERE u.role = 'student'"; $values = [];
        if ($q !== '') { $like = '%' . $q . '%'; $where .= ' AND (u.name LIKE ? OR u.email LIKE ? OR sp.university LIKE ?)'; $values = [$like, $like, $like]; }
        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM users u JOIN student_profiles sp ON sp.user_id = u.id {$where}");
        $stmt->execute($values); $total = (int) $stmt->fetch()['total'];
        $stmt = $pdo->prepare("SELECT u.id, u.name, u.email, u.status, u.email_verified_at, u.created_at, sp.university FROM users u JOIN student_profiles sp ON sp.user_id = u.id {$where} ORDER BY u.created_at DESC LIMIT ? OFFSET ?");
        foreach ($values as $i => $value) $stmt->bindValue($i + 1, $value);
        $stmt->bindValue(count($values) + 1, $pageSize);
        $stmt->bindValue(count($values) + 2, ($page - 1) * $pageSize);
        $stmt->execute();
        $students = array_map(function($s) {
            $status = $s['status'] === 'suspended' ? 'FLAGGED' : ($s['status'] === 'active' && $s['email_verified_at'] ? 'VERIFIED' : 'PENDING');
            return ['id' => $s['id'], 'name' => $s['name'], 'email' => $s['email'], 'university' => $s['university'], 'status' => $status, 'joinedAt' => date(DATE_ATOM, strtotime($s['created_at']))];
        }, $stmt->fetchAll());
        json_response(['students' => $students, 'page' => $page, 'pageSize' => $pageSize, 'total' => $total, 'totalPages' => (int) ceil($total / $pageSize)]);
    }

    // Midtrans checkout and webhook
    if ($route === '/payments/midtrans/token' && $method === 'POST') {
        $user = get_session_user();
        $input = json_body();
        $plans = [
            'student_premium' => ['role' => 'student', 'amount' => 35000, 'label' => 'InternSpace Student Premium'],
            'company_premium' => ['role' => 'company', 'amount' => 400000, 'label' => 'InternSpace Company Premium'],
        ];
        $plan = $plans[$input['plan'] ?? ''] ?? null;
        if (!$plan) api_error(400, 'VALIDATION_ERROR', 'Invalid premium plan.');
        if ($user['role'] !== $plan['role']) api_error(403, 'PLAN_NOT_AVAILABLE', 'This plan is not available for your account type.');
        $serverKey = trim((string) $config['MIDTRANS_SERVER_KEY']);
        $clientKey = trim((string) $config['MIDTRANS_CLIENT_KEY']);
        if (!$serverKey || !$clientKey) api_error(503, 'PAYMENT_NOT_CONFIGURED', 'Midtrans server and client keys must both be configured.');
        $isProduction = $config['MIDTRANS_IS_PRODUCTION'];
        $expectedServerPrefix = $isProduction ? 'Mid-server-' : 'SB-Mid-server-';
        $expectedClientPrefix = $isProduction ? 'Mid-client-' : 'SB-Mid-client-';
        if (!str_starts_with($serverKey, $expectedServerPrefix) || !str_starts_with($clientKey, $expectedClientPrefix)) {
            api_error(503, 'PAYMENT_KEYS_ENVIRONMENT_MISMATCH', 'The Midtrans keys do not match the selected environment.');
        }
        $orderId = uuid_v4();
        $pdo->prepare("INSERT INTO transactions (id, user_id, plan, amount, method, status) VALUES (?, ?, ?, ?, 'ewallet', 'pending')")
            ->execute([$orderId, $user['id'], $input['plan'], $plan['amount']]);
        $payload = [
            'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $plan['amount']],
            'item_details' => [['id' => $input['plan'], 'price' => $plan['amount'], 'quantity' => 1, 'name' => $plan['label']]],
            'customer_details' => ['first_name' => $user['name'], 'email' => $user['email']],
            'callbacks' => ['finish' => $config['APP_URL'] . '/payment/success'],
        ];
        $endpoint = $isProduction ? 'https://app.midtrans.com/snap/v1/transactions' : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
        $curl = curl_init($endpoint);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Basic ' . base64_encode($serverKey . ':')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if ($body === false || $httpStatus >= 400) {
            $pdo->prepare("UPDATE transactions SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$orderId]);
            if ($body === false) {
                error_log('Midtrans checkout connection failed: ' . $curlError);
                api_error(502, 'MIDTRANS_CONNECTION_FAILED', 'Could not connect to Midtrans. Check network access and PHP cURL/TLS configuration.');
            }
            error_log('Midtrans checkout was rejected with HTTP ' . $httpStatus . '.');
            if ($httpStatus === 401) {
                api_error(502, 'MIDTRANS_UNAUTHORIZED', 'Midtrans rejected the Server Key. Confirm it is an active sandbox Server Key paired with the sandbox Client Key.');
            }
            api_error(502, 'MIDTRANS_CHECKOUT_FAILED', "Midtrans rejected the checkout request (HTTP {$httpStatus}). Check the sandbox account configuration.");
        }
        $snap = json_decode((string) $body, true);
        if (empty($snap['token'])) api_error(502, 'MIDTRANS_CHECKOUT_FAILED', 'Midtrans did not return a checkout token.');
        $snapJsUrl = $isProduction ? 'https://app.midtrans.com/snap/snap.js' : 'https://app.sandbox.midtrans.com/snap/snap.js';
        $snapJsUrl .= '?client-key=' . urlencode($clientKey);
        json_response(['token' => $snap['token'], 'orderId' => $orderId, 'amount' => $plan['amount'], 'snapJsUrl' => $snapJsUrl], 201);
    }

    if ($route === '/payments/midtrans/status' && $method === 'GET') {
        $user = get_session_user();
        $orderId = (string) ($_GET['order_id'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $orderId)) api_error(400, 'VALIDATION_ERROR', 'A valid payment order ID is required.');

        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$orderId, $user['id']]);
        $transaction = $stmt->fetch();
        if (!$transaction) api_error(404, 'TRANSACTION_NOT_FOUND', 'Payment transaction not found.');
        if ($transaction['status'] !== 'pending') json_response(['transaction' => map_transaction($transaction)]);

        $serverKey = trim((string) $config['MIDTRANS_SERVER_KEY']);
        if (!$serverKey) api_error(503, 'PAYMENT_NOT_CONFIGURED', 'Midtrans server key is not configured.');
        $statusBaseUrl = $config['MIDTRANS_IS_PRODUCTION']
            ? 'https://api.midtrans.com/v2/'
            : 'https://api.sandbox.midtrans.com/v2/';
        $curl = curl_init($statusBaseUrl . rawurlencode($orderId) . '/status');
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Basic ' . base64_encode($serverKey . ':')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $body = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if ($body === false) {
            error_log('Midtrans status request failed: ' . $curlError);
            api_error(502, 'MIDTRANS_STATUS_UNAVAILABLE', 'Could not retrieve payment status from Midtrans.');
        }
        if ($httpStatus >= 400) {
            error_log('Midtrans status request was rejected with HTTP ' . $httpStatus . '.');
            api_error(502, 'MIDTRANS_STATUS_UNAVAILABLE', "Midtrans could not confirm the payment status (HTTP {$httpStatus}).");
        }
        $status = json_decode((string) $body, true);
        if (!is_array($status) || ($status['order_id'] ?? null) !== $orderId) {
            api_error(502, 'MIDTRANS_STATUS_INVALID', 'Midtrans returned an invalid payment status response.');
        }
        if (isset($status['gross_amount']) && (int) round((float) $status['gross_amount']) !== (int) round((float) $transaction['amount'])) {
            api_error(400, 'AMOUNT_MISMATCH', 'Paid amount does not match the transaction.');
        }

        $paid = ($status['transaction_status'] ?? '') === 'settlement' ||
            (($status['transaction_status'] ?? '') === 'capture' && ($status['fraud_status'] ?? '') === 'accept');
        $failed = in_array($status['transaction_status'] ?? '', ['cancel', 'deny', 'expire'], true);
        if ($paid || $failed) {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT id, user_id, status FROM transactions WHERE id = ? FOR UPDATE');
            $stmt->execute([$orderId]);
            $current = $stmt->fetch();
            if ($current && $current['status'] === 'pending') {
                if ($paid) {
                    $pdo->prepare("UPDATE transactions SET status = 'verified', verified_at = NOW() WHERE id = ? AND status = 'pending'")->execute([$orderId]);
                    $pdo->prepare("UPDATE users SET is_premium = TRUE, premium_until = DATE_ADD(GREATEST(COALESCE(premium_until, NOW()), NOW()), INTERVAL 1 MONTH) WHERE id = ?")->execute([$current['user_id']]);
                } else {
                    $pdo->prepare("UPDATE transactions SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$orderId]);
                }
            }
            $pdo->commit();
        }

        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$orderId, $user['id']]);
        json_response(['transaction' => map_transaction($stmt->fetch())]);
    }

    if ($route === '/payments/midtrans/notification' && $method === 'POST') {
        $serverKey = (string) $config['MIDTRANS_SERVER_KEY'];
        $input = json_body();
        if (empty($input['order_id']) || empty($input['status_code']) || empty($input['gross_amount']) || empty($input['signature_key'])) {
            api_error(400, 'INVALID_NOTIFICATION', 'Notification payload is incomplete.');
        }
        $expected = hash('sha512', $input['order_id'] . $input['status_code'] . $input['gross_amount'] . $serverKey);
        if (!hash_equals($expected, (string) $input['signature_key'])) api_error(403, 'INVALID_SIGNATURE', 'Notification signature is not valid.');
        $paid = ($input['transaction_status'] ?? '') === 'settlement' ||
            (($input['transaction_status'] ?? '') === 'capture' && ($input['fraud_status'] ?? '') === 'accept');
        $failed = in_array($input['transaction_status'] ?? '', ['cancel', 'deny', 'expire'], true);
        if (!$paid && !$failed) json_response(['ok' => true]);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, user_id, amount, status FROM transactions WHERE id = ? FOR UPDATE');
        $stmt->execute([$input['order_id']]); $transaction = $stmt->fetch();
        if (!$transaction || $transaction['status'] !== 'pending') {
            $pdo->commit(); json_response(['ok' => true, 'ignored' => true]);
        }
        if ($paid && (float) $input['gross_amount'] !== (float) $transaction['amount']) {
            $pdo->rollBack(); api_error(400, 'AMOUNT_MISMATCH', 'Paid amount does not match the transaction.');
        }
        if ($paid) {
            $pdo->prepare("UPDATE transactions SET status = 'verified', verified_at = NOW() WHERE id = ? AND status = 'pending'")->execute([$transaction['id']]);
            $pdo->prepare("UPDATE users SET is_premium = TRUE, premium_until = DATE_ADD(GREATEST(COALESCE(premium_until, NOW()), NOW()), INTERVAL 1 MONTH) WHERE id = ?")->execute([$transaction['user_id']]);
        } else {
            $pdo->prepare("UPDATE transactions SET status = 'rejected' WHERE id = ? AND status = 'pending'")->execute([$transaction['id']]);
        }
        $pdo->commit();
        json_response(['ok' => true]);
    }

    // File and upload routes
    if (preg_match('#^/files/([0-9a-f-]+)$#i', $route, $match) && $method === 'GET') {
        $user = get_session_user();
        $stmt = $pdo->prepare('SELECT * FROM uploads WHERE id = ? LIMIT 1'); $stmt->execute([$match[1]]); $file = $stmt->fetch();
        if (!$file) api_error(404, 'FILE_NOT_FOUND', 'File not found.');
        $allowed = ['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($file['mime_type'], $allowed, true)) api_error(415, 'UNSUPPORTED_FILE_TYPE', 'This file type cannot be served.');
        $mayRead = $user['role'] === 'admin' || $file['owner_id'] === $user['id'];
        if (!$mayRead && $user['role'] === 'company') {
            if ($file['purpose'] === 'resume') {
                $stmt = $pdo->prepare("SELECT 1 FROM applications a JOIN projects p ON p.id = a.project_id JOIN student_profiles sp ON sp.user_id = a.student_id WHERE p.company_id = ? AND sp.resume_file_id = ? LIMIT 1");
                $stmt->execute([$user['id'], $file['id']]); $mayRead = (bool) $stmt->fetch();
            } elseif ($file['purpose'] === 'deliverable') {
                $stmt = $pdo->prepare("SELECT 1 FROM deliverables d JOIN applications a ON a.id = d.application_id JOIN projects p ON p.id = a.project_id WHERE p.company_id = ? AND d.upload_id = ? LIMIT 1");
                $stmt->execute([$user['id'], $file['id']]); $mayRead = (bool) $stmt->fetch();
            }
        }
        if (!$mayRead) api_error(403, 'FORBIDDEN', 'You cannot access this file.');
        $fullPath = rtrim($config['UPLOAD_DIR'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $file['storage_name'];
        if (!is_file($fullPath)) api_error(404, 'FILE_NOT_FOUND', 'File not found.');
        header('Content-Type: ' . $file['mime_type']);
        header('Content-Length: ' . filesize($fullPath));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $file['original_name']) . '"');
        header('Cache-Control: private, no-store');
        readfile($fullPath); exit;
    }

    if (preg_match('#^/(profiles/student/resume|profiles/company/logo|transactions/([0-9a-f-]+)/proof|applications/([0-9a-f-]+)/deliverables)$#i', $route, $match) && $method === 'POST') {
        $user = get_session_user();
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) api_error(400, 'FILE_REQUIRED', 'Choose a file to upload.');
        if ($_FILES['file']['size'] > 5 * 1024 * 1024) api_error(413, 'FILE_TOO_LARGE', 'Files must be 5 MB or smaller.');
        $mime = mime_content_type($_FILES['file']['tmp_name']) ?: '';
        $allowed = [
            'application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'image/jpeg', 'image/png', 'image/webp',
        ];
        if (!in_array($mime, $allowed, true)) api_error(415, 'UNSUPPORTED_FILE_TYPE', 'This file type is not allowed.');
        $purpose = str_contains($route, '/resume') ? 'resume' : (str_contains($route, '/logo') ? 'company_logo' : (str_contains($route, '/proof') ? 'payment_proof' : 'deliverable'));
        if ($purpose === 'resume') require_role($user, ['student']);
        if ($purpose === 'company_logo') require_role($user, ['company']);
        $id = uuid_v4();
        $extension = match ($mime) { 'application/pdf' => 'pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => 'bin' };
        $storageName = $id . '.' . $extension;
        if (!is_dir($config['UPLOAD_DIR'])) mkdir($config['UPLOAD_DIR'], 0700, true);
        $fullPath = rtrim($config['UPLOAD_DIR'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $storageName;
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $fullPath)) api_error(400, 'INVALID_UPLOAD', 'The uploaded file could not be accepted.');
        chmod($fullPath, 0600);
        $originalName = substr(preg_replace('/[\x00-\x1F\x7F"]/u', '', basename($_FILES['file']['name'])) ?: 'upload', 0, 180);
        $pdo->prepare("INSERT INTO uploads (id, owner_id, purpose, storage_name, original_name, mime_type, size_bytes) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $user['id'], $purpose, $storageName, $originalName, $mime, $_FILES['file']['size']]);
        if ($purpose === 'resume') $pdo->prepare("UPDATE student_profiles SET resume_file_id = ?, verification_status = 'pending' WHERE user_id = ?")->execute([$id, $user['id']]);
        if ($purpose === 'company_logo') $pdo->prepare("UPDATE company_profiles SET logo_file_id = ?, verified = FALSE, verification_status = 'pending' WHERE user_id = ?")->execute([$id, $user['id']]);
        if ($purpose === 'payment_proof') {
            $transactionId = $match[2] ?? '';
            $stmt = $pdo->prepare("SELECT id, status FROM transactions WHERE id = ? AND user_id = ? LIMIT 1");
            $stmt->execute([$transactionId, $user['id']]); $transaction = $stmt->fetch();
            if (!$transaction) api_error(404, 'TRANSACTION_NOT_FOUND', 'Transaction not found.');
            if ($transaction['status'] !== 'pending') api_error(409, 'TRANSACTION_NOT_PENDING', 'This transaction can no longer be changed.');
            $pdo->prepare("UPDATE transactions SET proof_file_id = ? WHERE id = ? AND user_id = ? AND status = 'pending'")->execute([$id, $transactionId, $user['id']]);
            json_response(['proofFileId' => $id, 'status' => 'pending'], 201);
        }
        if ($purpose === 'deliverable') {
            $applicationId = $match[3] ?? '';
            $title = trim_text($_POST['title'] ?? '');
            if (mb_strlen($title) < 2) api_error(400, 'VALIDATION_ERROR', 'Deliverable title is required.');
            $stmt = $pdo->prepare("SELECT id FROM applications WHERE id = ? AND student_id = ? AND status = 'accepted' LIMIT 1");
            $stmt->execute([$applicationId, $user['id']]);
            if (!$stmt->fetch()) api_error(404, 'APPLICATION_NOT_FOUND', 'An accepted application was not found.');
            $deliverableId = uuid_v4();
            $pdo->prepare("INSERT INTO deliverables (id, application_id, upload_id, title, status) VALUES (?, ?, ?, ?, 'submitted')")
                ->execute([$deliverableId, $applicationId, $id, $title]);
            json_response(['id' => $deliverableId, 'fileId' => $id, 'status' => 'submitted'], 201);
        }
        json_response(['fileId' => $id], 201);
    }

    json_response(['error' => ['code' => 'NOT_FOUND', 'message' => 'The requested API route was not found.']], 404);
} catch (ApiException $e) {
    json_response(['error' => ['code' => $e->apiCode, 'message' => $e->getMessage()]], $e->status);
} catch (mysqli_sql_exception $e) {
    json_response(['error' => ['code' => 'DATABASE_UNAVAILABLE', 'message' => 'The database connection failed. Check the MySQL configuration.']], 503);
} catch (Throwable $e) {
    error_log((string) $e);
    json_response(['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'An unexpected server error occurred.']], 500);
}
