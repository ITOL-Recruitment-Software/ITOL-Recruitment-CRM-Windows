<?php
require_once __DIR__ . '/../config/config.php';
$quote = $conn->query("SELECT * FROM weekly_quote WHERE id = 1")->fetch_array();
?>
<div id="weeklyQuote">
    <h3>Week Quote</h3>
    <p><?php echo $quote['quote']; ?></p>
</div>  
