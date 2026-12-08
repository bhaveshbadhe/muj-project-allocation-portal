<?php
/**
 * MUJ Project Allocation Portal - chatbot engine.
 *
 * Works out what the user is asking (an "intent") from keywords and answers
 * from the portal's own database. Every query uses prepared statements and is
 * scoped to the logged-in user, so a student only ever sees their own
 * allocation, marks, notifications and tickets.
 *
 * A reply is an array:
 *   text        string    main answer (plain text, rendered with textContent)
 *   items       string[]  optional bullet list
 *   links       array     optional [['label' => ..., 'href' => ...]] (portal pages only)
 *   suggestions string[]  optional follow-up questions shown as buttons
 */

const CHATBOT_MAX_ITEMS = 8;

// ---------------------------------------------------------------------------
// Intent detection
// ---------------------------------------------------------------------------

/** Keyword patterns per intent. The first intent whose pattern matches wins, so order matters. */
function chatbot_intents(string $role): array
{
    $common = [
        'greeting'  => '/^(hi|hello|hey|namaste|good (morning|afternoon|evening))\b/',
        'thanks'    => '/\b(thanks|thank you|thx|great|awesome|ok thanks)\b/',
        'password'  => '/\b(password|passwd|reset|forgot)\b/',
        'domains'   => '/\b(domains?|categor(y|ies)|areas?|fields?)\b/',
    ];

    if ($role === 'faculty') {
        return [
            'greeting'      => $common['greeting'],
            'thanks'        => $common['thanks'],
            'add_project'   => '/\b(add|create|new|post)\b.*\bprojects?\b/',
            'my_students'   => '/\b(students?|allocated|team|groups?|who (chose|selected|took))\b/',
            'vacancies'     => '/\b(vacan\w*|empty|open|free|remaining|slots?|seats?|available)\b/',
            'my_projects'   => '/\b(my projects?|projects?|offered|listed)\b/',
            'feedback'      => '/\b(feedback|tickets?|complaints?|queries|issues?)\b/',
            'notices'       => '/\b(notices?|circulars?|announcements?)\b/',
            'password'      => $common['password'],
            'domains'       => $common['domains'],
            'help'          => '/\b(help|what can you|options|menu)\b/',
        ];
    }

    return [
        'greeting'      => $common['greeting'],
        'thanks'        => $common['thanks'],
        'how_apply'     => '/\b(how|steps?|process|procedure)\b.*\b(apply|select|choose|pick|register)\b|\b(apply|selection) process\b/',
        'marks'         => '/\b(marks?|scores?|grades?|results?|reviews?|evaluation)\b/',
        'guide'         => '/\b(guide|mentor|supervisor|faculty|professor|teacher)\b/',
        'team'          => '/\b(team|teammates?|group|partners?|members?|who else)\b/',
        'notifications' => '/\b(notifications?|notices?|announcements?|circulars?|updates?|news)\b/',
        'feedback'      => '/\b(feedback|tickets?|complaints?|query status|issue)\b/',
        'password'      => $common['password'],
        'my_project'    => '/\b(my|allocated|assigned|selected|status)\b.*\bprojects?\b|\b(am i|have i)\b.*\b(allocated|assigned)\b|\ballocation\b/',
        'open_projects' => '/\b(open|available|vacan\w*|free|left|remaining|list|show|which|any|find|search)\b.*\bprojects?\b|\bprojects?\b.*\b(open|available|left|in|on|about|related)\b|^projects?$/',
        'domains'       => $common['domains'],
        'help'          => '/\b(help|what can you|options|menu)\b/',
    ];
}

function chatbot_detect_intent(string $message, string $role): string
{
    $text = chatbot_normalize($message);
    foreach (chatbot_intents($role) as $intent => $pattern) {
        if (preg_match($pattern, $text)) {
            return $intent;
        }
    }
    return 'fallback';
}

