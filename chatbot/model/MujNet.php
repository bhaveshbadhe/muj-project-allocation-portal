<?php
/**
 * MujNet: a small neural network, written from scratch in plain PHP, that
 * reads a chat message and predicts what the user is asking for (the intent).
 *
 * No ML libraries: every forward-pass formula, every gradient and the Adam
 * optimizer are implemented below by hand. docs/MODEL_MATH.md derives each
 * equation; the numbers in comments like (E3) refer to equations there.
 *
 * Architecture
 *   message -> features (words, character trigrams, word bigrams)       (E1)
 *           -> hashed embedding lookup  x_i = E[h(f_i)]                  (E2)
 *           -> additive attention pooling  s = sum_i alpha_i x_i         (E3-E5)
 *           -> hidden layer  h = ReLU(W1 s + b1)                         (E6)
 *           -> logits  z = W2 h + b2, role mask, softmax  p              (E7-E8)
 * Training minimises cross-entropy + L2 with Adam                        (E9-E20)
 */
final class MujNet
{
    public int $V;      // number of hash buckets (embedding rows)
    public int $d;      // embedding size
    public int $a;      // attention size
    public int $H;      // hidden layer size
    public array $intents;   // index -> intent name
    public array $roles;     // intent name -> allowed roles

    // Parameters
    public array $E;   // V x d   embeddings
    public array $Wa;  // a x d   attention projection
    public array $ba;  // a
    public array $v;   // a       attention scoring vector
    public array $W1;  // H x d
    public array $b1;  // H
    public array $W2;  // K x H
    public array $b2;  // K

    public float $threshold = 0.5; // confidence needed to answer without the LLM
    public float $T = 1.0;         // softmax temperature, fitted after training for calibrated confidence (E21)
    public array $meta = [];

    // Adam state (training only)
    private array $m = [];
    private array $s2 = [];
    private array $eStep = []; // per-embedding-row step counts (lazy Adam)
    private int $t = 0;

    public function __construct(array $intents, array $roles, int $V = 2048, int $d = 32, int $a = 16, int $H = 48, int $seed = 7)
    {
        $this->intents = array_values($intents);
        $this->roles = $roles;
        $this->V = $V; $this->d = $d; $this->a = $a; $this->H = $H;
        mt_srand($seed);
        $K = count($this->intents);
        $this->E  = self::randMatrix($V, $d, 0.1);
        $this->Wa = self::randMatrix($a, $d, sqrt(1.0 / $d));          // Xavier-style
        $this->ba = array_fill(0, $a, 0.0);
        $this->v  = self::randVector($a, sqrt(1.0 / $a));
        $this->W1 = self::randMatrix($H, $d, sqrt(2.0 / $d));          // He init for ReLU
        $this->b1 = array_fill(0, $H, 0.0);
        $this->W2 = self::randMatrix($K, $H, sqrt(1.0 / $H));
        $this->b2 = array_fill(0, $K, 0.0);
    }

    // ------------------------------------------------------------------
    // Features (E1, E2)
    // ------------------------------------------------------------------

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace("/[^\p{L}\p{N}\s]/u", ' ', $text);
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /** Words, character trigrams of "<word>", and word bigrams. Character trigrams make the model robust to typos. */
    public static function features(string $text): array
    {
        return array_column(self::ownedFeatures($text), 0);
    }

    /** Features paired with the index of the word they came from: [[feature, wordIndex], ...]. */
    public static function ownedFeatures(string $text): array
    {
        $norm = self::normalize($text);
        $words = $norm === '' ? [] : explode(' ', $norm);
        $feats = [];
        foreach ($words as $i => $w) {
            $feats[] = ['w:' . $w, $i];
            $padded = '<' . $w . '>';
            $len = mb_strlen($padded);
            for ($j = 0; $j + 3 <= $len; $j++) {
                $feats[] = ['c:' . mb_substr($padded, $j, 3), $i];
            }
            if ($i > 0) {
                $feats[] = ['b:' . $words[$i - 1] . '_' . $w, $i];
            }
        }
        return $feats ?: [['w:<empty>', 0]];
    }

