<?php
/**
 * Train MujNet on chatbot/model/intents.json and save chatbot/model/weights.json.
 *
 *   php chatbot/model/train.php [--epochs 25] [--seed 7]
 *
 * For speed, enable the JIT:
 *   php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M chatbot/model/train.php
 *
 * Steps:
 *  1. Expand every base phrase into variations (fillers, punctuation, typos, filled {domain}/{topic}).
 *  2. Hold out 20% of the *base phrases* of each intent for validation, so validation sentences are
 *     worded differently from anything seen in training.
 *  3. Train with Adam, keeping the epoch with the best validation loss.
 *  4. Fit a softmax temperature T on validation (temperature scaling) so confidences match accuracy.
 *  5. Pick the confidence threshold: the lowest value at which predictions the model answers by itself
 *     are at least 95% correct on validation. Anything below it goes to the LLM.
 *  6. Report accuracy on validation and on tests/realistic_questions.json (hand-written, never trained on).
 */

require __DIR__ . '/MujNet.php';

$opts = getopt('', ['epochs:', 'seed:', 'quiet']);
$epochs = (int) ($opts['epochs'] ?? 25);
$seed = (int) ($opts['seed'] ?? 7);
$targetPrecision = 0.95; // required precision of direct answers on validation
$featureDrop = 0.25;   // share of features hidden per training example
$hiddenDrop = 0.3;     // dropout on the hidden layer
$smoothing = 0.02;     // light label smoothing

$spec = json_decode(file_get_contents(__DIR__ . '/intents.json'), true);
mt_srand($seed);

// ---------------------------------------------------------------- 1. data
function augment(string $phrase, array $fill): string
{
    $phrase = preg_replace_callback('/\{(domain|topic)\}/', fn ($m) => $fill[$m[1]][mt_rand(0, count($fill[$m[1]]) - 1)], $phrase);
    $prefixes = ['', '', '', 'can you ', 'please ', 'pls ', 'bot ', 'tell me ', 'i want to know ', 'hey ', 'quick question ', 'sir '];
    $suffixes = ['', '', '', '?', ' please', ' pls', ' now', '??', ' asap', ' bro'];
    $text = $prefixes[mt_rand(0, count($prefixes) - 1)] . $phrase . $suffixes[mt_rand(0, count($suffixes) - 1)];
    // Typos: drop, swap or double a letter in one word, 30% of the time.
    if (mt_rand(1, 100) <= 30) {
        $words = explode(' ', $text);
        $i = mt_rand(0, count($words) - 1);
        $w = $words[$i];
        if (strlen($w) > 3) {
            $p = mt_rand(1, strlen($w) - 2);
            $words[$i] = match (mt_rand(0, 2)) {
                0 => substr($w, 0, $p) . substr($w, $p + 1),
                1 => substr($w, 0, $p) . $w[$p + 1] . $w[$p] . substr($w, $p + 2),
                default => substr($w, 0, $p) . $w[$p] . substr($w, $p),
            };
        }
        $text = implode(' ', $words);
    }
    return mt_rand(1, 100) <= 15 ? strtoupper($text) : $text;
}

$intents = array_keys($spec['intents']);
$roles = array_map(fn ($i) => $i['roles'], $spec['intents']);
$index = array_flip($intents);
$train = []; $val = [];
$perIntentTrain = 260; $perIntentVal = 60;
foreach ($spec['intents'] as $name => $info) {
    $phrases = $info['phrases'];
    mt_srand(crc32($name) + $seed);
    shuffle($phrases);
    $nVal = max(2, (int) round(count($phrases) * 0.2));
    $valPhrases = array_slice($phrases, 0, $nVal);
    $trainPhrases = array_slice($phrases, $nVal);
    foreach ([[$trainPhrases, $perIntentTrain, &$train], [$valPhrases, $perIntentVal, &$val]] as [$list, $count, &$out]) {
        for ($k = 0; $k < $count; $k++) {
            $phrase = $list[$k % count($list)];
            $text = $k < count($list) ? preg_replace_callback('/\{(domain|topic)\}/', fn ($m) => $spec['fill'][$m[1]][0], $phrase) : augment($phrase, $spec['fill']);
            foreach ($info['roles'] as $role) {
                $out[] = ['text' => $text, 'y' => $index[$name], 'role' => $role];
            }
        }
    }
    unset($out);
}
$realistic = json_decode(@file_get_contents(__DIR__ . '/../../tests/realistic_questions.json') ?: '[]', true);