function chatbot_normalize(string $message): string
{
    $text = mb_strtolower(trim($message));
    $text = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $text);
    return trim(preg_replace('/\s+/', ' ', $text));
}

// ---------------------------------------------------------------------------
// Entry point
// ---------------------------------------------------------------------------

/**
 * @param mysqli $con
 * @param string $role    'student' or 'faculty'
 * @param string $user_id registration_no for students, fid for faculty
 */
function chatbot_reply(mysqli $con, string $role, string $user_id, string $message): array
{
    $intent = chatbot_detect_intent($message, $role);

    if ($role === 'faculty') {
        $faculty = chatbot_fetch_one($con, 'SELECT fid, fname, designation FROM faculty WHERE fid = ?', [$user_id]);
        if (!$faculty) {
            return ['text' => 'I could not find your faculty record. Please log in again.'];
        }
        switch ($intent) {
            case 'greeting':    return chatbot_greeting($faculty['fname'], 'faculty');
            case 'thanks':      return chatbot_thanks('faculty');
            case 'my_projects': return faculty_my_projects($con, $user_id);
            case 'vacancies':   return faculty_my_projects($con, $user_id, true);
            case 'my_students': return faculty_my_students($con, $user_id);
            case 'feedback':    return faculty_feedback($con, $user_id);
            case 'notices':     return faculty_notices($con, $user_id);
            case 'add_project': return [
                'text'  => 'Open "Add Project", fill in the title, description, type, domain, semester and the maximum number of students, then submit. Students in that semester can then select it.',
                'links' => [['label' => 'Add Project', 'href' => '../faculty/faculty_addproject.php']],
            ];
            case 'password':    return [
                'text'  => 'You can change your password from the Change Password page.',
                'links' => [['label' => 'Change Password', 'href' => '../faculty/faculty_changepassword.php']],
            ];
            case 'domains':     return chatbot_domains($con, 'faculty');
            case 'help':        return chatbot_help('faculty');
            default:            return chatbot_fallback('faculty');
        }
    }

    $student = chatbot_fetch_one($con, 'SELECT registration_no, name, semester, section, year FROM student WHERE registration_no = ?', [$user_id]);
    if (!$student) {
        return ['text' => 'I could not find your student record. Please log in again.'];
    }
    switch ($intent) {
        case 'greeting':      return chatbot_greeting($student['name'], 'student');
        case 'thanks':        return chatbot_thanks('student');
        case 'open_projects': return student_open_projects($con, $student, $message);
        case 'my_project':    return student_my_project($con, $student);
        case 'guide':         return student_guide($con, $student);
        case 'team':          return student_team($con, $student);
        case 'marks':         return student_marks($con, $student);
        case 'notifications': return student_notifications($con, $student);
        case 'feedback':      return student_feedback($con, $student);
        case 'how_apply':     return student_how_apply($con, $student);
        case 'password':      return [
            'text'  => 'You can change your password from the Change Password page. If you have forgotten it, use "Forgot password" on the login page.',
            'links' => [['label' => 'Change Password', 'href' => '../student/changepassword.php']],
        ];
        case 'domains':       return chatbot_domains($con, 'student');
        case 'help':          return chatbot_help('student');
        default:              return chatbot_fallback('student');
    }
}

// ---------------------------------------------------------------------------
// Student answers
// ---------------------------------------------------------------------------

/** The student's allocated project with guide details, or null. */
function student_allocation(mysqli $con, string $registration_no): ?array
{
    return chatbot_fetch_one(
        $con,
        'SELECT ap.p_id, p.pname, p.pdesc, p.project_type, p.project_domain_type, p.semester,
                f.fname, f.email, f.designation, f.specialization
           FROM allocated_project ap
           JOIN project p ON p.p_id = ap.p_id
      LEFT JOIN faculty f ON f.fid = p.fid
          WHERE ap.registration_no = ?
       ORDER BY ap.id DESC
          LIMIT 1',
        [$registration_no]
    );
}

