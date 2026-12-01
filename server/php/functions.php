<?php

declare(strict_types=1);

function map_project(array $row): array {
    $durationWeeks = (int) $row['duration_weeks'];
    $duration = $durationWeeks % 4 === 0
        ? (int) ($durationWeeks / 4) . ' months'
        : $durationWeeks . ' weeks';
    $result = [
        'id' => (string) $row['id'],
        'title' => (string) $row['title'],
        'company' => (string) $row['company_name'],
        'companyId' => (string) $row['company_id'],
        'category' => (string) $row['category'],
        'description' => (string) $row['description'],
        'duration' => $duration,
        'durationWeeks' => $durationWeeks,
        'location' => (string) $row['location'],
        'stipend' => (string) $row['stipend'],
        'isFeatured' => (bool) $row['is_featured'],
        'status' => (string) $row['status'],
        'createdAt' => date(DATE_ATOM, strtotime($row['created_at'])),
    ];
    if (!empty($row['logo_file_id'])) $result['companyLogo'] = '/api/v1/files/' . $row['logo_file_id'];
    return $result;
}

function project_skills(MysqliConnection $pdo, string $projectId): array {
    $stmt = $pdo->prepare("SELECT s.name FROM project_skills ps JOIN skills s ON s.id = ps.skill_id WHERE ps.project_id = ? ORDER BY s.name");
    $stmt->execute([$projectId]);
    return array_column($stmt->fetchAll(), 'name');
}

function resolve_skill_id(MysqliConnection $pdo, string $name): string {
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?: ''), 0, 100);
    $normalized = mb_strtolower($name);
    $stmt = $pdo->prepare('SELECT id FROM skills WHERE normalized_name = ? LIMIT 1');
    $stmt->execute([$normalized]);
    $existing = $stmt->fetch();
    if ($existing) return (string) $existing['id'];
    $id = uuid_v4();
    try {
        $pdo->prepare('INSERT INTO skills (id, name, normalized_name) VALUES (?, ?, ?)')->execute([$id, $name, $normalized]);
        return $id;
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1062) throw $e;
        $stmt = $pdo->prepare('SELECT id FROM skills WHERE normalized_name = ? LIMIT 1');
        $stmt->execute([$normalized]);
        $raced = $stmt->fetch();
        if (!$raced) throw $e;
        return (string) $raced['id'];
    }
}

function save_project_skills(MysqliConnection $pdo, string $projectId, array $names): void {
    $pdo->prepare('DELETE FROM project_skills WHERE project_id = ?')->execute([$projectId]);
    $normalizedNames = [];
    foreach ($names as $name) {
        $name = mb_strtolower(mb_substr(trim(preg_replace('/\s+/', ' ', (string) $name) ?: ''), 0, 100));
        if ($name !== '') $normalizedNames[$name] = $name;
    }
    foreach ($normalizedNames as $name) {
        $skillId = resolve_skill_id($pdo, $name);
        $pdo->prepare('INSERT INTO project_skills (project_id, skill_id) VALUES (?, ?)')->execute([$projectId, $skillId]);
    }
}

function save_student_skills(MysqliConnection $pdo, string $userId, array $names): void {
    $pdo->prepare('DELETE FROM student_skills WHERE user_id = ?')->execute([$userId]);
    $normalizedNames = [];
    foreach ($names as $name) {
        $name = mb_strtolower(mb_substr(trim(preg_replace('/\s+/', ' ', (string) $name) ?: ''), 0, 100));
        if ($name !== '') $normalizedNames[$name] = $name;
    }
    foreach ($normalizedNames as $name) {
        $skillId = resolve_skill_id($pdo, $name);
        $pdo->prepare('INSERT INTO student_skills (user_id, skill_id) VALUES (?, ?)')->execute([$userId, $skillId]);
    }
}

