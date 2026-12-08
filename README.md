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

## Setup

1. Copy the project into your XAMPP `htdocs` folder and start Apache and MySQL.
2. In phpMyAdmin, create the database `project_management_website` and import `project_management_website (1).sql`, then run `sql/password_reset_tokens.sql`.
3. Check the database name and login in `connection/connection.php`.
4. **Forgot password (optional):** copy `mail_config.example.php` to `mail_config.php` and enter a Gmail address with an [App Password](https://myaccount.google.com/apppasswords). This file is git-ignored, so the password is never committed.
5. **Chatbot LLM (optional):** see the Project Assistant section below.

The PHP libraries the portal uses (PhpSpreadsheet for Excel import, PHPMailer for email) are included in `vendor/`. To reinstall them, run `composer install`.

## Project Assistant (AI chatbot)

Logged-in students and faculty get a chat assistant in the bottom-right corner of every page. Two AI models work together:

1. **MujNet**, a neural network written from scratch in PHP (no ML libraries), reads every question, including Hinglish and typos, and predicts what is being asked, with a calibrated confidence.
2. When MujNet is confident, the answer comes straight from the portal database: instant, free and exact.
3. When it isn't sure, or the question is outside what it was trained on, a **cloud LLM** (Google Gemini or Anthropic Claude) answers in natural language. It sees only that user's own portal data and is told to stay on portal topics.

![Project Assistant](screenshots/chatbot-preview.png)

**Students can ask, for example:** "open IoT projects", "koi project bacha hai kya", "mera guide kaun hai", "who is in my team", "show my marks", "any notifications?", "status of my ticket", "how do I apply?". Anything else about the portal goes to the LLM.

**Faculty can ask:** "show my projects", "kitni seats khali hai", "which students are allocated to me", "my notices", "how do I add a project?", and more through the LLM.

### How the model performs
On 60 hand-written questions it never saw in training, MujNet picks the right intent 81.7% of the time. It answers 58% of portal questions by itself with 96% precision, and sends 92% of off-topic questions to the LLM. The full mathematics, including every gradient derivation, is in **[docs/MODEL_MATH.md](docs/MODEL_MATH.md)**.

### Setting up the LLM (optional)
1. Copy `chatbot/chatbot_config.example.php` to `chatbot/chatbot_config.php` (it is git-ignored).
2. Set `provider` to `gemini` or `anthropic`, paste your API key, and set a current model name.
3. Without this file the assistant still works with MujNet alone. Unclear questions then get a best guess or a request to rephrase.

When the LLM is used, the question and that user's own portal data (project, guide, teammates' names, marks, notices, tickets, open projects) are sent to the chosen provider.

### Retraining MujNet
Add phrasings to `chatbot/model/intents.json`, then run:
```
php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M chatbot/model/train.php
php tests/gradcheck.php
```
Training takes about 2–3 minutes and rewrites `chatbot/model/weights.json`. `tests/gradcheck.php` checks the hand-written backpropagation against numerical gradients.

### Files
| File | Purpose |
|---|---|
| `chatbot/model/MujNet.php` | The neural network: features, attention, forward pass, backpropagation, Adam |
| `chatbot/model/train.php` | Data augmentation, training, temperature calibration, threshold selection |
| `chatbot/model/intents.json` | Training phrases (English and Hinglish) |
| `chatbot/model/weights.json` | Trained weights |
| `chatbot/chatbot_engine.php` | Routing (E22) and database answers for each intent |
| `chatbot/chatbot_llm.php` | Gemini / Claude fallback with user-scoped context |
| `chatbot/chatbot_api.php` | JSON endpoint: session login, CSRF, rate limit |
| `chatbot/chatbot_widget.php`, `chatbot.js`, `chatbot.css` | The chat widget |
| `tests/gradcheck.php`, `tests/realistic_questions.json` | Gradient check and held-out evaluation questions |

**Security:** the user comes from the login session only, every query uses prepared statements and is scoped to that user, a CSRF token is required, and messages are limited to 300 characters and 20 per minute. Replies are rendered as plain text.