    /** Hash each feature to an embedding row: h(f) = crc32(f) mod V. */
    public function featureIds(string $text): array
    {
        return array_map(fn ($f) => crc32($f) % $this->V, self::features($text));
    }

    // ------------------------------------------------------------------
    // Forward pass (E2-E8)
    // ------------------------------------------------------------------

    /** Returns every intermediate value; backward() needs them. */
    public function forward(array $ids, ?string $role = null, float $dropH = 0.0): array
    {
        $n = count($ids);
        $X = []; $U = []; $e = [];
        foreach ($ids as $i => $id) {
            $x = $this->E[$id];                                   // (E2)
            $u = [];
            for ($k = 0; $k < $this->a; $k++) {                   // (E3) u_i = tanh(Wa x_i + ba)
                $sum = $this->ba[$k];
                $row = $this->Wa[$k];
                for ($j = 0; $j < $this->d; $j++) { $sum += $row[$j] * $x[$j]; }
                $u[$k] = tanh($sum);
            }
            $score = 0.0;                                          // (E4) e_i = v . u_i
            for ($k = 0; $k < $this->a; $k++) { $score += $this->v[$k] * $u[$k]; }
            $X[$i] = $x; $U[$i] = $u; $e[$i] = $score;
        }
        $alpha = self::softmax($e);                                // (E4) alpha = softmax(e)

        $s = array_fill(0, $this->d, 0.0);                         // (E5) s = sum alpha_i x_i
        foreach ($X as $i => $x) {
            $w = $alpha[$i];
            for ($j = 0; $j < $this->d; $j++) { $s[$j] += $w * $x[$j]; }
        }

        $z1 = []; $h = []; $hmask = [];                            // (E6) h = ReLU(W1 s + b1)
        $keep = 1.0 - $dropH;
        for ($k = 0; $k < $this->H; $k++) {
            $sum = $this->b1[$k];
            $row = $this->W1[$k];
            for ($j = 0; $j < $this->d; $j++) { $sum += $row[$j] * $s[$j]; }
            $z1[$k] = $sum;
            // Inverted dropout (training only, E6'): keep a unit with probability 1-p and scale it by 1/(1-p).
            $hmask[$k] = $dropH > 0 ? (mt_rand() / mt_getrandmax() < $keep ? 1.0 / $keep : 0.0) : 1.0;
            $h[$k] = ($sum > 0 ? $sum : 0.0) * $hmask[$k];
        }

        $mask = $this->roleMask($role);                            // (E7) z = W2 h + b2, masked
        $z2 = [];
        foreach ($this->W2 as $c => $row) {
            if (!$mask[$c]) { $z2[$c] = -INF; continue; }
            $sum = $this->b2[$c];
            for ($k = 0; $k < $this->H; $k++) { $sum += $row[$k] * $h[$k]; }
            $z2[$c] = $sum;
        }
        if ($this->T != 1.0) {                                     // (E21) temperature scaling
            foreach ($z2 as $c => $zc) { if (!is_infinite($zc)) { $z2[$c] = $zc / $this->T; } }
        }
        $p = self::softmax($z2);                                   // (E8)

        return compact('ids', 'n', 'X', 'U', 'e', 'alpha', 's', 'z1', 'hmask', 'h', 'z2', 'p', 'mask');
    }

    /** 1 for intents this role may ask, 0 otherwise. A null role allows every intent. */
    public function roleMask(?string $role): array
    {
        $mask = [];
        foreach ($this->intents as $c => $name) {
            $mask[$c] = $role === null || in_array($role, $this->roles[$name], true) ? 1 : 0;
        }
        return $mask;
    }

