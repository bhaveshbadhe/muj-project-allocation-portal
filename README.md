# muj-project-allocation-portal
MUJ Project Allocation Portal 🎓📌
The MUJ Project Allocation Portal is a web-based system designed to streamline student project assignments at Manipal University Jaipur (MUJ). It enables faculty to manage projects efficiently and allows students to explore and apply for available projects.

Features:
✅ Student & Faculty Dashboards – Easy project management for both students and faculty
✅ Project Listings – Faculty can create and list projects, students can apply
✅ Allocation System – Faculty can review applications and assign projects
✅ Approval Workflow – Ensures a smooth project selection and approval process
✅ User Authentication – Secure login for students and faculty

Tech Stack:
🔹 Frontend: HTML, CSS, Bootstrap, Javascript
🔹 Backend: PHP (Core PHP)
🔹 Database: MySQL
🔹 Server: XAMPP (Local Development)

This portal simplifies project allocation, enhances transparency, and improves collaboration between students and faculty. 🚀

## Project Assistant (chatbot)

Logged-in students and faculty get a chat assistant in the bottom-right corner of every page. It answers from the portal's own database, so it needs no external AI service or API key and works offline on XAMPP.

![Project Assistant](screenshots/chatbot-preview.png)

**Students can ask:**
- "Show open projects", "open IoT projects", "any projects about agriculture": open projects for their semester with seats left, filtered by domain or topic
- "What is my project?", "Who is my guide?", "Who is in my team?"
- "Show my marks": review marks and total
- "Any notifications?": personal notifications and semester circulars
- "Status of my feedback ticket"
- "How do I apply?", "Which domains are there?", "Forgot password"

**Faculty can ask:**
- "Show my projects" and "Any open seats?": projects with seats filled
- "Which students are allocated to me?"
- "My feedback tickets", "My notices", "How do I add a project?"

**How it works**
- `chatbot/chatbot_widget.php` is included from `student/studentfooter.php` and `faculty/facultyfooter.php`.
- `chatbot/chatbot.js` sends questions to `chatbot/chatbot_api.php`, which identifies the user from the login session and calls `chatbot/chatbot_engine.php`.
- The engine matches the question to a topic by keywords and runs a prepared-statement query scoped to that user. Students only ever see their own allocation, marks, notifications and tickets.
- Protections: CSRF token, login required, 300-character limit, 20 messages per minute per session. Replies are rendered as plain text, so database content can't inject HTML.
- To support a new question, add a keyword pattern in `chatbot_intents()` and a matching case in `chatbot_reply()`.