function application_select(bool $company = false): string {
    $extra = $company ? ",
       CASE WHEN u.is_premium = 1 AND u.premium_until > NOW() THEN 1 ELSE 0 END AS is_priority,
       CASE WHEN (SELECT COUNT(*) FROM project_skills psc WHERE psc.project_id = a.project_id) = 0 THEN 100
            ELSE (SELECT ROUND(100 * COUNT(DISTINCT matched.skill_id) /
                 (SELECT COUNT(*) FROM project_skills required WHERE required.project_id = a.project_id))
                 FROM project_skills matched
                 JOIN student_skills student_match ON student_match.skill_id = matched.skill_id AND student_match.user_id = a.student_id
                 WHERE matched.project_id = a.project_id)
       END AS skill_match_percent" : '';
    return "
      SELECT a.id, a.project_id, p.title AS project_title, cp.company_name,
             p.company_id, a.student_id, u.name AS student_name, u.email AS student_email,
             sp.major AS student_major, sp.university AS student_university,
             sp.phone AS student_phone, a.semester, a.motivation, a.experience,
             a.portfolio_url, a.linkedin_url, a.status, a.created_at{$extra}
      FROM applications a
      JOIN projects p ON p.id = a.project_id
      LEFT JOIN company_profiles cp ON cp.user_id = p.company_id
      JOIN users u ON u.id = a.student_id
      LEFT JOIN student_profiles sp ON sp.user_id = a.student_id";
}

function map_application(MysqliConnection $pdo, array $application): array {
    $result = [
        'id' => (string) $application['id'],
        'projectId' => (string) $application['project_id'],
        'projectTitle' => (string) $application['project_title'],
        'companyName' => (string) ($application['company_name'] ?? ''),
        'companyId' => (string) $application['company_id'],
        'studentId' => (string) $application['student_id'],
        'studentName' => (string) $application['student_name'],
        'studentEmail' => (string) $application['student_email'],
        'studentMajor' => (string) ($application['student_major'] ?? ''),
        'studentUniversity' => (string) ($application['student_university'] ?? ''),
        'phone' => (string) ($application['student_phone'] ?? ''),
        'semester' => (string) $application['semester'],
        'motivation' => (string) $application['motivation'],
        'relevantExperience' => (string) $application['experience'],
        'portfolioUrl' => (string) ($application['portfolio_url'] ?? ''),
        'linkedinUrl' => (string) ($application['linkedin_url'] ?? ''),
        'status' => (string) $application['status'],
        'submittedAt' => date(DATE_ATOM, strtotime($application['created_at'])),
        'deliverables' => [],
    ];
    if (isset($application['is_priority'])) $result['isPriority'] = (bool) $application['is_priority'];
    if (isset($application['skill_match_percent']) && $application['skill_match_percent'] !== null) {
        $result['skillMatchPercent'] = (int) $application['skill_match_percent'];
    }
    $stmt = $pdo->prepare('SELECT title, status, created_at, upload_id FROM deliverables WHERE application_id = ? ORDER BY created_at ASC');
    $stmt->execute([$application['id']]);
    foreach ($stmt->fetchAll() as $deliverable) {
        $result['deliverables'][] = [
            'title' => (string) $deliverable['title'],
            'status' => (string) $deliverable['status'],
            'submittedAt' => date(DATE_ATOM, strtotime($deliverable['created_at'])),
            'fileUrl' => '/api/v1/files/' . $deliverable['upload_id'],
        ];
    }
    return $result;
}

function application_by_id(MysqliConnection $pdo, string $id): array {
    $stmt = $pdo->prepare(application_select() . ' WHERE a.id = ? LIMIT 1');
    $stmt->execute([$id]);
    $application = $stmt->fetch();
    if (!$application) api_error(404, 'APPLICATION_NOT_FOUND', 'Application not found.');
    return map_application($pdo, $application);
}

function map_transaction(array $transaction): array {
    $plans = [
        'student_premium' => 'InternSpace Student Premium',
        'company_premium' => 'InternSpace Company Premium',
    ];
    $result = [
        'id' => (string) $transaction['id'],
        'plan' => (string) $transaction['plan'],
        'planName' => $plans[$transaction['plan']] ?? (string) $transaction['plan'],
        'amount' => (float) $transaction['amount'],
        'method' => (string) $transaction['method'],
        'proofFileId' => $transaction['proof_file_id'] ?: null,
        'proofUrl' => $transaction['proof_file_id'] ? '/api/v1/files/' . $transaction['proof_file_id'] : null,
        'status' => (string) $transaction['status'],
        'createdAt' => date(DATE_ATOM, strtotime($transaction['created_at'])),
        'verifiedAt' => !empty($transaction['verified_at']) ? date(DATE_ATOM, strtotime($transaction['verified_at'])) : null,
    ];
    if (isset($transaction['user_name'])) $result['userName'] = (string) $transaction['user_name'];
    if (isset($transaction['user_email'])) $result['userEmail'] = (string) $transaction['user_email'];
    return $result;
}