    /** Predict an intent: ['intent' => ..., 'confidence' => ..., 'probs' => [...], 'attention' => [...]]. */
    public function predict(string $text, ?string $role = null): array
    {
        $owned = self::ownedFeatures($text);
        $ids = array_map(fn ($f) => crc32($f[0]) % $this->V, $owned);
        $f = $this->forward($ids, $role);
        $best = array_keys($f['p'], max($f['p']))[0];
        $probs = [];
        foreach ($f['p'] as $c => $pc) { if ($pc > 0) { $probs[$this->intents[$c]] = round($pc, 4); } }
        arsort($probs);
        // Attention mass per word (sum over that word's features): shows which words drove the prediction.
        $norm = self::normalize($text);
        $words = $norm === '' ? [] : explode(' ', $norm);
        $att = array_fill(0, count($words), 0.0);
        foreach ($owned as $i => [$feat, $w]) { if (isset($att[$w])) { $att[$w] += $f['alpha'][$i]; } }
        $attention = [];
        foreach ($words as $i => $w) { $attention[] = [$w, round($att[$i], 3)]; }
        return [
            'intent'     => $this->intents[$best],
            'confidence' => $f['p'][$best],
            'probs'      => array_slice($probs, 0, 5, true),
            'attention'  => $attention,
        ];
    }

    // ------------------------------------------------------------------
    // Loss and backward pass (E9-E17)
    // ------------------------------------------------------------------

    /**
     * Smoothed target distribution (E9'): 1 - eps on the true intent, eps spread evenly over the
     * other intents allowed for this role. eps = 0 gives the plain one-hot target.
     */
    public static function target(array $fwd, int $y, float $eps = 0.0): array
    {
        $allowed = array_sum($fwd['mask']);
        $q = [];
        foreach ($fwd['mask'] as $c => $m) {
            $q[$c] = !$m ? 0.0 : ($c === $y ? 1.0 - $eps : ($allowed > 1 ? $eps / ($allowed - 1) : 0.0));
        }
        return $q;
    }

    /** Cross-entropy loss (E9): L = -sum_c q_c log p_c. The L2 term is applied in the update. */
    public static function loss(array $fwd, int $y, float $eps = 0.0): float
    {
        $L = 0.0;
        foreach (self::target($fwd, $y, $eps) as $c => $qc) {
            if ($qc > 0) { $L -= $qc * log(max($fwd['p'][$c], 1e-12)); }
        }
        return $L;
    }

    /** Gradients of the loss with respect to every parameter. Embedding grads are sparse: row id => vector. */
    public function backward(array $f, int $y, float $eps = 0.0): array
    {
        $K = count($this->intents);
        // (E10) dL/dz2 = p - q   (q = smoothed target; masked classes have p = q = 0 and get no gradient)
        $q = self::target($f, $y, $eps);
        $dz2 = [];
        for ($c = 0; $c < $K; $c++) { $dz2[$c] = $f['mask'][$c] ? $f['p'][$c] - $q[$c] : 0.0; }

        // (E11) dW2 = dz2 h^T, db2 = dz2, dh = W2^T dz2
        $dW2 = []; $dh = array_fill(0, $this->H, 0.0);
        for ($c = 0; $c < $K; $c++) {
            $g = $dz2[$c];
            $row = array_fill(0, $this->H, 0.0);
            if ($g != 0.0) {
                for ($k = 0; $k < $this->H; $k++) {
                    $row[$k] = $g * $f['h'][$k];
                    $dh[$k] += $this->W2[$c][$k] * $g;
                }
            }
            $dW2[$c] = $row;
        }
        $db2 = $dz2;

        // (E12) dz1 = dh * m * 1[z1 > 0]  (m = dropout mask);  dW1 = dz1 s^T;  ds = W1^T dz1
        $dz1 = []; $dW1 = []; $ds = array_fill(0, $this->d, 0.0);
        for ($k = 0; $k < $this->H; $k++) {
            $g = $f['z1'][$k] > 0 ? $dh[$k] * $f['hmask'][$k] : 0.0;
            $dz1[$k] = $g;
            $row = array_fill(0, $this->d, 0.0);
            if ($g != 0.0) {
                for ($j = 0; $j < $this->d; $j++) {
                    $row[$j] = $g * $f['s'][$j];
                    $ds[$j] += $this->W1[$k][$j] * $g;
                }
            }
            $dW1[$k] = $row;
        }
        $db1 = $dz1;

        // (E13) s = sum alpha_i x_i  =>  dalpha_i = ds . x_i,  dx_i = alpha_i ds  (direct path)
        $dalpha = []; $dX = [];
        foreach ($f['X'] as $i => $x) {
            $dot = 0.0;
            for ($j = 0; $j < $this->d; $j++) { $dot += $ds[$j] * $x[$j]; }
            $dalpha[$i] = $dot;
            $dX[$i] = array_map(fn ($g) => $f['alpha'][$i] * $g, $ds);
        }

        // (E14) softmax Jacobian: de_i = alpha_i (dalpha_i - sum_j alpha_j dalpha_j)
        $avg = 0.0;
        foreach ($dalpha as $i => $g) { $avg += $f['alpha'][$i] * $g; }
        $de = [];
        foreach ($dalpha as $i => $g) { $de[$i] = $f['alpha'][$i] * ($g - $avg); }

        // (E15) e_i = v . u_i  =>  dv = sum de_i u_i,  du_i = de_i v
        // (E16) u_i = tanh(q_i)  =>  dq_i = du_i * (1 - u_i^2);  dWa += dq_i x_i^T;  dba += dq_i;  dx_i += Wa^T dq_i
        $dv = array_fill(0, $this->a, 0.0);
        $dWa = array_fill(0, $this->a, array_fill(0, $this->d, 0.0));
        $dba = array_fill(0, $this->a, 0.0);
        foreach ($f['U'] as $i => $u) {
            $x = $f['X'][$i];
            for ($k = 0; $k < $this->a; $k++) {
                $dv[$k] += $de[$i] * $u[$k];
                $dq = $de[$i] * $this->v[$k] * (1.0 - $u[$k] * $u[$k]);
                if ($dq == 0.0) { continue; }
                $dba[$k] += $dq;
                $wrow = $this->Wa[$k];
                for ($j = 0; $j < $this->d; $j++) {
                    $dWa[$k][$j] += $dq * $x[$j];
                    $dX[$i][$j] += $wrow[$j] * $dq;
                }
            }
        }

        // (E17) x_i = E[id_i]  =>  gradients add up for repeated ids
        $dE = [];
        foreach ($f['ids'] as $i => $id) {
            if (!isset($dE[$id])) { $dE[$id] = $dX[$i]; continue; }
            for ($j = 0; $j < $this->d; $j++) { $dE[$id][$j] += $dX[$i][$j]; }
        }

        return compact('dE', 'dWa', 'dba', 'dv', 'dW1', 'db1', 'dW2', 'db2');
    }

