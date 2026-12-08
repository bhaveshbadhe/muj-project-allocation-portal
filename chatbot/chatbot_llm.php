<?php
/**
 * Cloud LLM fallback for the Project Assistant.
 *
 * Used when MujNet is not confident, or decides the question is outside the
 * topics it was trained on. The LLM gets the question plus *this user's own*
 * portal data and is told to answer only from that data and only about the
 * portal. Supports Google Gemini and Anthropic Claude; configure in
 * chatbot/chatbot_config.php (copy chatbot_config.example.php).
 */

/** Settings from chatbot_config.php, falling back to environment variables. */
function chatbot_llm_config(): array
{
    static $config = null;
    if ($config !== null) { return $config; }
    $file = __DIR__ . '/chatbot_config.php';
    $fromFile = is_file($file) ? (require $file) : [];
    $config = array_merge([
        'provider'   => getenv('CHATBOT_LLM_PROVIDER') ?: '',     // 'gemini' or 'anthropic'; empty disables the LLM
        'api_key'    => getenv('CHATBOT_LLM_API_KEY') ?: '',
        'model'      => getenv('CHATBOT_LLM_MODEL') ?: '',
        'base_url'   => getenv('CHATBOT_LLM_BASE_URL') ?: '',
        'timeout'    => 20,
        'max_tokens' => 400,
    ], is_array($fromFile) ? $fromFile : []);
    return $config;
}

function chatbot_llm_enabled(): bool
{
    $c = chatbot_llm_config();
    return in_array($c['provider'], ['gemini', 'anthropic'], true) && $c['api_key'] !== '' && $c['model'] !== '';
}

/**
 * Ask the LLM. Returns a reply array, or null if the LLM is disabled or the call failed
 * (the caller then falls back to the model's best guess).
 *
 * @param array $history previous turns [['from' => 'user'|'bot', 'text' => ...], ...] from this chat
 */
function chatbot_llm_reply(mysqli $con, string $role, string $user_id, string $message, array $history = []): ?array
{
    if (!chatbot_llm_enabled()) { return null; }
    $context = $role === 'faculty' ? chatbot_llm_faculty_context($con, $user_id) : chatbot_llm_student_context($con, $user_id);
    if ($context === null) { return null; }

    $system = chatbot_llm_system_prompt($role) . "\n\nPORTAL DATA FOR THIS USER (JSON):\n"
            . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // Recent turns give the LLM enough context for follow-ups like "and his email?".
    $turns = [];
    foreach (array_slice($history, -6) as $h) {
        $text = mb_substr(trim((string) ($h['text'] ?? '')), 0, 400);
        if ($text === '') { continue; }
        $turns[] = ['role' => ($h['from'] ?? '') === 'user' ? 'user' : 'assistant', 'text' => $text];
    }
    $turns[] = ['role' => 'user', 'text' => $message];
    // Both APIs need the conversation to start with the user and alternate roles.
    while ($turns && $turns[0]['role'] !== 'user') { array_shift($turns); }
    $merged = [];
    foreach ($turns as $t) {
        if ($merged && end($merged)['role'] === $t['role']) { $merged[count($merged) - 1]['text'] .= "\n" . $t['text']; }
        else { $merged[] = $t; }
    }

    $text = chatbot_llm_call($system, $merged);
    if ($text === null) { return null; }
    return ['text' => chatbot_llm_clean($text)];
}

function chatbot_llm_system_prompt(string $role): string
{
    $who = $role === 'faculty' ? 'a faculty member' : 'a student';
    return <<<PROMPT
You are "Project Assistant", the help chatbot of the MUJ Project Allocation Portal at Manipal University Jaipur. You are talking to {$who} who is logged in.

Rules:
- Answer only questions about this portal: projects, allocation, guides, teams, review marks, notices, feedback tickets and how to use the portal.
- Use only the PORTAL DATA and PORTAL FACTS below. Never invent projects, names, marks, dates or rules. If the data does not contain the answer, say so plainly and suggest who to ask (their guide, or the portal admin).
- For anything unrelated to the portal (general knowledge, coding, homework, news, other university services), politely say you can only help with the project allocation portal.
- Do not judge or rank faculty or students, and do not promise changes to marks, deadlines or allocations.
- Be brief: at most 120 words, plain text, no markdown tables or headings. Short "- " bullet lines are fine.
- Reply in the user's language style (English or Hinglish).

PORTAL FACTS:
- Students choose one project for their semester on the "List of Projects" page and press Confirm. The choice is final and cannot be changed by the student.
- A project can be chosen only while it has free seats (max students minus students already allocated).
- Teammates are the other students who chose the same project. The guide is the faculty member who posted the project.
- Marks come from three project reviews; the total is their sum. They appear on the Result page once entered.
- Feedback tickets are raised on the Feedback page and show Pending until marked Solved.
- Passwords can be changed on the Change Password page; "Forgot password" is on the login page.
- Faculty add projects on "Add Project", post notices on the Notice page and see allocated students on "Allocated projects".
PROMPT;
}

