<?php
/**
 * Numerical gradient check for MujNet's hand-written backpropagation.
 * For a parameter w: numeric = (L(w + h) - L(w - h)) / 2h, compared with the analytic gradient.
 * Run: php tests/gradcheck.php   (exit code 1 on failure)
 */
require __DIR__ . '/../chatbot/model/MujNet.php';

$roles = ['a' => ['student'], 'b' => ['student', 'faculty'], 'c' => ['student'], 'd' => ['faculty']];
$net = new MujNet(array_keys($roles), $roles, V: 64, d: 6, a: 4, H: 5, seed: 3);
// Make the ReLU layer active and logits non-trivial.
foreach ($net->b1 as $k => $_) { $net->b1[$k] = 0.3; }

$ids = $net->featureIds('who is my guide guide');   // repeated word -> repeated embedding ids
$y = 2;
$role = 'student';
$f = $net->forward($ids, $role);
$eps = 0.1; // check the label-smoothed loss
$g = $net->backward($f, $y, $eps);
$L = fn () => MujNet::loss($net->forward($ids, $role), $y, $eps);

$h = 1e-5; $worst = 0.0; $checked = 0;
$check = function (string $label, float &$w, float $analytic) use ($L, $h, &$worst, &$checked) {
    $orig = $w;
    $w = $orig + $h; $lp = $L();
    $w = $orig - $h; $lm = $L();
    $w = $orig;
    $numeric = ($lp - $lm) / (2 * $h);
    $rel = abs($numeric - $analytic) / max(1e-8, abs($numeric) + abs($analytic));
    $worst = max($worst, $rel); $checked++;
    if ($rel > 1e-4) { printf("  MISMATCH %-12s numeric=% .8f analytic=% .8f rel=%.2e\n", $label, $numeric, $analytic, $rel); }
};

foreach ([[0, 0], [2, 4], [1, 3]] as [$r, $c]) { $check("W2[$r][$c]", $net->W2[$r][$c], $g['dW2'][$r][$c]); }
foreach ([0, 2, 3] as $c) { $check("b2[$c]", $net->b2[$c], $g['db2'][$c]); }
foreach ([[0, 0], [2, 5], [4, 3]] as [$r, $c]) { $check("W1[$r][$c]", $net->W1[$r][$c], $g['dW1'][$r][$c]); }
foreach ([0, 4] as $c) { $check("b1[$c]", $net->b1[$c], $g['db1'][$c]); }
foreach ([[0, 0], [1, 3], [3, 5]] as [$r, $c]) { $check("Wa[$r][$c]", $net->Wa[$r][$c], $g['dWa'][$r][$c]); }
foreach ([0, 3] as $c) { $check("ba[$c]", $net->ba[$c], $g['dba'][$c]); }
foreach ([0, 1, 3] as $c) { $check("v[$c]", $net->v[$c], $g['dv'][$c]); }
foreach (array_slice(array_keys($g['dE']), 0, 6) as $id) {
    foreach ([0, 5] as $c) { $check("E[$id][$c]", $net->E[$id][$c], $g['dE'][$id][$c]); }
}
// The masked class 'd' (faculty only) must get no gradient for a student example.
$maskedOk = array_sum(array_map('abs', $g['dW2'][3])) === 0.0 && $g['db2'][3] === 0.0;

printf("Checked %d parameters, worst relative error %.2e; masked class untouched: %s\n", $checked, $worst, $maskedOk ? 'yes' : 'NO');
exit($worst < 1e-4 && $maskedOk ? 0 : 1);