    // ------------------------------------------------------------------
    // Adam update with L2 weight decay (E18-E20)
    // ------------------------------------------------------------------

    public function step(array $g, float $lr = 0.01, float $l2 = 1e-4, float $beta1 = 0.9, float $beta2 = 0.999, float $eps = 1e-8): void
    {
        $this->t++;
        $dense = ['Wa' => 'dWa', 'ba' => 'dba', 'v' => 'dv', 'W1' => 'dW1', 'b1' => 'db1', 'W2' => 'dW2', 'b2' => 'db2'];
        foreach ($dense as $name => $gname) {
            $decay = in_array($name, ['Wa', 'W1', 'W2'], true) ? $l2 : 0.0; // no decay on biases
            $this->adam($name, $this->$name, $g[$gname], $this->t, $lr, $decay, $beta1, $beta2, $eps);
        }
        // Lazy Adam for embeddings: only rows used by this example are updated, each with its own step count.
        foreach ($g['dE'] as $id => $grad) {
            $this->eStep[$id] = ($this->eStep[$id] ?? 0) + 1;
            $this->adamRow($id, $grad, $this->eStep[$id], $lr, $l2, $beta1, $beta2, $eps);
        }
    }

    private function adam(string $name, array &$param, array $grad, int $t, float $lr, float $l2, float $b1, float $b2, float $eps): void
    {
        $c1 = 1 - $b1 ** $t; $c2 = 1 - $b2 ** $t;
        if (is_array($param[0] ?? null)) {               // matrix
            foreach ($param as $r => &$row) {
                foreach ($row as $c => &$w) {
                    $gr = $grad[$r][$c] + $l2 * $w;                                        // (E18)
                    $m = $this->m[$name][$r][$c] = $b1 * ($this->m[$name][$r][$c] ?? 0.0) + (1 - $b1) * $gr;          // (E19)
                    $s = $this->s2[$name][$r][$c] = $b2 * ($this->s2[$name][$r][$c] ?? 0.0) + (1 - $b2) * $gr * $gr;
                    $w -= $lr * ($m / $c1) / (sqrt($s / $c2) + $eps);                      // (E20)
                }
                unset($w);
            }
            unset($row);
        } else {                                          // vector
            foreach ($param as $c => &$w) {
                $gr = $grad[$c] + $l2 * $w;
                $m = $this->m[$name][$c] = $b1 * ($this->m[$name][$c] ?? 0.0) + (1 - $b1) * $gr;
                $s = $this->s2[$name][$c] = $b2 * ($this->s2[$name][$c] ?? 0.0) + (1 - $b2) * $gr * $gr;
                $w -= $lr * ($m / $c1) / (sqrt($s / $c2) + $eps);
            }
            unset($w);
        }
    }