printf("Intents: %d | training examples: %d | validation examples: %d | realistic test questions: %d\n",
    count($intents), count($train), count($val), count($realistic));

// ---------------------------------------------------------------- 2. train
$net = new MujNet($intents, $roles, seed: $seed);
foreach ([&$train, &$val] as &$set) {
    foreach ($set as &$ex) { $ex['ids'] = $net->featureIds($ex['text']); }
    unset($ex);
}
unset($set);

function evaluate(MujNet $net, array $set): array
{
    $loss = 0.0; $correct = 0; $preds = [];
    foreach ($set as $ex) {
        $f = $net->forward($ex['ids'], $ex['role']);
        $loss += MujNet::loss($f, $ex['y']);
        $best = array_keys($f['p'], max($f['p']))[0];
        $correct += $best === $ex['y'] ? 1 : 0;
        $preds[] = [$best, $f['p'][$best], $ex['y']];
    }
    return ['loss' => $loss / count($set), 'acc' => $correct / count($set), 'preds' => $preds];
}

$best = null; $bestLoss = INF; $bestEpoch = 0;
$lr0 = 0.004;
for ($epoch = 1; $epoch <= $epochs; $epoch++) {
    mt_srand($seed * 1000 + $epoch);
    shuffle($train);
    $lr = $lr0 / (1 + 0.1 * ($epoch - 1));      // simple learning-rate decay
    $trainLoss = 0.0;
    $t0 = microtime(true);
    foreach ($train as $ex) {
        // Feature dropout: hide a random share of the features so no single phrasing is memorised.
        $ids = array_values(array_filter($ex['ids'], fn () => mt_rand() / mt_getrandmax() >= $featureDrop)) ?: [$ex['ids'][0]];
        $f = $net->forward($ids, $ex['role'], $hiddenDrop);
        $trainLoss += MujNet::loss($f, $ex['y'], $smoothing);
        $net->step($net->backward($f, $ex['y'], $smoothing), $lr);
    }
    $ev = evaluate($net, $val);
    printf("epoch %2d  lr %.4f  train loss %.4f  val loss %.4f  val acc %.1f%%  (%.1fs)\n",
        $epoch, $lr, $trainLoss / count($train), $ev['loss'], 100 * $ev['acc'], microtime(true) - $t0);
    if ($ev['loss'] < $bestLoss) {
        $bestLoss = $ev['loss']; $bestEpoch = $epoch; $best = clone $net;
    }
}
$net = $best;

// ---------------------------------------------------------------- temperature scaling
// Choose T minimising validation negative log-likelihood of softmax(z / T). Weights stay fixed.
$bestT = 1.0; $bestNll = INF;
for ($T = 0.3; $T <= 3.0001; $T += 0.05) {
    $net->T = $T;
    $nll = evaluate($net, $val)['loss'];
    if ($nll < $bestNll) { $bestNll = $nll; $bestT = round($T, 2); }
}
$net->T = $bestT;
printf("Temperature T = %.2f (validation NLL %.4f)\n", $bestT, $bestNll);

// ---------------------------------------------------------------- 3. threshold
// Answer directly only when confident and the prediction is not "out_of_scope"; otherwise use the LLM.
$oos = $index['out_of_scope'];
$ev = evaluate($net, $val);
$candidates = range(30, 99);
$threshold = 0.99;
foreach ($candidates as $c) {
    $t = $c / 100;
    $answered = 0; $right = 0;
    foreach ($ev['preds'] as [$pred, $conf, $y]) {
        if ($pred === $oos || $conf < $t) { continue; }
        $answered++; $right += $pred === $y ? 1 : 0;
    }
    if ($answered > 0 && $right / $answered >= $targetPrecision) { $threshold = $t; break; }
}
$net->threshold = $threshold;