function student_open_projects(mysqli $con, array $student, string $message): array
{
    $semester = (string) $student['semester'];
    [$domain, $keywords] = chatbot_extract_topic($con, $message);

    $sql = 'SELECT p.pname, p.project_domain_type, p.project_type, p.max_student, f.fname,
                   COALESCE(a.taken, 0) AS taken
              FROM project p
         LEFT JOIN faculty f ON f.fid = p.fid
         LEFT JOIN (SELECT p_id, COUNT(*) AS taken FROM allocated_project GROUP BY p_id) a ON a.p_id = p.p_id
             WHERE p.semester = ? AND COALESCE(a.taken, 0) < p.max_student';
    $params = [$semester];
    if ($domain !== null) {
        $sql .= ' AND LOWER(p.project_domain_type) = ?';
        $params[] = $domain;
    }
    foreach ($keywords as $word) {
        $sql .= ' AND (LOWER(p.pname) LIKE ? OR LOWER(p.pdesc) LIKE ?)';
        $like = '%' . chatbot_escape_like($word) . '%';
        $params[] = $like;
        $params[] = $like;
    }
    $sql .= ' ORDER BY p.project_domain_type, p.pname';
    $rows = chatbot_fetch_all($con, $sql, $params);

    $topic = $domain ?? implode(' ', $keywords);
    $prefix = '';
    $allocation = student_allocation($con, $student['registration_no']);
    if ($allocation) {
        $prefix = "You are already allocated to \"{$allocation['pname']}\", and a selection cannot be changed. ";
    }

    if (!$rows) {
        // Distinguish "nothing matches" from "everything that matches is full".
        $full_sql = str_replace('AND COALESCE(a.taken, 0) < p.max_student', 'AND COALESCE(a.taken, 0) >= p.max_student', $sql);
        $full = count(chatbot_fetch_all($con, $full_sql, $params));
        $match = $topic !== '' ? " matching \"{$topic}\"" : '';
        $text = $full > 0
            ? ($full === 1
                ? "{$prefix}The only semester {$semester} project{$match} is already full."
                : "{$prefix}All {$full} semester {$semester} projects{$match} are already full.")
            : ($topic !== ''
                ? "{$prefix}I found no semester {$semester} projects matching \"{$topic}\"."
                : "{$prefix}There are no projects for semester {$semester} yet.");
        return [
            'text'        => $text,
            'suggestions' => $topic !== '' ? ['Show all open projects', 'Which domains are there?'] : ['Show my notifications'],
        ];
    }

    $items = [];
    foreach (array_slice($rows, 0, CHATBOT_MAX_ITEMS) as $r) {
        $left = (int) $r['max_student'] - (int) $r['taken'];
        $guide = $r['fname'] ? " - {$r['fname']}" : '';
        $items[] = "{$r['pname']} ({$r['project_domain_type']}, {$r['project_type']}){$guide} - {$left} of {$r['max_student']} seats left";
    }
    $count = count($rows);
    $scope = $topic !== '' ? " matching \"{$topic}\"" : '';
    $text = "{$prefix}{$count} open semester {$semester} project" . ($count === 1 ? '' : 's') . "{$scope}"
          . ($count > CHATBOT_MAX_ITEMS ? '. Here are the first ' . CHATBOT_MAX_ITEMS . ':' : ':');

    return [
        'text'        => $text,
        'items'       => $items,
        'links'       => $allocation ? [] : [['label' => 'Go to List of Projects', 'href' => '../student/listofproject.php']],
        'suggestions' => $allocation ? ['Who is my guide?'] : ['How do I apply?', 'Which domains are there?'],
    ];
}

