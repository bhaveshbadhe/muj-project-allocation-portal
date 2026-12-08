<?php
/**
 * Project Assistant LLM settings.
 *
 * Copy this file to chatbot/chatbot_config.php and fill in your key.
 * chatbot_config.php is listed in .gitignore, so your key is never committed.
 * Leave 'provider' empty to run with the built-in MujNet model only.
 *
 * Note: when the LLM is used, the question and the user's own portal data
 * (their project, guide, teammates' names, marks, notices, tickets and the open
 * projects list) are sent to the provider you choose.
 */
return [
    // 'gemini' (Google AI Studio key) or 'anthropic' (Claude API key)
    'provider' => 'gemini',
    'api_key'  => 'PASTE-YOUR-API-KEY-HERE',

    // Model name. Check the provider's current list, as names change:
    //   Gemini: https://ai.google.dev/gemini-api/docs/models   (e.g. 'gemini-2.5-flash')
    //   Claude: https://docs.claude.com/en/docs/about-claude/models  (e.g. 'claude-haiku-5-5')
    'model'    => 'gemini-2.5-flash',

    'timeout'    => 20,   // seconds
    'max_tokens' => 400,
];