/** Everything a student may know about themselves, plus open projects for their semester. */
function chatbot_llm_student_context(mysqli $con, string $reg): ?array
{
    $s = chatbot_fetch_one($con, 'SELECT name, semester, section, year FROM student WHERE registration_no = ?', [$reg]);
    if (!$s) { return null; }
    $alloc = student_allocation($con, $reg);
    $ctx = [
        'today'   => date('Y-m-d'),
        'student' => ['name' => $s['name'], 'semester' => $s['semester'], 'section' => $s['section'], 'year' => $s['year']],
        'allocated_project' => $alloc ? [
            'title' => $alloc['pname'], 'description' => $alloc['pdesc'], 'domain' => $alloc['project_domain_type'],
            'type' => $alloc['project_type'],
            'guide' => $alloc['fname'] ? ['name' => $alloc['fname'], 'designation' => $alloc['designation'], 'email' => $alloc['email']] : null,
        ] : null,
    ];
    if ($alloc) {
        $ctx['teammates'] = array_column(chatbot_fetch_all(
            $con,
            'SELECT s.name FROM allocated_project ap JOIN student s ON s.registration_no = ap.registration_no WHERE ap.p_id = ? AND ap.registration_no <> ?',
            [$alloc['p_id'], $reg]
        ), 'name');
    }
    $ctx['marks'] = chatbot_fetch_all($con,
        'SELECT project_title, `1_project_review` AS review_1, `2_project_review` AS review_2, `3_project_review` AS review_3, total FROM add_project_mark WHERE student_enrollment = ?', [$reg]);
    $ctx['notifications'] = chatbot_fetch_all($con,
        'SELECT message, `datetime` AS sent_at FROM notifications WHERE registration_no = ? ORDER BY `datetime` DESC LIMIT 5', [$reg]);
    $ctx['circulars'] = chatbot_fetch_all($con,
        'SELECT title, description, notice_date FROM circular_notices WHERE semester = ? ORDER BY notice_date DESC LIMIT 3', [(string) $s['semester']]);
    $ctx['feedback_tickets'] = array_map(
        fn ($t) => ['ticket_id' => $t['ticket_id'], 'submitted_at' => $t['submitted_at'], 'status' => trim((string) $t['status']) !== '' ? $t['status'] : 'Pending'],
        chatbot_fetch_all($con, 'SELECT ticket_id, submitted_at, status FROM feedback WHERE registration_no = ? ORDER BY submitted_at DESC LIMIT 5', [$reg])
    );
    $ctx['open_projects_this_semester'] = array_map(
        fn ($p) => ['title' => $p['pname'], 'domain' => $p['project_domain_type'], 'type' => $p['project_type'], 'guide' => $p['fname'],
                    'description' => mb_substr((string) $p['pdesc'], 0, 160), 'seats_left' => (int) $p['max_student'] - (int) $p['taken']],
        chatbot_fetch_all($con,
            'SELECT p.pname, p.pdesc, p.project_domain_type, p.project_type, p.max_student, f.fname, COALESCE(a.taken, 0) AS taken
               FROM project p LEFT JOIN faculty f ON f.fid = p.fid
          LEFT JOIN (SELECT p_id, COUNT(*) AS taken FROM allocated_project GROUP BY p_id) a ON a.p_id = p.p_id
              WHERE p.semester = ? AND COALESCE(a.taken, 0) < p.max_student ORDER BY p.pname LIMIT 40',
            [(string) $s['semester']])
    );
    $ctx['domains'] = chatbot_domain_list($con);
    return $ctx;
}