function student_my_project(mysqli $con, array $student): array
{
    $a = student_allocation($con, $student['registration_no']);
    if (!$a) {
        return [
            'text'        => "You have not selected a project yet. Semester {$student['semester']} projects with open seats are on the List of Projects page.",
            'links'       => [['label' => 'List of Projects', 'href' => '../student/listofproject.php']],
            'suggestions' => ['Show open projects', 'How do I apply?'],
        ];
    }
    $items = [
        "Project: {$a['pname']}",
        "Domain: {$a['project_domain_type']} ({$a['project_type']})",
        'Guide: ' . ($a['fname'] ?: 'not assigned yet'),
    ];
    if (trim((string) $a['pdesc']) !== '' && trim((string) $a['pdesc']) !== '...') {
        $items[] = "Description: {$a['pdesc']}";
    }
    return [
        'text'        => 'Here is your allocation:',
        'items'       => $items,
        'suggestions' => ['Who is in my team?', 'Show my marks'],
    ];
}

function student_guide(mysqli $con, array $student): array
{
    $a = student_allocation($con, $student['registration_no']);
    if (!$a) {
        return [
            'text'        => 'You will get a guide once you select a project. Each project lists its faculty guide.',
            'suggestions' => ['Show open projects'],
        ];
    }
    if (!$a['fname']) {
        return ['text' => "Your project \"{$a['pname']}\" does not have a guide on record yet."];
    }
    $items = ["Name: {$a['fname']}"];
    if ($a['designation'])    { $items[] = "Designation: {$a['designation']}"; }
    if ($a['specialization']) { $items[] = "Specialization: {$a['specialization']}"; }
    if ($a['email'])          { $items[] = "Email: {$a['email']}"; }
    return [
        'text'        => "Your guide for \"{$a['pname']}\":",
        'items'       => $items,
        'suggestions' => ['Who is in my team?', 'Show my notifications'],
    ];
}

function student_team(mysqli $con, array $student): array
{
    $a = student_allocation($con, $student['registration_no']);
    if (!$a) {
        return ['text' => 'You are not in a team yet. Your team is everyone who selects the same project.', 'suggestions' => ['Show open projects']];
    }
    $rows = chatbot_fetch_all(
        $con,
        'SELECT s.name, s.registration_no, s.email
           FROM allocated_project ap
           JOIN student s ON s.registration_no = ap.registration_no
          WHERE ap.p_id = ? AND ap.registration_no <> ?
       ORDER BY s.name',
        [$a['p_id'], $student['registration_no']]
    );
    if (!$rows) {
        return ['text' => "Nobody else has joined \"{$a['pname']}\" yet."];
    }
    $items = array_map(fn ($r) => "{$r['name']} ({$r['registration_no']}) - {$r['email']}", $rows);
    return ['text' => "Your teammates on \"{$a['pname']}\":", 'items' => $items];
}

function student_marks(mysqli $con, array $student): array
{
    $rows = chatbot_fetch_all(
        $con,
        'SELECT project_title, `1_project_review` AS r1, `2_project_review` AS r2, `3_project_review` AS r3, total
           FROM add_project_mark WHERE student_enrollment = ?',
        [$student['registration_no']]
    );
    if (!$rows) {
        return [
            'text'  => 'No marks have been entered for you yet. They appear here after your reviews are graded.',
            'links' => [['label' => 'Result page', 'href' => '../student/result.php']],
        ];
    }
    $items = [];
    foreach ($rows as $r) {
        $items[] = "{$r['project_title']}: review 1 {$r['r1']}, review 2 {$r['r2']}, review 3 {$r['r3']} - total {$r['total']}";
    }
    return ['text' => 'Your project marks:', 'items' => $items, 'links' => [['label' => 'Result page', 'href' => '../student/result.php']]];
}

