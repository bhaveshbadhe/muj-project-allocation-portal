<?php
/**
 * Floating chat assistant. Include from a logged-in page footer after setting
 * $chatbot_role to 'student' or 'faculty':
 *
 *     <?php $chatbot_role = 'student'; include('../chatbot/chatbot_widget.php'); ?>
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$chatbot_role = ($chatbot_role ?? 'student') === 'faculty' ? 'faculty' : 'student';
if (empty($_SESSION['chatbot_csrf'])) {
    $_SESSION['chatbot_csrf'] = bin2hex(random_bytes(32));
}
?>
<link rel="stylesheet" href="../chatbot/chatbot.css">
<div id="mujbot"
     data-role="<?= htmlspecialchars($chatbot_role, ENT_QUOTES) ?>"
     data-csrf="<?= htmlspecialchars($_SESSION['chatbot_csrf'], ENT_QUOTES) ?>"
     data-endpoint="../chatbot/chatbot_api.php">
    <button type="button" class="mujbot-toggle" aria-controls="mujbot-panel" aria-expanded="false" aria-label="Open project assistant">
        <svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2zm3 6a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm5 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm5 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></svg>
    </button>
    <section id="mujbot-panel" class="mujbot-panel" role="dialog" aria-label="Project assistant" hidden>
        <header class="mujbot-header">
            <div>
                <strong>Project Assistant</strong>
                <span>Answers from the portal's live data</span>
            </div>
            <button type="button" class="mujbot-close" aria-label="Close assistant">&times;</button>
        </header>
        <div class="mujbot-log" role="log" aria-live="polite"></div>
        <form class="mujbot-form" autocomplete="off">
            <input type="text" name="message" maxlength="300" placeholder="<?= $chatbot_role === 'faculty' ? 'Ask about your projects, students…' : 'Ask about projects, guide, marks…' ?>" aria-label="Your question" required>
            <button type="submit" aria-label="Send">
                <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M2 21l21-9L2 3v7l15 2-15 2z"/></svg>
            </button>
        </form>
    </section>
</div>
<script src="../chatbot/chatbot.js" defer></script>
