# MujNet: the mathematics of the Project Assistant's neural network

MujNet is the neural network that reads every chat message in the MUJ Project Allocation Portal and decides what the user is asking for. It is written from scratch in plain PHP (`chatbot/model/MujNet.php`), with no machine-learning library. This document derives every equation the code implements. The labels (E1)–(E22) match the comments in the code.

**Contents**
1. [The task](#1-the-task)
2. [Notation](#2-notation)
3. [Forward pass](#3-forward-pass)
4. [Loss function](#4-loss-function)
5. [Backpropagation](#5-backpropagation)
6. [Optimisation: Adam with weight decay](#6-optimisation-adam-with-weight-decay)
7. [Regularisation](#7-regularisation)
8. [Initialisation](#8-initialisation)
9. [Calibration: temperature scaling](#9-calibration-temperature-scaling)
10. [Routing between MujNet and the LLM](#10-routing-between-mujnet-and-the-llm)
11. [Verifying the gradients](#11-verifying-the-gradients)
12. [Size, cost and results](#12-size-cost-and-results)
13. [Limitations](#13-limitations)

---

## 1. The task

Given a message $m$ (for example *"mera guide kaun hai"*) and the user's role $r \in \{\text{student}, \text{faculty}\}$, predict an intent $y \in \{1, \dots, K\}$ from $K = 19$ classes:

| Students | Faculty | Both |
|---|---|---|
| open_projects, my_project, guide, team, marks, notifications, how_apply | my_projects, vacancies, my_students, notices, add_project | greeting, thanks, help, password, domains, feedback, **out_of_scope** |

`out_of_scope` covers questions the portal's database can't answer (general knowledge, judgement calls such as *"is my project good enough?"*, other university services). Those, and anything MujNet is unsure about, go to the cloud LLM (§10).

MujNet only decides *what* is being asked. The facts in the answer (marks, guide, seats) always come from the database at answer time, so they are never out of date.

---

## 2. Notation

| Symbol | Meaning | Value |
|---|---|---|
| $V$ | number of hash buckets (rows of the embedding table) | 2048 |
| $d$ | embedding size | 32 |
| $a$ | attention hidden size | 16 |
| $H$ | hidden layer size | 48 |
| $K$ | number of intents | 19 |
| $n$ | number of features in the current message | varies |
| $E \in \mathbb{R}^{V \times d}$ | embedding table | learned |
| $W_a \in \mathbb{R}^{a \times d},\ b_a \in \mathbb{R}^{a},\ v \in \mathbb{R}^{a}$ | attention parameters | learned |
| $W_1 \in \mathbb{R}^{H \times d},\ b_1 \in \mathbb{R}^{H}$ | hidden layer | learned |
| $W_2 \in \mathbb{R}^{K \times H},\ b_2 \in \mathbb{R}^{K}$ | output layer | learned |
| $T$ | softmax temperature | fitted after training (1.15) |
| $\tau$ | confidence threshold | fitted after training (0.75) |

Vectors are columns, $\odot$ is element-wise multiplication, and $\mathbb{1}[\cdot]$ is 1 when its condition holds and 0 otherwise.

---

## 3. Forward pass

### (E1) Features
The message is lower-cased and punctuation is removed, giving words $w_1, \dots, w_L$. From them we build a list of string features:

- each word: `w:guide`
- each character trigram of the word wrapped in `<` `>`: `<gu`, `gui`, `uid`, `ide`, `de>`
- each pair of neighbouring words: `b:my_guide`

Character trigrams are why typos still work. *"gide"* shares `<gi`, `ide`, `de>` with *"guide"*, so their representations overlap.

### (E2) Hashed embedding lookup
Each feature $f_i$ is mapped to a row of $E$ with a hash function:

$$\text{id}_i = \operatorname{crc32}(f_i) \bmod V, \qquad x_i = E_{\text{id}_i} \in \mathbb{R}^d .$$

The hashing trick means there is no fixed vocabulary: any word, including Hinglish or misspellings, gets a row. Rare collisions, where two features share a row, are tolerated because each sentence has many features.

### (E3)–(E5) Additive attention pooling
Not every feature matters equally. In *"show my marks pls"*, "marks" matters far more than "pls". Attention learns a weight for each feature:

$$u_i = \tanh(W_a x_i + b_a) \in \mathbb{R}^a \tag{E3}$$

$$e_i = v^\top u_i, \qquad \alpha_i = \frac{\exp(e_i)}{\sum_{j=1}^{n} \exp(e_j)} \tag{E4}$$

$$s = \sum_{i=1}^{n} \alpha_i\, x_i \in \mathbb{R}^d \tag{E5}$$

The weights $\alpha_i$ are positive and sum to 1, so $s$ is a weighted average of the feature vectors. The trained model gives "marks" 0.68 of the attention in *"show my marks pls"*; `MujNet::predict()` returns these weights so you can see why it made a decision.

### (E6) Hidden layer

$$z_1 = W_1 s + b_1, \qquad h = \operatorname{ReLU}(z_1) = \max(0, z_1) \tag{E6}$$

During training only, inverted dropout (§7) multiplies $h$ by a random mask: $h = \operatorname{ReLU}(z_1) \odot \mu$. (E6′)

### (E7) Output logits with a role mask
Students and faculty can ask different things. A mask $M_c(r) = 1$ if intent $c$ is allowed for role $r$, else 0:

$$z_{2,c} = \begin{cases} (W_2 h + b_2)_c & M_c(r) = 1 \\ -\infty & M_c(r) = 0 \end{cases} \tag{E7}$$

### (E8) Softmax
$$p_c = \frac{\exp(z_{2,c} / T)}{\sum_{k} \exp(z_{2,k} / T)} \tag{E8}$$

Masked classes get $\exp(-\infty) = 0$, so a student can never be told about "your allocated students". During training $T = 1$; $T$ is fitted afterwards (§9).

**Numerical stability.** $\exp(z)$ overflows for large $z$, so the code subtracts $\max_k z_k$ from every logit first. That doesn't change the result:

$$\frac{e^{z_c - m}}{\sum_k e^{z_k - m}} = \frac{e^{-m} e^{z_c}}{e^{-m}\sum_k e^{z_k}} = \frac{e^{z_c}}{\sum_k e^{z_k}} .$$

---

## 4. Loss function

### (E9′) Smoothed target
With label smoothing $\varepsilon$ (0.02 here), the target distribution $q$ puts $1-\varepsilon$ on the true intent $y$ and spreads $\varepsilon$ over the other $K_r - 1$ intents allowed for the role:

$$q_c = \begin{cases} 1 - \varepsilon & c = y \\ \dfrac{\varepsilon}{K_r - 1} & c \ne y,\ M_c(r) = 1 \\ 0 & M_c(r) = 0 \end{cases}$$

### (E9) Cross-entropy with L2 regularisation
$$\mathcal{L} = -\sum_{c} q_c \log p_c \;+\; \frac{\lambda}{2}\left(\lVert W_a\rVert^2 + \lVert W_1\rVert^2 + \lVert W_2\rVert^2 + \lVert E\rVert^2\right)$$

with $\lambda = 10^{-4}$. Biases are not regularised. With $\varepsilon = 0$ the first term is the familiar $-\log p_y$.

---

## 5. Backpropagation

We need $\partial \mathcal{L} / \partial \theta$ for every parameter $\theta$. We apply the chain rule backwards through (E8) → (E2). Notation: $\delta_\star = \partial \mathcal{L}_{\text{CE}} / \partial \star$, where $\mathcal{L}_{\text{CE}}$ is the cross-entropy part of the loss. The L2 part is added in the update step (E18).

### (E10) Softmax + cross-entropy
For allowed classes, $\log p_c = z_c - \log \sum_k e^{z_k}$ (with $T=1$). Then

$$\frac{\partial \mathcal{L}_{\text{CE}}}{\partial z_c} = -\sum_k q_k \frac{\partial \log p_k}{\partial z_c} = -\sum_k q_k(\mathbb{1}[k=c] - p_c) = -q_c + p_c \sum_k q_k = p_c - q_c ,$$

because $\sum_k q_k = 1$. So

$$\boxed{\delta_{z_2} = p - q} \tag{E10}$$

Masked classes have $p_c = q_c = 0$, so they receive zero gradient and are never pushed towards or away from.

### (E11) Output layer
Since $z_2 = W_2 h + b_2$:

$$\frac{\partial \mathcal{L}}{\partial W_2} = \delta_{z_2} h^\top, \qquad \frac{\partial \mathcal{L}}{\partial b_2} = \delta_{z_2}, \qquad \delta_h = W_2^\top \delta_{z_2} \tag{E11}$$

### (E12) ReLU and the hidden layer
$\operatorname{ReLU}'(z) = \mathbb{1}[z > 0]$, and dropout multiplied by the mask $\mu$:

$$\delta_{z_1} = \delta_h \odot \mu \odot \mathbb{1}[z_1 > 0], \qquad \frac{\partial \mathcal{L}}{\partial W_1} = \delta_{z_1} s^\top, \qquad \frac{\partial \mathcal{L}}{\partial b_1} = \delta_{z_1}, \qquad \delta_s = W_1^\top \delta_{z_1} \tag{E12}$$

### (E13) Attention pooling, part 1
$s = \sum_i \alpha_i x_i$ depends on both $\alpha_i$ and $x_i$:

$$\delta_{\alpha_i} = \delta_s^\top x_i, \qquad \delta_{x_i}^{(\text{direct})} = \alpha_i\, \delta_s \tag{E13}$$

### (E14) Attention softmax Jacobian
$\alpha = \operatorname{softmax}(e)$ has Jacobian $\dfrac{\partial \alpha_j}{\partial e_i} = \alpha_j(\mathbb{1}[i=j] - \alpha_i)$. Therefore

$$\delta_{e_i} = \sum_j \delta_{\alpha_j}\,\alpha_j(\mathbb{1}[i=j] - \alpha_i) = \alpha_i\Big(\delta_{\alpha_i} - \sum_j \alpha_j \delta_{\alpha_j}\Big) \tag{E14}$$

In words: a feature's score goes up if its value $\delta_{\alpha_i}$ beats the attention-weighted average.

### (E15) Attention scores
$e_i = v^\top u_i$:

$$\frac{\partial \mathcal{L}}{\partial v} = \sum_i \delta_{e_i}\, u_i, \qquad \delta_{u_i} = \delta_{e_i}\, v \tag{E15}$$

### (E16) tanh projection
$u_i = \tanh(g_i)$ with $g_i = W_a x_i + b_a$, and $\tanh'(g) = 1 - \tanh^2(g) = 1 - u^2$:

$$\delta_{g_i} = \delta_{u_i} \odot (1 - u_i \odot u_i)$$

$$\frac{\partial \mathcal{L}}{\partial W_a} = \sum_i \delta_{g_i} x_i^\top, \qquad \frac{\partial \mathcal{L}}{\partial b_a} = \sum_i \delta_{g_i}, \qquad \delta_{x_i} = \alpha_i \delta_s + W_a^\top \delta_{g_i} \tag{E16}$$

$x_i$ reaches the loss by two paths, directly through $s$ and through its own attention score, so its gradient is the sum of both.

### (E17) Embeddings
$x_i = E_{\text{id}_i}$ copies a row, so the gradient flows back to that row. If the same row is used several times (a repeated word, or a hash collision), the contributions add:

$$\frac{\partial \mathcal{L}}{\partial E_k} = \sum_{i\,:\,\text{id}_i = k} \delta_{x_i} \tag{E17}$$

Only the $n$ rows used by the message receive a gradient: the gradient of $E$ is sparse.

---

## 6. Optimisation: Adam with weight decay

For each parameter $\theta$ with gradient $g_t$ at step $t$:

$$\tilde g_t = g_t + \lambda\,\theta_{t-1} \qquad \text{(L2 term; 0 for biases)} \tag{E18}$$

$$m_t = \beta_1 m_{t-1} + (1-\beta_1)\,\tilde g_t, \qquad v_t = \beta_2 v_{t-1} + (1-\beta_2)\,\tilde g_t^{\,2} \tag{E19}$$

$$\hat m_t = \frac{m_t}{1-\beta_1^t}, \qquad \hat v_t = \frac{v_t}{1-\beta_2^t}, \qquad \theta_t = \theta_{t-1} - \eta_t\,\frac{\hat m_t}{\sqrt{\hat v_t} + \epsilon} \tag{E20}$$

with $\beta_1 = 0.9$, $\beta_2 = 0.999$, $\epsilon = 10^{-8}$.

- $m_t$ is a running average of the gradient (momentum), and $v_t$ is a running average of its square. Dividing by $\sqrt{\hat v_t}$ gives each parameter its own step size.
- **Bias correction.** $m_0 = v_0 = 0$, so early averages are too small. Dividing by $1-\beta^t$ fixes this: if $g$ were constant, $m_t = (1-\beta_1^t)\,g$ exactly.
- **Lazy Adam for $E$.** Only the rows a message uses are updated, each with its own step counter $t_k$ for bias correction. Updating all 2048 rows on every step would waste time on rows with zero gradient.
- **Learning-rate decay.** $\eta_t = \eta_0 / (1 + 0.1\,(\text{epoch}-1))$ with $\eta_0 = 0.004$.

Training is one example at a time (online learning), shuffling the training set every epoch.

---

## 7. Regularisation

There are 650 hand-written base phrasings for 19 intents, and a network with 68,595 parameters will happily memorise them. Without regularisation, training loss reached 0.002 while validation accuracy stayed at 75%. Four techniques fix this:

1. **Feature dropout.** Each training step hides each feature with probability 0.25. The network can't rely on one exact word or bigram and must spread its evidence.
2. **Inverted dropout on $h$ (E6′).** $\mu_k = \dfrac{\mathbb{1}[\text{rand} < 1-p]}{1-p}$ with $p = 0.3$. Dividing by $1-p$ keeps $\mathbb{E}[h_k]$ the same in training and use, so nothing changes at prediction time.
3. **L2 weight decay** (E18).
4. **Early stopping.** The epoch with the lowest validation loss is kept (epoch 8 of 12).

**Data augmentation.** Each base phrase is expanded with fillers ("can you", "pls", "bro"), random typos (drop, swap or double a letter), upper-casing, and random `{domain}`/`{topic}` values, giving 6,760 training examples.

**Honest validation.** 20% of the base phrasings of each intent are held out entirely, so validation sentences are worded differently from anything in training. A random split of augmented examples would leak near-duplicates and overstate accuracy.

---

## 8. Initialisation

The goal is to keep signals at a sensible scale as they pass through the layers:

- $W_1 \sim \mathcal{N}(0, 2/d)$ (He initialisation). ReLU zeroes about half its inputs, so variance $2/\text{fan-in}$ keeps the output variance close to the input variance.
- $W_a \sim \mathcal{N}(0, 1/d)$, $v \sim \mathcal{N}(0, 1/a)$ and $W_2 \sim \mathcal{N}(0, 1/H)$ (Xavier-style, suited to tanh and linear outputs).
- $E \sim \mathcal{N}(0, 0.1^2)$; biases start at 0.

Gaussian samples come from the Box–Muller transform: $z = \sqrt{-2\ln U_1}\cos(2\pi U_2)$ for uniform $U_1, U_2 \in (0,1)$.

---

## 9. Calibration: temperature scaling

We want "90% confident" to mean "right about 90% of the time", because the confidence decides whether the LLM is called. Neural networks are often overconfident. After training, with all weights frozen, we choose one number $T$:

$$T^\star = \arg\min_{T \in [0.3,\,3]} \; -\frac{1}{N_{\text{val}}} \sum_{(m,y)\,\in\,\text{val}} \log \operatorname{softmax}\!\Big(\frac{z_2(m)}{T}\Big)_y \tag{E21}$$

found by grid search in steps of 0.05. $T > 1$ softens over-confident predictions and $T < 1$ sharpens timid ones. Dividing every logit by the same $T$ never changes which intent wins, only how confident the model claims to be. The fitted value is $T^\star = 1.15$.

---

## 10. Routing between MujNet and the LLM

Let $\hat y = \arg\max_c p_c$ and $\hat p = \max_c p_c$:

$$\text{route}(m) = \begin{cases} \text{answer } \hat y \text{ from the database} & \hat y \neq \texttt{out\_of\_scope} \;\text{and}\; \hat p \ge \tau \\ \text{cloud LLM with the user's portal data} & \text{otherwise} \end{cases} \tag{E22}$$

**Choosing $\tau$.** For candidate thresholds $t = 0.30, 0.31, \dots, 0.99$ we measure on the validation set the precision of the questions MujNet would answer itself:

$$\text{precision}(t) = \frac{\#\{\hat y = y,\ \hat y \ne \texttt{oos},\ \hat p \ge t\}}{\#\{\hat y \ne \texttt{oos},\ \hat p \ge t\}}$$

$\tau$ is the smallest $t$ with $\text{precision}(t) \ge 0.95$, which gives $\tau = 0.75$. Raising the target makes direct answers more accurate but sends more questions to the LLM. At 0.98, only about 15% of portal questions were answered directly.

If the LLM is not configured or fails, MujNet's guess is still offered when $\hat p \ge 0.35$, prefixed with "I think you're asking about…". Below that, the bot asks the user to rephrase.

---

## 11. Verifying the gradients

Hand-derived gradients are easy to get wrong, so `tests/gradcheck.php` compares each one with a numerical estimate from central differences:

$$g^{\text{num}} = \frac{\mathcal{L}(\theta + h) - \mathcal{L}(\theta - h)}{2h}, \qquad h = 10^{-5}, \qquad \text{rel. error} = \frac{|g^{\text{num}} - g^{\text{analytic}}|}{|g^{\text{num}}| + |g^{\text{analytic}}|}$$

The check covers 31 parameters across every tensor ($E$ including a repeated row, $W_a$, $b_a$, $v$, $W_1$, $b_1$, $W_2$, $b_2$), with label smoothing on and a role mask active. It also confirms that a masked class receives exactly zero gradient.

**Result:** worst relative error $8.2 \times 10^{-7}$. Anything below $10^{-4}$ means the derivation and code agree.

```
php tests/gradcheck.php
Checked 31 parameters, worst relative error 8.18e-07; masked class untouched: yes
```

---

## 12. Size, cost and results

**Parameters:** $Vd + ad + 2a + Hd + H + KH + K = 65{,}536 + 512 + 32 + 1{,}536 + 48 + 912 + 19 = 68{,}595$. The weights file (`chatbot/model/weights.json`) is about 500 KB.

**Cost per message:** about $n(ad + a + d) + Hd + KH$ multiply-adds. For a 10-word message ($n = 61$ features) that is about 36,000, measured at 0.7 ms in PHP, plus about 5 ms to load the weights file once per request. Training takes about 2.5 minutes on one CPU core with PHP's JIT.

**Results** (seed 7, best epoch 8):

| Measure | Validation (1,560 held-out phrasings) | Realistic set (60 hand-written questions, never trained on) |
|---|---|---|
| Top-1 accuracy (all 19 intents) | 80.8% | 81.7% |
| Portal questions answered directly | 67.2% | 58.3% |
| Precision of direct answers | 95.4% | 96.4% |
| Off-topic questions sent to the LLM | 100% | 91.7% |

So MujNet answers most portal questions itself, instantly and for free, with about 96% precision. The rest, and almost all off-topic questions, go to the LLM.

To retrain after editing `chatbot/model/intents.json`:

```
php -d opcache.enable_cli=1 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M chatbot/model/train.php
```

---

## 13. Limitations

- **Vocabulary comes only from the training phrases.** MujNet has never read general text, so it doesn't know synonyms it hasn't seen. A pretrained LLM has. When it meets unfamiliar wording, its confidence drops and the question goes to the LLM, which is why both are used. Adding phrasings to `intents.json` and retraining is the main way to improve it.
- **The realistic test set is small** (60 questions), so its percentages carry a few points of uncertainty.
- **It classifies; it doesn't generate.** MujNet picks one of 19 intents. Free-form answers come from the database templates or from the LLM.
- **A bag of features.** Attention pooling ignores word order beyond bigrams, so "who chose my project" and "my project, who chose?" look alike. This is fine for intent detection but not for full language understanding.
