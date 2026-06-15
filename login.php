
<?php
// Report all PHP errors
error_reporting(E_ALL);

// Force PHP to display errors in the browser
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
?>

<?php
session_start();

require_once __DIR__ . '/db.php'; // Adjust path if needed

$error = '';
$actor = $_POST['actor'] ?? 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $actor      = $_POST['actor']     ?? 'admin';
    $identifier = trim($_POST['identifier'] ?? '');
    $password   = trim($_POST['password']   ?? '');

    if (empty($identifier) || empty($password)) {
        $error = 'Please fill in all fields.';
    } else {

        /* ─────────────────── ADMIN ─────────────────── */
        if ($actor === 'admin') {
            $stmt = $pdo->prepare("SELECT * FROM admins WHERE username = ? LIMIT 1");
            $stmt->execute([$identifier]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['user_id']        = $user['id'];
                $_SESSION['actor_key']      = 'admin';
                $_SESSION['admin_username'] = $user['username'];
                $_SESSION['project_id']     = $user['project_id'] ?? 1;
                header('Location: admin/admin_dashboard.php');
                exit();
            } else {
                $error = 'Invalid admin credentials.';
            }

        /* ─────────────────── SELLER ─────────────────── */
        } elseif ($actor === 'seller') {
            $stmt = $pdo->prepare("SELECT * FROM sellers WHERE email = ? LIMIT 1");
            $stmt->execute([$identifier]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['password'])) {
                $_SESSION['user_id']    = $user['id'];
                $_SESSION['actor_key']  = 'seller';
                $_SESSION['seller_id']  = $user['id'];
                $_SESSION['project_id'] = $user['project_id'] ?? 1;
                header('Location: seller/dashboard.php');
                exit();
            } else {
                $error = 'Invalid seller credentials.';
            }

        /* ─────────────────── BUSINESS OWNER ─────────────────── */
        } elseif ($actor === 'business_owner') {
            $stmt = $pdo->prepare("SELECT * FROM form_owner_register WHERE owner_email = ? LIMIT 1");
            $stmt->execute([$identifier]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['admin_pass'])) {
                $_SESSION['user_id']          = $user['id'];
                $_SESSION['actor_key']        = 'business_owner';
                $_SESSION['business_owner_id']= $user['id'];
                $_SESSION['project_id']       = $user['project_id'] ?? 1;
                header('Location: app.php?route=/business_dashboard/owner_dashboard');
                exit();
            } else {
                $error = 'Invalid business owner credentials.';
            }

        } else {
            $error = 'Unknown role selected.';
        }
    }
}

