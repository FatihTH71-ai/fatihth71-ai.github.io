INSERT INTO student_profiles (user_id, university, major, nim, phone)
SELECT u.id, 'Not provided', 'Not provided', NULL, ''
FROM users u
LEFT JOIN student_profiles sp ON sp.user_id = u.id
WHERE u.role = 'student' AND sp.user_id IS NULL;