/** A faculty member's own projects, allocated students, notices and tickets. */
function chatbot_llm_faculty_context(mysqli $con, string $fid): ?array
{
    $f = chatbot_fetch_one($con, 'SELECT fname, designation, specialization FROM faculty WHERE fid = ?', [$fid]);
    if (!$f) { return null; }
    return [
        'today'   => date('Y-m-d'),
        'faculty' => $f,
        'my_projects' => chatbot_fetch_all($con,
            'SELECT p.pname AS title, p.semester, p.project_domain_type AS domain, p.project_type AS type, p.max_student, COALESCE(a.taken, 0) AS students_allocated
               FROM project p LEFT JOIN (SELECT p_id, COUNT(*) AS taken FROM allocated_project GROUP BY p_id) a ON a.p_id = p.p_id
              WHERE p.fid = ? ORDER BY p.semester, p.pname LIMIT 40', [$fid]),
        'allocated_students' => chatbot_fetch_all($con,
            'SELECT p.pname AS project, s.name, s.registration_no, s.section, s.semester
               FROM allocated_project ap JOIN project p ON p.p_id = ap.p_id JOIN student s ON s.registration_no = ap.registration_no
              WHERE p.fid = ? ORDER BY p.pname, s.name LIMIT 80', [$fid]),
        'my_notices' => chatbot_fetch_all($con,
            'SELECT title, notice_date, semester FROM circular_notices WHERE fid = ? ORDER BY notice_date DESC LIMIT 5', [$fid]),
        'my_feedback_tickets' => chatbot_fetch_all($con,
            "SELECT ticket_id, submitted_at, IF(TRIM(status) = '', 'Pending', status) AS status FROM feedback WHERE fid = ? ORDER BY submitted_at DESC LIMIT 5", [$fid]),
        'domains' => chatbot_domain_list($con),
    ];
}

/** Send the request to the configured provider and return the reply text, or null on any failure. */
function chatbot_llm_call(string $system, array $turns): ?string
{
    $c = chatbot_llm_config();
    if ($c['provider'] === 'anthropic') {
        $url = rtrim($c['base_url'] ?: 'https://api.anthropic.com', '/') . '/v1/messages';
        $headers = ['content-type: application/json', 'x-api-key: ' . $c['api_key'], 'anthropic-version: 2023-06-01'];
        $body = [
            'model' => $c['model'], 'max_tokens' => (int) $c['max_tokens'], 'system' => $system,
            'messages' => array_map(fn ($t) => ['role' => $t['role'], 'content' => $t['text']], $turns),
        ];
        $extract = function (array $r): ?string {
            $parts = array_filter($r['content'] ?? [], fn ($p) => ($p['type'] ?? '') === 'text');
            $text = implode("\n", array_column($parts, 'text'));
            return $text !== '' ? $text : null;
        };
    } else { // gemini
        $url = rtrim($c['base_url'] ?: 'https://generativelanguage.googleapis.com', '/')
             . '/v1beta/models/' . rawurlencode($c['model']) . ':generateContent';
        $headers = ['content-type: application/json', 'x-goog-api-key: ' . $c['api_key']];
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => array_map(fn ($t) => ['role' => $t['role'] === 'assistant' ? 'model' : 'user', 'parts' => [['text' => $t['text']]]], $turns),
            'generationConfig' => ['maxOutputTokens' => (int) $c['max_tokens'], 'temperature' => 0.2],
        ];
        $extract = function (array $r): ?string {
            $parts = $r['candidates'][0]['content']['parts'] ?? [];
            $text = implode("\n", array_filter(array_column($parts, 'text'), 'strlen'));
            return $text !== '' ? $text : null;
        };
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => (int) $c['timeout'],
    ]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $status < 200 || $status >= 300) {
        error_log("Chatbot LLM call failed ({$c['provider']}): HTTP {$status} {$err} " . mb_substr((string) $raw, 0, 300));
        return null;
    }
    $json = json_decode($raw, true);
    return is_array($json) ? $extract($json) : null;
}

/** Strip markdown the widget doesn't render and cap the length. */
function chatbot_llm_clean(string $text): string
{
    $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
    $text = preg_replace('/^#+\s*/m', '', $text);
    $text = preg_replace('/^\s*[\*•]\s+/m', '- ', $text);
    $text = trim($text);
    return mb_strlen($text) > 1200 ? mb_substr($text, 0, 1199) . '…' : $text;
}
