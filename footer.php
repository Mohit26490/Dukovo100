<!-- MOBILE BOTTOM NAV -->
<div class="bottom-nav">
  <a href="explore.php" class="nav-explore">Explore</a>
<a href="Business/business-onboarding.php">For Business</a>
  <?php if($isLoggedIn): ?>
    <a href="account.php" class="nav-login">Account</a>
  <?php else: ?>
    <a href="customer/login.php" class="nav-login">Login</a>
    <a href="customer/register.php" class="nav-register">Register</a>
  <?php endif; ?>
</div>

<script>
  
function openNav(){
  document.getElementById('fullNav').style.display = 'flex';
}
function closeNav(){
  document.getElementById('fullNav').style.display = 'none';
}



</script>
</body>
<script src="form-manager-script.js?v=<?php echo filemtime('form-manager-script.js'); ?>"></script>
</html>