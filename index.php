<?php
require_once 'includes/app.php';
page_header('Move stock, not paperwork', ['quiet' => true]);
?>
<p class="lead">One place for a business and its branches to track stock, order from suppliers, receive shipments and settle bills.</p>
<div class="yard">
    <a class="container teal" href="signup.php"><strong>Sign up</strong><span>Register a business, or join a branch as Manager or Staff.</span></a>
    <a class="container orange" href="login.php"><strong>Log in</strong><span>Main account for the CEO, regional account for branch teams.</span></a>
    <a class="container slate" href="business_public.php"><strong>Public view</strong><span>Browse registered businesses, their branches and products.</span></a>
</div>
<?php page_footer(); ?>
