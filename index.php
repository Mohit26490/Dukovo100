<?php
require_once __DIR__ .'/customer/partial/header.php';

/* ========== LIVE SIGNALS ========== */
$bookingsLastHour = $pdo->query("
  SELECT COUNT(*) FROM bookings
  WHERE created_at >= datetime('now','-1 hour')
")->fetchColumn();

$ordersLastHour = $pdo->query("
  SELECT COUNT(*) FROM payments
  WHERE status='success'
  AND created_at >= datetime('now','-1 hour')
")->fetchColumn();

$newBusinesses = $pdo->query("
  SELECT COUNT(*) FROM businesses
  WHERE created_at >= date('now')
")->fetchColumn();

/* ========== CATEGORIES (SERVICE + RETAIL) ========== */
$categories = [
  ['label'=>'Salon','eta'=>'20–40 min'],
  ['label'=>'Repair','eta'=>'Under 1 hr'],
  ['label'=>'Doctor','eta'=>'Available'],
  ['label'=>'Grocery','eta'=>'Open now'],
  ['label'=>'Pharmacy','eta'=>'Nearby'],
  ['label'=>'Electronics','eta'=>'In stock']
];

/* ========== POPULAR RIGHT NOW (MIXED) ========== */
$popular = $pdo->query("
  SELECT s.name, COUNT(b.id) cnt
  FROM services s
  LEFT JOIN bookings b ON b.service_id = s.id
  GROUP BY s.id
  ORDER BY cnt DESC
  LIMIT 3
")->fetchAll(PDO::FETCH_ASSOC);

/* ========== LIVE ACTIVITY ========== */
$activity = $pdo->query("
  SELECT s.name, b.created_at
  FROM bookings b
  JOIN services s ON s.id = b.service_id
  ORDER BY b.id DESC
  LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

/* ========== BUSINESSES ACTIVE TODAY ========== */
$businesses = $pdo->query("
  SELECT name
  FROM businesses
  ORDER BY id DESC
  LIMIT 6
")->fetchAll(PDO::FETCH_ASSOC);
?>



<!-- [B] HERO -->
<section class="hero">
  <h1>Available near you.<br>Right now.</h1>
  <p>Services, stores & professionals — without waiting.</p>
    <!-- SEARCH BOX -->
    <div class="search-wrap">
      <input
        type="text"
        placeholder="Search services or stores near you"
        onfocus="this.placeholder='Salon, Grocery, Repair…'"
      >
    </div>

  <!-- [C] SPEED SIGNAL -->
  <div class="signal">
    ⚡ <?=$bookingsLastHour?> bookings · <?=$ordersLastHour?> orders · <?=$newBusinesses?> new businesses (last hour)
  </div>
</section>

<!-- [D] CATEGORY STRIP -->
<div class="strip">
  <?php foreach($categories as $c): ?>
  <div class="cat">
    <strong><?=$c['label']?></strong><br>
    <span><?=$c['eta']?></span>
  </div>
  <?php endforeach; ?>
</div>

<!-- [E] POPULAR RIGHT NOW -->
<section class="section popular">
  <h3>Popular right now</h3>
  <?php foreach($popular as $p): ?>
  <div><?=$p['name']?> · <?=$p['cnt']?> bookings</div>
  <?php endforeach; ?>
</section>

<!-- [F] LIVE ACTIVITY -->
<section class="section feed">
  <h3>Happening now</h3>
  <?php foreach($activity as $a): ?>
  <div>Someone booked <?=$a['name']?> · recently</div>
  <?php endforeach; ?>
</section>

<!-- [G] BUSINESSES ACTIVE TODAY -->
<section class="section">
  <h3>Businesses active today</h3>

  <div class="biz-strip">
    <?php foreach($businesses as $b): ?>
    <div class="biz-card">
      <strong><?=$b['name']?></strong>
      <span>Active today</span>
    </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- [H] BUSINESS CTA -->
<section class="business-cta">
  <h2>Run a service or a store?</h2>
  <p>Be where customers already are.</p>
  <a href="business-onboarding.php">List your business →</a>
</section>

<!-- [I] STICKY CTA -->
<div class="sticky">
  <button onclick="location.href='explore.php'">
    Explore what’s available →
  </button>
</div>


<?php

require_once __DIR__ .'/customer/partial/footer.php';