function student_notifications(mysqli $con, array $student): array
{
    $personal = chatbot_fetch_all(
        $con,
        'SELECT message, `datetime` FROM notifications WHERE registration_no = ? ORDER BY `datetime` DESC LIMIT 5',
        [$student['registration_no']]
    );
    $notices = chatbot_fetch_all(
        $con,
        'SELECT title, notice_date FROM circular_notices WHERE semester = ? ORDER BY notice_date DESC LIMIT 3',
        [(string) $student['semester']]
    );
    if (!$personal && !$notices) {
        return ['text' => 'You have no notifications or circulars right now.'];
    }
    $items = [];
    foreach ($personal as $n) {
        $items[] = chatbot_date($n['datetime']) . ': ' . chatbot_truncate($n['message']);
    }
    foreach ($notices as $n) {
        $items[] = 'Circular, ' . chatbot_date($n['notice_date']) . ': ' . chatbot_truncate($n['title']);
    }
    return [
        'text'  => 'Your latest updates:',
        'items' => $items,
        'links' => [['label' => 'All notifications', 'href' => '../student/student_notification.php']],
    ];
}

function student_feedback(mysqli $con, array $student): array
{
    $rows = chatbot_fetch_all(
        $con,
        'SELECT ticket_id, status, submitted_at FROM feedback WHERE registration_no = ? ORDER BY submitted_at DESC LIMIT 5',
        [$student['registration_no']]
    );
    $link = [['label' => 'Feedback page', 'href' => '../student/studentfeedback.php']];
    if (!$rows) {
        return ['text' => 'You have not raised any feedback tickets. You can raise one from the Feedback page.', 'links' => $link];
    }
    $items = array_map(
        fn ($r) => "Ticket {$r['ticket_id']} (" . chatbot_date($r['submitted_at']) . '): ' . (trim((string) $r['status']) !== '' ? $r['status'] : 'Pending'),
        $rows
    );
    return ['text' => 'Your recent feedback tickets:', 'items' => $items, 'links' => $link];
}

function student_how_apply(mysqli $con, array $student): array
{
    if ($a = student_allocation($con, $student['registration_no'])) {
        return [
            'text'        => "You have already selected \"{$a['pname']}\". Selections are final, so contact your guide or the admin if something is wrong.",
            'suggestions' => ['Who is my guide?'],
        ];
    }
    return [
        'text'  => 'To choose a project:',
        'items' => [
            'Open List of Projects from the sidebar.',
            "Only semester {$student['semester']} projects with free seats can be chosen.",
            'Pick a project and press Confirm.',
            'Choose carefully: once confirmed, your selection cannot be changed.',
        ],
        'links'       => [['label' => 'List of Projects', 'href' => '../student/listofproject.php']],
        'suggestions' => ['Show open projects'],
    ];
}

// ---------------------------------------------------------------------------
// Faculty answers
// ---------------------------------------------------------------------------

function faculty_my_projects(mysqli $con, string $fid, bool $open_only = false): array
{
    $rows = chatbot_fetch_all(
        $con,
        'SELECT p.pname, p.semester, p.project_domain_type, p.max_student, COALESCE(a.taken, 0) AS taken
           FROM project p
      LEFT JOIN (SELECT p_id, COUNT(*) AS taken FROM allocated_project GROUP BY p_id) a ON a.p_id = p.p_id
          WHERE p.fid = ?
       ORDER BY p.semester, p.pname',
        [$fid]
    );
    if ($open_only) {
        $rows = array_values(array_filter($rows, fn ($r) => (int) $r['taken'] < (int) $r['max_student']));
    }
    if (!$rows) {
        return [
            'text'  => $open_only ? 'All of your projects are full.' : 'You have not added any projects yet.',
            'links' => [['label' => 'Add Project', 'href' => '../faculty/faculty_addproject.php']],
        ];
    }
    $items = [];
    foreach (array_slice($rows, 0, CHATBOT_MAX_ITEMS) as $r) {
        $items[] = "{$r['pname']} (sem {$r['semester']}, {$r['project_domain_type']}) - {$r['taken']}/{$r['max_student']} students";
    }
    $n = count($rows);
    return [
        'text'        => ($open_only ? "{$n} of your projects still have seats" : "You have {$n} project" . ($n === 1 ? '' : 's'))
                         . ($n > CHATBOT_MAX_ITEMS ? '. First ' . CHATBOT_MAX_ITEMS . ':' : ':'),
        'items'       => $items,
        'suggestions' => ['Which students are allocated to me?'],
    ];
}

