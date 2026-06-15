<?php
session_start();

$isLoggedIn = isset($_SESSION['customer_id']);
$customerName = $_SESSION['customer_name'] ?? '';
 //print_r($_SESSION); 
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require 'db.php';

/* LOCATION SESSION */
$lat = $_SESSION['lat'] ?? 28.6139;
$lng = $_SESSION['lng'] ?? 77.2090;
$locationLabel = $_SESSION['location_label'] ?? 'Select location';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dukovo — Available near you</title>
 <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/css/app.css?v=<?php echo time(); ?>">

<!-- Leaflet -->
<link rel="stylesheet"
 href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="form-manager-script.js?v=<?php echo filemtime('form-manager-script.js'); ?>"></script>

<style>
/* LOCATION BAR */
.location-bar{
  margin-left:16px;
  padding:6px 12px;
  border:1px solid #e5e7eb;
  border-radius:10px;
  cursor:pointer;
  font-weight:600;
  font-size:.9rem;
}

/* MODAL */
.location-modal{
  position:fixed; inset:0;
  background:rgba(0,0,0,.45);
  display:none; z-index:9999;
}
.location-box{
  background:#fff;
  max-width:520px;
  margin:6% auto;
  padding:20px;
  border-radius:16px;
}
.location-box h3{margin-top:0}
.location-box button{
  width:100%;
  padding:12px;
  margin-top:10px;
  border-radius:10px;
  border:none;
  font-weight:600;
}
.confirm{background:#ef4444;color:#fff}
.cancel{background:#e5e7eb}
.location-sheet{
  position:fixed;
  inset:0;
  background:#fff;
  z-index:9999;

  /* 🔥 IMPORTANT */
  display:none;
}

.sheet-header{
  display:flex;
  justify-content:space-between;
  padding:16px;
  border-bottom:1px solid #eee;
}
.location-sheet input{
  width:90%;
  margin:12px auto;
  display:block;
  padding:12px;
  border-radius:10px;
  border:1px solid #ddd;
}
.option{
  padding:14px 16px;
  border-bottom:1px solid #f1f1f1;
  cursor:pointer;
}
.option small{display:block;color:#64748b}
h5{
  padding:10px 16px;
  margin:0;
  color:#64748b;
  font-size:.75rem;
}
.loc-loading {
  opacity: 0.6;
  pointer-events: none;
}

.loc-spinner {
  display: inline-block;
  width: 14px;
  height: 14px;
  border: 2px solid #e5e7eb;
  border-top-color: #ef4444;
  border-radius: 50%;
  animation: spin .7s linear infinite;
  vertical-align: middle;
  margin-right: 6px;
}

@keyframes spin {
  to { transform: rotate(360deg); }
}
 body {
            background-color: #f8f9fa;
            font-family: 'Arial', sans-serif;
            transition: background-color 0.5s ease;
        }
        .card {
            border-radius: 15px;
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.1);
            margin-bottom: 20px;
        }
        .card-header {
            background-color: #007bff;
            color: white;
            font-size: 1.25rem;
            font-weight: bold;
            text-align: center;
            border-radius: 15px 15px 0 0;
        }
        .btn-custom {
            border-radius: 30px;
            padding: 10px 20px;
            text-align: center;
        }
        .btn-custom:hover {
            background-color: #0056b3;
            color: white;
        }
        .dashboard-link {
            background-color: #e9ecef;
            padding: 10px;
            border-radius: 5px;
            word-wrap: break-word;
            font-family: 'Courier New', Courier, monospace;
            font-size: 16px;
        }
        .navbar-custom {
            background-color: #007bff;
        }

        /* Sidebar Menu */
        .sidebar {
            position: fixed;
            top: 0;
            left: -250px;
            width: 250px;
            height: 100%;
            background-color: #343a40;
            color: white;
            padding-top: 60px;
            transition: left 0.3s ease-in-out;
            z-index: 1050; /* Ensure it's on top of the content */
            box-shadow: 2px 0 10px rgba(0, 0, 0, 0.2);
        }
        .sidebar a {
            color: white;
            font-size: 1.1rem;
            text-decoration: none;
            padding: 15px;
            display: block;
        }
        .sidebar a:hover {
            background-color: #495057;
        }
        .sidebar .active {
            background-color: #007bff;
        }
        .sidebar.show {
            left: 0; /* When the sidebar is visible, position it correctly */
        }

        /* Main Content */
        .main-content {
            margin-left: 0;
            transition: margin-left 0.3s ease-in-out;
        }

        /* Overlay Effect when Sidebar is Visible */
        .overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            display: none;
            z-index: 1040; /* Behind sidebar */
        }
        .overlay.show {
            display: block;
        }

        .navbar-toggler {
            border-color: white;
        }
        .navbar-toggler-icon {
            background-color: white;
        }

        .dark-mode {
            background-color: #343a40;
            color: white;
        }
        .light-mode {
            background-color: #ffffff;
            color: black;
        }

        /* For Mobile View */
        @media (max-width: 768px) {
            .main-content {
                margin-left: 0;
            }
        }
</style>
</head>

<body>

<!-- ================= TOP BAR (UNCHANGED + LOCATION ADDED) ================= -->
<div class="top">
  <strong>Dukovo</strong>

  <!-- LOCATION -->
  <div class="location-bar" onclick="openLocationSheet()">
    📍 <?= htmlspecialchars($locationLabel) ?> ▼
  </div>

  <!-- DESKTOP MENU -->
  <nav class="desktop-menu">
    <a href="explore.php">Explore</a>
    <a href="shop/business-onboarding.php">For Business</a>
    <?php if($isLoggedIn): ?>
      <a href="account.php">Account</a>
      <a href="logout.php">Logout</a>
    <?php else: ?>
      <a href="customer/login.php" class="btn-login">Login</a>
      <a href="register.php" class="btn-register">Register</a>
    <?php endif; ?>
  </nav>

  <button class="hamburger" onclick="openNav()">☰</button>
</div>

<!-- ================= MOBILE FULL NAV (UNCHANGED) ================= -->
<div id="fullNav" class="full-nav">
  <div class="nav-header">
    <strong>Dukovo</strong>
    <?php if($isLoggedIn): ?>
      <span style="font-size:.85rem;color:#64748b;">
        Hi, <?= htmlspecialchars($customerName) ?>
      </span>
    <?php endif; ?>
    <button onclick="closeNav()">✕</button>
  </div>

  <div class="nav-section">
    <h4>Account</h4>
    <?php if($isLoggedIn): ?>
      <a href="account.php">My Account</a>
      <a href="logout.php">Logout</a>
    <?php else: ?>
      <a href="customer/login.php">Login</a>
      <a href="register.php">Register</a>
    <?php endif; ?>
  </div>

  <div class="nav-section">
    <h4>Explore</h4>
    <a href="explore.php">Services & Stores</a>
    <a href="categories.php">Categories</a>
    <a href="explore.php">What’s available near me</a>
  </div>
  <div class="nav-section"> <h4>For Business</h4> <a href="business-onboarding.php">Add your business</a> <a href="how-it-works.php">How Dukovo works</a> <a href="#">Pricing</a> </div> <div class="nav-section"> <h4>Support</h4> <a href="help.php">Help</a> <a href="contact.php">Contact us</a> </div>
</div>

<!-- ================= LOCATION MODAL ================= -->
<div id="locationSheet" class="location-sheet">
  <div class="sheet-header">
    <strong>Select a location</strong>
    <button onclick="closeLocationSheet()">✕</button>
  </div>

  <!-- SEARCH -->
  <input type="text" id="locationSearch"
         placeholder="Search for area, street name..."
         onkeyup="searchLocation(this.value)">

  <!-- CURRENT LOCATION -->
  <div class="option" onclick="useCurrentLocation()">
  📍 <b id="currentLocTitle">Use current location</b>
  <small id="currentLocText"></small>
</div>


  <!-- ADD ADDRESS -->
  <div class="option" onclick="openAddAddress()">
    ➕ <b>Add Address</b>
  </div>

  <!-- SAVED -->
  <h5>Saved Addresses</h5>
  <div id="savedAddresses"></div>

  <!-- NEARBY -->
  <h5>Nearby Locations</h5>
  <div id="nearbyResults"></div>

  <!-- RECENT -->
  <h5>Recent Locations</h5>
  <div id="recentResults"></div>
</div>

<div id="addAddressModal" style="display:none">
  <!-- yahan add_address.php ka content load hoga -->
</div>




</div>

<!-- ================= JS ================= -->


<script>

function openLocationSheet(){
  const sheet = document.getElementById('locationSheet');
   loadSavedAddresses();
  loadRecentLocations();
  sheet.style.display = 'block';
  document.body.style.overflow = 'hidden'; // background scroll off
}

function closeLocationSheet(){
  const sheet = document.getElementById('locationSheet');
  sheet.style.display = 'none';
  document.body.style.overflow = ''; // restore scroll
}

/* SEARCH */
function searchLocation(q){
  if(q.length < 3) return;

  fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${q}`)
  .then(r=>r.json())
  .then(data=>{
    let html='';
    data.slice(0,5).forEach(p=>{
      html+=`<div class="option"
        onclick="selectLocation('${p.display_name}',${p.lat},${p.lon})">
        ${p.display_name}
      </div>`;
    });
    document.getElementById('nearbyResults').innerHTML = html;
  });
}

/* CURRENT LOCATION */
function useCurrentLocation(){

  const title = document.getElementById('currentLocTitle');
  const text  = document.getElementById('currentLocText');
  const box   = title.closest('.option');

  // UI: loading state
  box.classList.add('loc-loading');
  title.innerHTML = `<span class="loc-spinner"></span>Detecting location…`;
  text.innerText = 'Getting your current position';

  navigator.geolocation.getCurrentPosition(
    pos => {
      const lat = pos.coords.latitude;
      const lng = pos.coords.longitude;

      text.innerText = 'Finding nearby area…';

      fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${lat}&lon=${lng}`)
        .then(r => r.json())
        .then(data => {

          const label =
            data.address.suburb ||
            data.address.neighbourhood ||
            data.address.city ||
            data.display_name;

          text.innerText = 'Saving location…';

          selectLocation(label, lat, lng);
        })
        .catch(()=>{
          resetLocUI('Unable to detect address');
        });
    },
    () => {
      resetLocUI('Location permission denied');
      alert('Location permission denied');
    }
  );
}



function selectLocation(label,lat,lng){
  fetch('set_location.php',{
    method:'POST',
    headers:{
      'Content-Type':'application/json'
    },
    body:JSON.stringify({label,lat,lng})
  })
  .then(r=>r.json())
  .then(res=>{
    console.log(res); // 👈 ye dekho
    location.reload();
  });
}

/* LOAD SAVED */
function loadSavedAddresses(){
  fetch('get_saved_addresses.php')
  .then(r=>r.text())
  .then(html=>{
    document.getElementById('savedAddresses').innerHTML = html;
  });
}

/* RECENT (SESSION BASED) */
function loadRecentLocations(){
  fetch('get_recent_locations.php')
  .then(r=>r.text())
  .then(html=>{
    document.getElementById('recentResults').innerHTML = html;
  });
}

</script>
<script>
function openAddAddress() {
  window.location.href = "add_address.php";
}
</script>


</body>
</html>
