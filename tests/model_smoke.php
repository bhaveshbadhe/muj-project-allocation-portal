<?php
/**
 * Smoke test for the trained MujNet model: the weights file loads and a few
 * clear questions get the expected intent with high confidence.
 * Run: php tests/model_smoke.php   (exit code 1 on failure)
 */
require __DIR__ . '/../chatbot/model/MujNet.php';

$net = MujNet::load(__DIR__ . '/../chatbot/model/weights.json');
if (!$net) {
    fwrite(STDERR, "FAIL: chatbot/model/weights.json is missing or not a MujNet model\n");
    exit(1);
}

$cases = [
    ['show my marks', 'student', 'marks'],
    ['who is my guide', 'student', 'guide'],
    ['open iot projects', 'student', 'open_projects'],
    ['which students are allocated to me', 'faculty', 'my_students'],
    ['what is the capital of france', 'student', 'out_of_scope'],
];

$failed = 0;
foreach ($cases as [$text, $role, $expected]) {
    $p = $net->predict($text, $role);
    $ok = $p['intent'] === $expected && $p['confidence'] >= 0.5;
    $failed += $ok ? 0 : 1;
    printf("%s  %-40s -> %-14s %3.0f%%%s\n", $ok ? 'ok  ' : 'FAIL', "\"$text\" ($role)", $p['intent'],
        100 * $p['confidence'], $ok ? '' : "  (expected $expected)");
}
printf("%d of %d checks passed\n", count($cases) - $failed, count($cases));
exit($failed ? 1 : 0);