function faculty_my_students(mysqli $con, string $fid): array
{
    $rows = chatbot_fetch_all(
        $con,
        'SELECT p.pname, s.name, s.registration_no, s.section
           FROM allocated_project ap
           JOIN project p ON p.p_id = ap.p_id
           JOIN student s ON s.registration_no = ap.registration_no
          WHERE p.fid = ?
       ORDER BY p.pname, s.name',
        [$fid]
    );
    $link = [['label' => 'Allocated projects', 'href' => '../faculty/listofallocated_project.php']];
    if (!$rows) {
        return ['text' => 'No students have selected your projects yet.', 'links' => $link];
    }
    $items = [];
    foreach (array_slice($rows, 0, CHATBOT_MAX_ITEMS * 2) as $r) {
        $items[] = "{$r['pname']}: {$r['name']} ({$r['registration_no']}, section {$r['section']})";
    }
    $n = count($rows);
    return [
        'text'  => "{$n} student" . ($n === 1 ? ' has' : 's have') . ' selected your projects'
                   . ($n > CHATBOT_MAX_ITEMS * 2 ? '. First ' . (CHATBOT_MAX_ITEMS * 2) . ':' : ':'),
        'items' => $items,
        'links' => $link,
    ];
}

function faculty_feedback(mysqli $con, string $fid): array
{
    $rows = chatbot_fetch_all(
        $con,
        "SELECT ticket_id, status, submitted_at FROM feedback WHERE fid = ? ORDER BY submitted_at DESC LIMIT 5",
        [$fid]
    );
    $link = [['label' => 'Feedback page', 'href' => '../faculty/faculty_feedback.php']];
    if (!$rows) {
        return ['text' => 'You have no feedback tickets.', 'links' => $link];
    }
    $items = array_map(
        fn ($r) => "Ticket {$r['ticket_id']} (" . chatbot_date($r['submitted_at']) . '): ' . (trim((string) $r['status']) !== '' ? $r['status'] : 'Pending'),
        $rows
    );
    return ['text' => 'Your recent feedback tickets:', 'items' => $items, 'links' => $link];
}

function faculty_notices(mysqli $con, string $fid): array
{
    $rows = chatbot_fetch_all(
        $con,
        'SELECT title, notice_date, semester FROM circular_notices WHERE fid = ? ORDER BY notice_date DESC LIMIT 5',
        [$fid]
    );
    $link = [['label' => 'Notices', 'href' => '../faculty/faculty_notice.php']];
    if (!$rows) {
        return ['text' => 'You have not posted any notices yet.', 'links' => $link];
    }
    $items = array_map(fn ($r) => chatbot_date($r['notice_date']) . " (sem {$r['semester']}): " . chatbot_truncate($r['title']), $rows);
    return ['text' => 'Your latest notices:', 'items' => $items, 'links' => $link];
}

// ---------------------------------------------------------------------------
// Shared answers
// ---------------------------------------------------------------------------

function chatbot_domains(mysqli $con, string $role): array
{
    $domains = chatbot_domain_list($con);
    if (!$domains) {
        return ['text' => 'No project domains have been set up yet.'];
    }
    $reply = ['text' => 'Project domains: ' . implode(', ', $domains) . '.'];
    if ($role === 'student') {
        $reply['suggestions'] = array_map(fn ($d) => "Open projects in {$d}", array_slice($domains, 0, 3));
    }
    return $reply;
}

function chatbot_greeting(string $name, string $role): array
{
    $first = explode(' ', trim(preg_replace('/^(dr|prof|mr|ms|mrs)\.?\s+/i', '', $name)))[0] ?? '';
    $first = $first !== '' ? ' ' . mb_convert_case($first, MB_CASE_TITLE) : '';
    return ['text' => "Hi{$first}! What can I help you with?", 'suggestions' => chatbot_starters($role)];
}