    private function adamRow(int $id, array $grad, int $t, float $lr, float $l2, float $b1, float $b2, float $eps): void
    {
        $c1 = 1 - $b1 ** $t; $c2 = 1 - $b2 ** $t;
        for ($j = 0; $j < $this->d; $j++) {
            $w = $this->E[$id][$j];
            $gr = $grad[$j] + $l2 * $w;
            $m = $this->m['E'][$id][$j] = $b1 * ($this->m['E'][$id][$j] ?? 0.0) + (1 - $b1) * $gr;
            $s = $this->s2['E'][$id][$j] = $b2 * ($this->s2['E'][$id][$j] ?? 0.0) + (1 - $b2) * $gr * $gr;
            $this->E[$id][$j] = $w - $lr * ($m / $c1) / (sqrt($s / $c2) + $eps);
        }
    }

    // ------------------------------------------------------------------
    // Saving and loading
    // ------------------------------------------------------------------

    public function save(string $path): void
    {
        $r = function ($x) use (&$r) { return is_array($x) ? array_map($r, $x) : round($x, 4); };
        $data = [
            'format' => 'mujnet-1', 'V' => $this->V, 'd' => $this->d, 'a' => $this->a, 'H' => $this->H,
            'intents' => $this->intents, 'roles' => $this->roles, 'threshold' => $this->threshold, 'T' => $this->T, 'meta' => $this->meta,
            'E' => $r($this->E), 'Wa' => $r($this->Wa), 'ba' => $r($this->ba), 'v' => $r($this->v),
            'W1' => $r($this->W1), 'b1' => $r($this->b1), 'W2' => $r($this->W2), 'b2' => $r($this->b2),
        ];
        file_put_contents($path, json_encode($data));
    }

    public static function load(string $path): ?self
    {
        if (!is_file($path)) { return null; }
        $data = json_decode(file_get_contents($path), true);
        if (($data['format'] ?? '') !== 'mujnet-1') { return null; }
        $net = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        foreach (['V', 'd', 'a', 'H', 'intents', 'roles', 'threshold', 'T', 'meta', 'E', 'Wa', 'ba', 'v', 'W1', 'b1', 'W2', 'b2'] as $k) {
            $net->$k = $data[$k];
        }
        return $net;
    }

    // ------------------------------------------------------------------
    // Math helpers
    // ------------------------------------------------------------------

    /** Numerically stable softmax: subtract the max before exponentiating. -INF entries get probability 0. */
    public static function softmax(array $z): array
    {
        $max = max($z);
        $exp = []; $sum = 0.0;
        foreach ($z as $i => $v) { $exp[$i] = is_infinite($v) ? 0.0 : exp($v - $max); $sum += $exp[$i]; }
        foreach ($exp as $i => $v) { $exp[$i] = $v / $sum; }
        return $exp;
    }

    /** Box-Muller normal sample. */
    public static function gauss(): float
    {
        $u1 = (mt_rand() + 1) / (mt_getrandmax() + 2);
        $u2 = (mt_rand() + 1) / (mt_getrandmax() + 2);
        return sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);
    }

    public static function randVector(int $n, float $std): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) { $out[] = self::gauss() * $std; }
        return $out;
    }

    public static function randMatrix(int $rows, int $cols, float $std): array
    {
        $out = [];
        for ($r = 0; $r < $rows; $r++) { $out[] = self::randVector($cols, $std); }
        return $out;
    }
}