$actors = [
    'admin'          => ['label' => 'Admin',          'icon' => 'shield',   'hint' => 'Username'],
    'seller'         => ['label' => 'Seller',          'icon' => 'store',    'hint' => 'Email address'],
    'business_owner' => ['label' => 'Business Owner',  'icon' => 'briefcase','hint' => 'Email address'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login — DKV Platform</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display&family=DM+Sans:wght@300;400;500&display=swap" rel="stylesheet">
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    :root {
      --bg:        #0d0f14;
      --surface:   #161922;
      --border:    rgba(255,255,255,0.08);
      --accent:    #f0a500;
      --accent2:   #e05e2b;
      --text:      #e8e4dc;
      --muted:     #8a8585;
      --input-bg:  #1e2230;
      --radius:    14px;
      --tab-h:     44px;
    }

    body {
      min-height: 100vh;
      background: var(--bg);
      display: flex;
      align-items: center;
      justify-content: center;
      font-family: 'DM Sans', sans-serif;
      color: var(--text);
      padding: 1.5rem;
      background-image:
        radial-gradient(ellipse 60% 40% at 20% 10%, rgba(240,165,0,0.06) 0%, transparent 60%),
        radial-gradient(ellipse 50% 35% at 80% 90%, rgba(224,94,43,0.05) 0%, transparent 55%);
    }

    .card {
      width: 100%;
      max-width: 420px;
      background: var(--surface);
      border: 0.5px solid var(--border);
      border-radius: 22px;
      padding: 2.5rem 2rem;
      position: relative;
      overflow: hidden;
    }

    .card::before {
      content: '';
      position: absolute;
      top: 0; left: 0; right: 0;
      height: 2px;
      background: linear-gradient(90deg, var(--accent), var(--accent2));
    }

    .brand {
      text-align: center;
      margin-bottom: 1.75rem;
    }
    .brand-name {
      font-family: 'DM Serif Display', serif;
      font-size: 1.9rem;
      letter-spacing: -0.5px;
      color: var(--text);
    }
    .brand-sub {
      font-size: 0.8rem;
      color: var(--muted);
      letter-spacing: 0.12em;
      text-transform: uppercase;
      margin-top: 3px;
    }

    /* Actor tabs */
    .actor-tabs {
      display: flex;
      gap: 6px;
      margin-bottom: 1.75rem;
      background: var(--input-bg);
      border-radius: 12px;
      padding: 5px;
    }
    .actor-tab {
      flex: 1;
      height: var(--tab-h);
      border: none;
      background: transparent;
      color: var(--muted);
      font-family: 'DM Sans', sans-serif;
      font-size: 0.78rem;
      font-weight: 500;
      border-radius: 9px;
      cursor: pointer;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      gap: 2px;
      transition: background 0.2s, color 0.2s;
      line-height: 1.2;
    }
    .actor-tab .tab-icon {
      font-size: 1rem;
    }
    .actor-tab.active {
      background: var(--surface);
      color: var(--accent);
      box-shadow: 0 1px 6px rgba(0,0,0,0.4);
    }

    label {
      display: block;
      font-size: 0.78rem;
      font-weight: 500;
      color: var(--muted);
      letter-spacing: 0.06em;
      text-transform: uppercase;
      margin-bottom: 7px;
    }

    input[type="text"],
    input[type="email"],
    input[type="password"] {
      width: 100%;
      height: 48px;
      background: var(--input-bg);
      border: 0.5px solid var(--border);
      border-radius: var(--radius);
      color: var(--text);
      font-family: 'DM Sans', sans-serif;
      font-size: 0.95rem;
      padding: 0 1rem;
      outline: none;
      transition: border-color 0.2s;
      margin-bottom: 1.1rem;
    }
    input:focus {
      border-color: var(--accent);
    }
    input::placeholder { color: #3a3f50; }

    .pw-wrap { position: relative; }
    .pw-wrap input { padding-right: 3rem; }
    .pw-toggle {
      position: absolute;
      right: 14px;
      top: 50%;
      transform: translateY(-50%);
      background: none;
      border: none;
      cursor: pointer;
      color: var(--muted);
      font-size: 1rem;
      padding: 2px;
      margin-bottom: 1.1rem;
    }

    .btn-submit {
      width: 100%;
      height: 50px;
      background: linear-gradient(135deg, var(--accent), var(--accent2));
      border: none;
      border-radius: var(--radius);
      color: #0d0f14;
      font-family: 'DM Sans', sans-serif;
      font-size: 0.95rem;
      font-weight: 500;
      cursor: pointer;
      letter-spacing: 0.03em;
      transition: opacity 0.2s, transform 0.1s;
      margin-top: 0.5rem;
    }
    .btn-submit:hover  { opacity: 0.92; }
    .btn-submit:active { transform: scale(0.98); }

    .error-msg {
      background: rgba(220,53,53,0.12);
      border: 0.5px solid rgba(220,53,53,0.35);
      border-radius: 10px;
      color: #f18080;
      font-size: 0.85rem;
      padding: 10px 14px;
      margin-bottom: 1.2rem;
    }

    .footer-link {
      text-align: center;
      margin-top: 1.5rem;
      font-size: 0.8rem;
      color: var(--muted);
    }
    .footer-link a { color: var(--accent); text-decoration: none; }
    .footer-link a:hover { text-decoration: underline; }

    /* Subtle divider */
    .divider {
      display: flex;
      align-items: center;
      gap: 10px;
      margin: 1.2rem 0 1.4rem;
    }
    .divider::before, .divider::after {
      content: '';
      flex: 1;
      height: 0.5px;
      background: var(--border);
    }
    .divider span { font-size: 0.75rem; color: var(--muted); }
  </style>
</head>
<body>

<div class="card">
  <div class="brand">
    <div class="brand-name">DKV</div>
    <div class="brand-sub">Platform Login</div>
  </div>

  <!-- Actor Selector Tabs -->
  <div class="actor-tabs" id="actorTabs">
    <button class="actor-tab <?= $actor==='admin'          ? 'active' : '' ?>" data-actor="admin"          type="button">
      <span class="tab-icon">🛡</span>Admin
    </button>
    <button class="actor-tab <?= $actor==='seller'         ? 'active' : '' ?>" data-actor="seller"         type="button">
      <span class="tab-icon">🏪</span>Seller
    </button>
    <button class="actor-tab <?= $actor==='business_owner' ? 'active' : '' ?>" data-actor="business_owner" type="button">
      <span class="tab-icon">💼</span>Business
    </button>
  </div>

  <form method="POST" action="" id="loginForm">
    <input type="hidden" name="actor" id="actorInput" value="<?= htmlspecialchars($actor) ?>">

    <?php if ($error): ?>
      <div class="error-msg"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <label for="identifier" id="identifierLabel">
      <?= $actors[$actor]['hint'] ?>
    </label>
    <input
      type="<?= $actor === 'admin' ? 'text' : 'email' ?>"
      id="identifier"
      name="identifier"
      placeholder="<?= $actor === 'admin' ? 'Enter username' : 'Enter email address' ?>"
      value="<?= htmlspecialchars($_POST['identifier'] ?? '') ?>"
      autocomplete="username"
      required
    >

    <label for="password">Password</label>
    <div class="pw-wrap">
      <input
        type="password"
        id="password"
        name="password"
        placeholder="••••••••"
        autocomplete="current-password"
        required
      >
      <button type="button" class="pw-toggle" id="pwToggle" title="Show/hide password">👁</button>
    </div>

    <button type="submit" class="btn-submit" id="submitBtn">
      Sign in as <span id="submitLabel"><?= $actors[$actor]['label'] ?></span>
    </button>
  </form>

  <div class="footer-link">
    <a href="forgot-password.php">Forgot password?</a>
  </div>
</div>

<script>
const actors = {
  admin:          { label: 'Admin',          hint: 'Username',      type: 'text',  placeholder: 'Enter username' },
  seller:         { label: 'Seller',         hint: 'Email address', type: 'email', placeholder: 'Enter email address' },
  business_owner: { label: 'Business Owner', hint: 'Email address', type: 'email', placeholder: 'Enter email address' },
};

const tabs          = document.querySelectorAll('.actor-tab');
const actorInput    = document.getElementById('actorInput');
const identifierInput = document.getElementById('identifier');
const identifierLabel = document.getElementById('identifierLabel');
const submitLabel   = document.getElementById('submitLabel');

tabs.forEach(tab => {
  tab.addEventListener('click', () => {
    const key = tab.dataset.actor;
    tabs.forEach(t => t.classList.remove('active'));
    tab.classList.add('active');
    actorInput.value        = key;
    const cfg               = actors[key];
    identifierLabel.textContent = cfg.hint;
    identifierInput.type    = cfg.type;
    identifierInput.placeholder = cfg.placeholder;
    identifierInput.value   = '';
    submitLabel.textContent = cfg.label;
  });
});

document.getElementById('pwToggle').addEventListener('click', () => {
  const pw = document.getElementById('password');
  pw.type = pw.type === 'password' ? 'text' : 'password';
});
</script>
</body>
</html>