function chatbot_thanks(string $role): array
{
    return ['text' => 'Happy to help. Anything else?', 'suggestions' => chatbot_starters($role)];
}

function chatbot_help(string $role): array
{
    $items = $role === 'faculty'
        ? ['Your projects and how many seats are filled', 'Projects that still have seats', 'Students allocated to you', 'Your feedback tickets and notices', 'How to add a project']
        : ['Open projects, optionally by domain or topic ("open IoT projects")', 'Your allocated project, guide and teammates', 'Your review marks', 'Your notifications and circulars', 'Your feedback tickets', 'How to apply for a project'];
    return ['text' => 'I can answer questions about:', 'items' => $items, 'suggestions' => chatbot_starters($role)];
}

function chatbot_fallback(string $role): array
{
    return [
        'text'        => "Sorry, I didn't understand that. Try one of these, or type \"help\" to see everything I can answer.",
        'suggestions' => chatbot_starters($role),
    ];
}

function chatbot_starters(string $role): array
{
    return $role === 'faculty'
        ? ['Show my projects', 'Which students are allocated to me?', 'Any open seats?', 'My feedback tickets']
        : ['Show open projects', 'What is my project?', 'Who is my guide?', 'Show my marks'];
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/** Distinct project domains, lower-cased. */
function chatbot_domain_list(mysqli $con): array
{
    $rows = chatbot_fetch_all(
        $con,
        'SELECT LOWER(TRIM(project_domain_type)) AS d FROM admin_add_contain
          UNION SELECT LOWER(TRIM(project_domain_type)) FROM project ORDER BY d',
        []
    );
    return array_values(array_filter(array_column($rows, 'd'), fn ($d) => $d !== ''));
}

/**
 * Split a project question into a known domain and free-text keywords, e.g.
 * "open iot projects about agriculture" -> ['iot', ['agriculture']].
 */
function chatbot_extract_topic(mysqli $con, string $message): array
{
    $text = ' ' . chatbot_normalize($message) . ' ';
    $domain = null;
    foreach (chatbot_domain_list($con) as $d) {
        if (strpos($text, ' ' . $d . ' ') !== false) {
            $domain = $d;
            $text = str_replace(' ' . $d . ' ', ' ', $text);
            break;
        }
    }
    $stop = ['show', 'list', 'find', 'search', 'any', 'all', 'open', 'available', 'vacant', 'free', 'left', 'remaining',
             'project', 'projects', 'in', 'on', 'about', 'related', 'to', 'for', 'the', 'a', 'an', 'of', 'with', 'me',
             'which', 'what', 'are', 'is', 'there', 'please', 'pls', 'can', 'you', 'i', 'get', 'see', 'give', 'domain',
             'domains', 'seats', 'seat', 'still', 'have', 'has', 'some', 'my', 'semester', 'sem', 'and', 'or', 'do'];
    $words = array_filter(explode(' ', trim($text)), fn ($w) => $w !== '' && !in_array($w, $stop, true) && mb_strlen($w) > 1);
    return [$domain, array_slice(array_values(array_unique($words)), 0, 3)];
}

function chatbot_escape_like(string $s): string
{
    return addcslashes($s, '%_\\');
}

function chatbot_date(?string $value): string
{
    $ts = $value ? strtotime($value) : false;
    return $ts ? date('d M Y', $ts) : 'undated';
}

function chatbot_truncate(string $s, int $len = 120): string
{
    $s = trim(preg_replace('/\s+/', ' ', strip_tags($s)));
    return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1) . '…' : $s;
}

function chatbot_fetch_all(mysqli $con, string $sql, array $params): array
{
    $stmt = $con->prepare($sql);
    if ($params) {
        $stmt->bind_param(str_repeat('s', count($params)), ...array_map('strval', $params));
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function chatbot_fetch_one(mysqli $con, string $sql, array $params): ?array
{
    return chatbot_fetch_all($con, $sql, $params)[0] ?? null;
}