function routeStats(MujNet $net, array $preds, int $oos): array
{
    $direct = 0; $directRight = 0; $toLlm = 0; $oosCaught = 0; $oosTotal = 0; $inScopeTotal = 0;
    foreach ($preds as [$pred, $conf, $y]) {
        $isDirect = $pred !== $oos && $conf >= $net->threshold;
        if ($y === $oos) { $oosTotal++; if (!$isDirect) { $oosCaught++; } continue; }
        $inScopeTotal++;
        if ($isDirect) { $direct++; $directRight += $pred === $y ? 1 : 0; } else { $toLlm++; }
    }
    return [
        'answered_directly' => $inScopeTotal ? $direct / $inScopeTotal : 0,
        'direct_precision'  => $direct ? $directRight / $direct : 0,
        'in_scope_to_llm'   => $inScopeTotal ? $toLlm / $inScopeTotal : 0,
        'out_of_scope_sent_to_llm' => $oosTotal ? $oosCaught / $oosTotal : 0,
    ];
}

$valStats = routeStats($net, $ev['preds'], $oos);
$realStats = null; $realAcc = null;
if ($realistic) {
    $realSet = array_map(fn ($q) => ['ids' => $net->featureIds($q['text']), 'y' => $index[$q['intent']], 'role' => $q['role'], 'text' => $q['text']], $realistic);
    $rev = evaluate($net, $realSet);
    $realAcc = $rev['acc'];
    $realStats = routeStats($net, $rev['preds'], $oos);
    $misses = [];
    foreach ($rev['preds'] as $i => [$pred, $conf, $y]) {
        if ($pred !== $y) { $misses[] = sprintf('  "%s" (%s): expected %s, got %s (%.2f)', $realSet[$i]['text'], $realSet[$i]['role'], $intents[$y], $intents[$pred], $conf); }
    }
}

$net->meta = [
    'trained_at' => date('c'), 'epochs_run' => $epochs, 'best_epoch' => $bestEpoch, 'seed' => $seed,
    'train_examples' => count($train), 'val_examples' => count($val),
    'temperature' => $net->T, 'val_accuracy' => round($ev['acc'], 4), 'val_loss' => round($ev['loss'], 4),
    'val_routing' => array_map(fn ($x) => round($x, 4), $valStats),
    'realistic_accuracy' => $realAcc !== null ? round($realAcc, 4) : null,
    'realistic_routing' => $realStats ? array_map(fn ($x) => round($x, 4), $realStats) : null,
];
$net->save(__DIR__ . '/weights.json');

printf("\nBest epoch %d: validation accuracy %.1f%%, loss %.4f\n", $bestEpoch, 100 * $ev['acc'], $ev['loss']);
printf("Confidence threshold: %.2f (lowest giving >= %.0f%% precision on direct answers)\n", $threshold, 100 * $targetPrecision);
printf("Validation routing: %.1f%% of portal questions answered directly at %.1f%% precision; %.1f%% sent to the LLM; %.1f%% of off-topic questions sent to the LLM\n",
    100 * $valStats['answered_directly'], 100 * $valStats['direct_precision'], 100 * $valStats['in_scope_to_llm'], 100 * $valStats['out_of_scope_sent_to_llm']);
if ($realStats) {
    printf("Realistic questions: top-1 accuracy %.1f%%; %.1f%% answered directly at %.1f%% precision; %.1f%% of off-topic sent to the LLM\n",
        100 * $realAcc, 100 * $realStats['answered_directly'], 100 * $realStats['direct_precision'], 100 * $realStats['out_of_scope_sent_to_llm']);
    if ($misses && !isset($opts['quiet'])) { echo "Misclassified realistic questions:\n" . implode("\n", $misses) . "\n"; }
}
printf("Saved %s (%.0f KB)\n", realpath(__DIR__ . '/weights.json'), filesize(__DIR__ . '/weights.json') / 1024);
